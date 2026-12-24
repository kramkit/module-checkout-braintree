<?php
declare(strict_types=1);

namespace KramKit\CheckoutBraintree\Test\Unit;

use Braintree\PaymentMethodNonce;
use KramKit\CheckoutBraintree\Model\CardPayment;
use KramKit\CheckoutBraintree\Model\Client;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Store\Model\ScopeInterface;
use PayPal\Braintree\Gateway\Config\Config;
use PayPal\Braintree\Model\StoreConfigResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CardPaymentTest extends TestCase
{
    private const NONCE = '00000000-0000-4000-8000-000000000001';
    private const DEVICE = '{"correlation_id":"device_123"}';

    public function testStartUsesNativeMerchantScopeAndFormatsTheBaseAmount(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('token')->with([
            'environment' => 'sandbox',
            'merchantId' => 'sandbox-merchant',
            'publicKey' => 'public-test-value',
            'privateKey' => 'private-test-value',
        ], 'sandbox-eur')->willReturn('example-client-token');
        $result = $this->payment($client)->start($this->quote(), 'braintree');
        self::assertSame([
            'amount' => '25.00',
            'billingCountry' => 'DE',
            'useCvv' => true,
            'verify' => true,
            'challenge' => true,
            'deviceData' => true,
            'clientToken' => 'example-client-token',
        ], $result['public']);
        self::assertSame('EUR', $result['private']['currency']);
        self::assertStringNotContainsString('private-test-value', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('clientToken', $result['private']);
    }

    public function testNativeFraudThresholdAndCountryLimitControlTheSdkComponents(): void
    {
        $client = $this->createStub(Client::class);
        $client->method('token')->willReturn('example-client-token');
        $result = $this->payment($client, countries: ['NL'], fraudThreshold: 25.0)
            ->start($this->quote(), 'braintree');
        self::assertFalse($result['public']['verify']);
        self::assertFalse($result['public']['challenge']);
        self::assertFalse($result['public']['deviceData']);
    }

    public function testBraintreeSpecificCaptchaDoesNotOfferTheAdapter(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('token');
        $payment = $this->payment($client, captcha: 'recaptcha_v3');
        self::assertFalse($payment->available('braintree', 4));
        self::assertFalse($payment->supports($this->quote(), 'braintree'));
    }

    public function testFinishReturnsOnlyTheNativeAdditionalData(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('token')->willReturn('example-client-token');
        $client->expects(self::once())->method('inspect')->with(self::anything(), self::NONCE)
            ->willReturn($this->nonce(security: ['liabilityShifted' => true]));
        $payment = $this->payment($client);
        $quote = $this->quote();
        $attempt = $payment->start($quote, 'braintree');
        $data = ['payment_method_nonce' => self::NONCE, 'device_data' => self::DEVICE];
        self::assertSame($data, $payment->additionalData($quote, 'braintree', $attempt['private'], $data));
    }

    public function testAmountChangeIsRejectedBeforeNonceLookup(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('token')->willReturn('example-client-token');
        $client->expects(self::never())->method('inspect');
        $payment = $this->payment($client);
        $attempt = $payment->start($this->quote(), 'braintree');
        $this->expectException(LocalizedException::class);
        $payment->additionalData($this->quote(25.01), 'braintree', $attempt['private'], [
            'payment_method_nonce' => self::NONCE,
            'device_data' => self::DEVICE,
        ]);
    }

    #[DataProvider('invalidFields')]
    public function testInvalidFieldsAreRejectedBeforeNonceLookup(array $data): void
    {
        $client = $this->createMock(Client::class);
        $client->method('token')->willReturn('example-client-token');
        $client->expects(self::never())->method('inspect');
        $payment = $this->payment($client);
        $quote = $this->quote();
        $attempt = $payment->start($quote, 'braintree');
        $this->expectException(LocalizedException::class);
        $payment->additionalData($quote, 'braintree', $attempt['private'], $data);
    }

    public static function invalidFields(): array
    {
        return [
            'missing fraud data' => [['payment_method_nonce' => self::NONCE]],
            'incorrect fraud data' => [['payment_method_nonce' => self::NONCE, 'device_data' => '{"anything":"value"}']],
            'invalid nonce' => [['payment_method_nonce' => ['a'], 'device_data' => self::DEVICE]],
            'unrecognized field' => [[
                'payment_method_nonce' => self::NONCE,
                'device_data' => self::DEVICE,
                'is_active_payment_token_enabler' => '1',
            ]],
        ];
    }

    #[DataProvider('invalidCards')]
    public function testInvalidProviderResultsAreRejected(string $type, string $brand, ?array $security): void
    {
        $client = $this->createMock(Client::class);
        $client->method('token')->willReturn('example-client-token');
        $client->expects(self::once())->method('inspect')->willReturn($this->nonce($type, $brand, $security));
        $payment = $this->payment($client);
        $quote = $this->quote();
        $attempt = $payment->start($quote, 'braintree');
        $this->expectException(LocalizedException::class);
        $payment->additionalData($quote, 'braintree', $attempt['private'], [
            'payment_method_nonce' => self::NONCE,
            'device_data' => self::DEVICE,
        ]);
    }

    public static function invalidCards(): array
    {
        return [
            'non-card' => ['PayPalAccount', 'Visa', ['liabilityShifted' => true]],
            'country restricted brand' => ['CreditCard', 'American Express', ['liabilityShifted' => true]],
            'plain nonce with 3-D Secure required' => ['CreditCard', 'Visa', null],
            'rejected authentication' => ['CreditCard', 'Visa', [
                'liabilityShiftPossible' => false, 'liabilityShifted' => false, 'status' => 'authenticate_rejected',
            ]],
        ];
    }

    private function payment(
        Client $client,
        string $captcha = '',
        array $countries = ['DE'],
        ?float $fraudThreshold = null
    ): CardPayment {
        $modules = $this->createMock(Manager::class);
        $modules->method('isEnabled')->with('PayPal_Braintree')->willReturn(true);
        $deployment = $this->createStub(DeploymentConfig::class);
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('getValue')
            ->with('recaptcha_frontend/type_for/braintree', ScopeInterface::SCOPE_STORE, 4)
            ->willReturn($captcha);
        $store = $this->createStub(StoreConfigResolver::class);
        $store->method('getStoreId')->willReturn(4);
        $config = $this->createMock(Config::class);
        $config->method('isActive')->with(4)->willReturn(true);
        $config->method('getValue')->willReturnMap([
            ['can_use_checkout', 4, '1'],
            [Config::KEY_ENVIRONMENT, 4, 'sandbox'],
            [Config::KEY_SANDBOX_MERCHANT_ID, 4, 'sandbox-merchant'],
            [Config::KEY_SANDBOX_PUBLIC_KEY, 4, 'public-test-value'],
            [Config::KEY_SANDBOX_PRIVATE_KEY, 4, 'private-test-value'],
        ]);
        $config->method('getMerchantAccountId')->with(4)->willReturn('sandbox-eur');
        $config->method('isCvvEnabled')->willReturn(true);
        $config->method('isVerify3DSecure')->willReturn(true);
        $config->method('is3DSAlwaysRequested')->willReturn(true);
        $config->method('getThresholdAmount')->willReturn(25.0);
        $config->method('get3DSecureSpecificCountries')->willReturn($countries);
        $config->method('getFraudProtectionThreshold')->willReturn($fraudThreshold);
        $config->method('getAvailableCardTypes')->willReturn(['VI', 'MC', 'AE']);
        $config->method('getCountryAvailableCardTypes')->with('DE')->willReturn(['VI', 'MC']);
        return new CardPayment($modules, $scope, $deployment, $config, $store, $client);
    }

    private function quote(float $baseAmount = 25.0): Quote
    {
        $billing = $this->createStub(Address::class);
        $billing->method('getCountryId')->willReturn('DE');
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getStoreId', 'getBillingAddress'])->getMock();
        $quote->method('getId')->willReturn(7);
        $quote->expects(self::atLeastOnce())->method('getStoreId')->willReturn(4);
        $quote->method('getBillingAddress')->willReturn($billing);
        $quote->setData([
            'is_active' => true,
            'is_multi_shipping' => false,
            'base_grand_total' => $baseAmount,
            'grand_total' => 30.0,
            'base_currency_code' => 'EUR',
        ]);
        return $quote;
    }

    private function nonce(string $type = 'CreditCard', string $brand = 'Visa', ?array $security = null): PaymentMethodNonce
    {
        return PaymentMethodNonce::factory([
            'nonce' => self::NONCE,
            'type' => $type,
            'details' => ['cardType' => $brand],
            'threeDSecureInfo' => $security,
        ]);
    }
}
