(() => {
    'use strict';

    const form = document.getElementById('kk-payment');
    const provider = document.getElementById('kk-provider');
    if (!form || !provider) return;

    const element = (name) => document.getElementById('kk-braintree-' + name);
    const status = element('status');
    const button = element('submit');
    const nonce = document.currentScript?.nonce;
    const sdkBase = 'https://js.braintreegateway.com/web/3.147.0/js/';
    let fields;
    let threeDS;
    let deviceData;
    let config;
    let busy = false;
    let posting = false;
    let submitted = false;
    const inputs = [];

    const show = (message) => { status.textContent = message ? status.dataset[message] : ''; };

    function load(component) {
        return new Promise((resolve, reject) => {
            const script = document.createElement('script');
            const timeout = window.setTimeout(() => {
                script.remove();
                reject();
            }, 20000);
            script.src = sdkBase + component + '.min.js';
            if (nonce) script.nonce = nonce;
            script.onload = () => {
                window.clearTimeout(timeout);
                resolve();
            };
            script.onerror = () => {
                window.clearTimeout(timeout);
                reject();
            };
            document.head.appendChild(script);
        });
    }

    function field(name) {
        const container = element(name);
        return {
            container,
            internalLabel: container.dataset.label,
            iframeTitle: container.dataset.label,
            placeholder: container.dataset.placeholder || ''
        };
    }

    function postValue(name, value) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'provider[' + name + ']';
        input.value = value;
        form.appendChild(input);
        inputs.push(input);
    }

    function clearValues() {
        while (inputs.length) inputs.pop().remove();
    }

    form.addEventListener('submit', async (event) => {
        if (posting && !submitted) {
            submitted = true;
            return;
        }
        event.preventDefault();
        if (!fields || button.disabled || busy) return;

        busy = true;
        button.disabled = true;
        show('');
        let failure = 'cardError';
        try {
            const card = await fields.tokenize();
            let nonce = card.nonce;
            if (threeDS) {
                failure = 'verificationError';
                show('verification');
                const verified = await threeDS.verifyCard({
                    amount: config.amount,
                    nonce,
                    bin: card.details.bin,
                    billingAddress: {countryCodeAlpha2: config.billingCountry},
                    collectDeviceData: true,
                    challengeRequested: config.challenge,
                    onLookupComplete: (_result, next) => next()
                });
                const verification = verified.threeDSecureInfo;
                const liabilityShifted = verification?.liabilityShifted ?? verified.liabilityShifted;
                const liabilityShiftPossible = verification?.liabilityShiftPossible ?? verified.liabilityShiftPossible;
                // Older responses omit status. The server always verifies the upgraded nonce with Braintree.
                const allowedWithoutShift = liabilityShiftPossible === false && (!verification?.status ||
                    ['lookup_bypassed', 'lookup_not_enrolled', 'skipped_due_to_rule'].includes(verification.status));
                if (typeof verified.nonce !== 'string' || !verified.nonce || verified.nonce === nonce ||
                    (liabilityShifted !== true && !allowedWithoutShift)) {
                    throw new Error();
                }
                nonce = verified.nonce;
            }
            if (typeof nonce !== 'string' || !nonce) throw new Error();

            postValue('payment_method_nonce', nonce);
            if (deviceData) postValue('device_data', deviceData);
            posting = true;
            show('submitting');
            form.requestSubmit();
            if (!submitted) throw new Error();
        } catch {
            posting = false;
            submitted = false;
            busy = false;
            clearValues();
            button.disabled = false;
            show(failure);
        }
    });

    window.addEventListener('pageshow', (event) => {
        if (event.persisted && posting) {
            clearValues();
            posting = false;
            show('loadError');
        }
    });

    async function initialize() {
        config = JSON.parse(provider.dataset.config);
        if (!config.clientToken || typeof form.requestSubmit !== 'function') throw new Error();

        await load('client');
        const components = [load('hosted-fields')];
        if (config.verify) components.push(load('three-d-secure'));
        if (config.deviceData) components.push(load('data-collector'));
        const sdk = window.braintree;
        const client = await Promise.all([sdk.client.create({authorization: config.clientToken}), ...components])
            .then(([instance]) => instance);

        const definitions = {number: field('number')};
        if (sdk.hostedFields.supportsInputFormatting()) {
            definitions.expirationDate = field('expiration');
        } else {
            element('expiration-row').hidden = true;
            element('month-row').hidden = false;
            element('year-row').hidden = false;
            definitions.expirationMonth = field('month');
            definitions.expirationYear = field('year');
        }
        if (config.useCvv) {
            element('cvv-row').hidden = false;
            definitions.cvv = {...field('cvv'), type: 'password'};
        }

        const [hostedFields, verifier, collector] = await Promise.all([
            sdk.hostedFields.create({client, fields: definitions, styles: {'input': {'font-size': '16px'}}}),
            config.verify ? sdk.threeDSecure.create({client, version: 2}) : null,
            config.deviceData ? sdk.dataCollector.create({client}) : null
        ]);
        if (collector) {
            deviceData = await collector.getDeviceData();
            if (typeof deviceData !== 'string' || !deviceData) throw new Error();
        }
        threeDS = verifier;
        fields = hostedFields;
        fields.on('inputSubmitRequest', () => {
            if (!button.disabled) form.requestSubmit();
        });
        element('fields').hidden = false;
        button.disabled = false;
    }

    show('loading');
    initialize().then(() => show('')).catch(() => show('loadError'));
})();
