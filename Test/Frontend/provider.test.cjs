'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../view/frontend/web/js/provider.js'), 'utf8');
const deviceData = '{"correlation_id":"device_123"}';
const flush = () => new Promise((resolve) => setImmediate(resolve));

function provider(settings = {}, failures = {}) {
    const calls = {
        scripts: [], submitted: [], tokenize: 0, device: 0
    };
    const elements = new Map();
    const inputs = new Set();
    const listeners = {};
    const hostedEvents = {};
    const button = {disabled: true};
    const status = {
        dataset: {
            cardError: 'card error',
            loadError: 'load error',
            verification: 'verification',
            verificationError: 'verification error',
            submitting: 'submitting'
        }
    };
    const form = {
        addEventListener(event, listener) { listeners[event] = listener; },
        appendChild(input) { inputs.add(input); },
        requestSubmit() {
            let prevented = false;
            listeners.submit({preventDefault() { prevented = true; }});
            if (!prevented) calls.submitted.push(Object.fromEntries(
                Array.from(inputs, ({name, value}) => [name, value])
            ));
        }
    };
    const config = {
        amount: '25.00', billingCountry: 'DE', clientToken: 'client-token', useCvv: true,
        verify: false, challenge: false, deviceData: false, ...settings
    };
    elements.set('kk-payment', form);
    elements.set('kk-provider', {dataset: {config: JSON.stringify(config)}});
    elements.set('kk-braintree-status', status);
    elements.set('kk-braintree-submit', button);

    const document = {
        getElementById(id) {
            if (!elements.has(id)) elements.set(id, {dataset: {label: id}, hidden: true});
            return elements.get(id);
        },
        createElement() {
            return {remove() { inputs.delete(this); }};
        },
        head: {
            appendChild(script) {
                calls.scripts.push(script.src);
                if (failures.script) script.onerror();
                else script.onload();
            }
        }
    };
    const client = {};
    const braintree = {
        client: {async create(options) {
            assert.equal(options.authorization, 'client-token');
            return client;
        }},
        hostedFields: {
            supportsInputFormatting: () => !failures.unformatted,
            async create(options) {
                calls.fields = options.fields;
                assert.equal(options.client, client);
                return {
                    on(event, listener) { hostedEvents[event] = listener; },
                    async tokenize() {
                        calls.tokenize++;
                        if (failures.tokenize) throw new Error('SDK error');
                        return {nonce: 'plain-card-nonce', details: {bin: '411111'}};
                    }
                };
            }
        },
        threeDSecure: {async create(options) {
            assert.equal(options.version, 2);
            assert.equal(options.client, client);
            return {
                async verifyCard(options) {
                    calls.verification = options;
                    options.onLookupComplete({}, () => { calls.lookupCompleted = true; });
                    if (failures.verificationResponse) return failures.verificationResponse;
                    return failures.verify
                        ? {nonce: 'unenriched', liabilityShiftPossible: true, liabilityShifted: false}
                        : {nonce: 'verified-card-nonce', liabilityShiftPossible: true, liabilityShifted: true};
                }
            };
        }},
        dataCollector: {async create() {
            calls.device++;
            if (failures.fraud) throw new Error('SDK error');
            return {getDeviceData() { return deviceData; }};
        }}
    };
    const window = {
        braintree, setTimeout, clearTimeout,
        addEventListener(event, listener) { listeners[event] = listener; }
    };
    vm.runInNewContext(source, {document, window});
    return {calls, button, status, form, hostedEvents, listeners, inputs};
}

test('ordinary card uses only hosted fields and submits one native nonce', async () => {
    const {calls, button, form} = provider();
    await flush();
    assert.equal(button.disabled, false);
    assert.deepEqual(calls.scripts, [
        'https://js.braintreegateway.com/web/3.147.0/js/client.min.js',
        'https://js.braintreegateway.com/web/3.147.0/js/hosted-fields.min.js'
    ]);
    assert.deepEqual(Object.keys(calls.fields), ['number', 'expirationDate', 'cvv']);
    form.requestSubmit();
    form.requestSubmit();
    await flush();
    form.requestSubmit();
    await flush();
    assert.equal(calls.tokenize, 1);
    assert.deepEqual(calls.submitted, [{'provider[payment_method_nonce]': 'plain-card-nonce'}]);
});

test('provider uses split expiration fields where needed and honors optional CVV', async () => {
    const {calls} = provider({useCvv: false}, {unformatted: true});
    await flush();
    assert.deepEqual(Object.keys(calls.fields), ['number', 'expirationMonth', 'expirationYear']);
});

test('3DS, challenge and device data submit only the upgraded nonce and fraud data', async () => {
    const {calls, hostedEvents, listeners, inputs} = provider({
        verify: true, challenge: true, deviceData: true
    });
    await flush();
    hostedEvents.inputSubmitRequest();
    await flush();
    assert.equal(calls.lookupCompleted, true);
    assert.equal(calls.verification.amount, '25.00');
    assert.equal(calls.verification.billingAddress.countryCodeAlpha2, 'DE');
    assert.equal(calls.verification.bin, '411111');
    assert.equal(calls.verification.challengeRequested, true);
    assert.equal(calls.device, 1);
    assert.deepEqual(calls.submitted, [{
        'provider[payment_method_nonce]': 'verified-card-nonce',
        'provider[device_data]': deviceData
    }]);
    listeners.pageshow({persisted: true});
    assert.equal(inputs.size, 0);
});

test('rejected verification or invalid fields leave the shopper able to retry', async () => {
    for (const [failures, message] of [
        [{verify: true}, 'verification error'],
        [{verificationResponse: {
            nonce: 'lookup-only-nonce',
            threeDSecureInfo: {liabilityShiftPossible: true, liabilityShifted: false}
        }}, 'verification error'],
        [{verificationResponse: {
            nonce: 'declined-nonce',
            threeDSecureInfo: {liabilityShiftPossible: false, liabilityShifted: false, status: 'authenticate_rejected'}
        }}, 'verification error'],
        [{tokenize: true}, 'card error']
    ]) {
        const {calls, button, status, form, inputs} = provider({verify: true}, failures);
        await flush();
        form.requestSubmit();
        await flush();
        assert.deepEqual(calls.submitted, []);
        assert.equal(inputs.size, 0);
        assert.equal(status.textContent, message);
        assert.equal(button.disabled, false);
    }
});

test('verification can return liability details only in threeDSecureInfo', async () => {
    for (const threeDSecureInfo of [
        {liabilityShiftPossible: true, liabilityShifted: true},
        {liabilityShiftPossible: false, liabilityShifted: false, status: 'lookup_not_enrolled'},
        {liabilityShiftPossible: false, liabilityShifted: false}
    ]) {
        const {calls, form} = provider({verify: true}, {verificationResponse: {
            nonce: 'verified-card-nonce', threeDSecureInfo
        }});
        await flush();
        form.requestSubmit();
        await flush();
        assert.deepEqual(calls.submitted, [{'provider[payment_method_nonce]': 'verified-card-nonce'}]);
    }
});

test('a required collector or SDK failure prevents submission', async () => {
    for (const failure of [{fraud: true}, {script: true}]) {
        const {calls, button, status, form} = provider({deviceData: true}, failure);
        await flush();
        form.requestSubmit();
        assert.deepEqual(calls.submitted, []);
        assert.equal(calls.tokenize, 0);
        assert.equal(button.disabled, true);
        assert.equal(status.textContent, 'load error');
    }
});
