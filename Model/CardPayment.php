<?php
declare(strict_types=1);

namespace KramKit\CheckoutBraintree\Model;

use Braintree\CreditCard;
use Braintree\ThreeDSecureInfo;
use KramKit\Checkout\Api\InteractivePaymentInterface;
use KramKit\Checkout\Api\PaymentSetupInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;
use Magento\Payment\Helper\Formatter;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\ScopeInterface;
use PayPal\Braintree\Api\Data\PaymentInterface;
use PayPal\Braintree\Gateway\Config\Config;
use PayPal\Braintree\Model\Adminhtml\Source\Environment;
use PayPal\Braintree\Model\StoreConfigResolver;
use PayPal\Braintree\Model\Ui\ConfigProvider;

class CardPayment implements InteractivePaymentInterface, PaymentSetupInterface
{
    use Formatter;

    private const METHOD = ConfigProvider::CODE;
    private const CARD_TYPES = [
        CreditCard::AMEX => 'AE',
        CreditCard::CHINA_UNION_PAY => 'UPD',
        'UnionPay' => 'UPD',
        CreditCard::DINERS_CLUB_INTERNATIONAL => 'DN',
        CreditCard::DISCOVER => 'DI',
        CreditCard::ELO => 'ELO',
        CreditCard::JCB => 'JCB',
        CreditCard::MAESTRO => 'MI',
        CreditCard::UK_MAESTRO => 'MI',
        CreditCard::MASTER_CARD => 'MC',
        CreditCard::VISA => 'VI',
    ];

    public function __construct(
        private readonly Manager $modules,
        private readonly ScopeConfigInterface $scope,
        private readonly DeploymentConfig $deployment,
        private readonly Config $config,
        private readonly StoreConfigResolver $storeResolver,
        private readonly Client $client
    ) {
    }

    public function labels(): array
    {
        return [self::METHOD => (string)__('Braintree Credit Card')];
    }

    public function module(): string
    {
        return 'KramKit_CheckoutBraintree';
    }

    public function available(string $code, int $storeId): bool
    {
        return $this->setupIssue($code, $storeId) === null;
    }

    public function setupIssue(string $code, int $storeId): ?string
    {
        if ($code !== self::METHOD || $storeId <= 0 || !$this->modules->isEnabled('PayPal_Braintree')
            || !$this->config->isActive($storeId) || !$this->config->getValue('can_use_checkout', $storeId)) {
            return (string)__('Enable Braintree credit cards for checkout in this store.');
        }
        if ($this->deployment->get('checkout/async')) {
            return (string)__('Use synchronous order placement for Braintree cards.');
        }
        if ($this->scope->getValue('recaptcha_frontend/type_for/braintree', ScopeInterface::SCOPE_STORE, $storeId)) {
            return (string)__('Use standard checkout with the Braintree-specific reCAPTCHA policy.');
        }
        return $this->credentials($storeId) === null
            ? (string)__('Check the Braintree merchant ID and both keys for the selected environment.') : null;
    }

    public function supports(Quote $quote, string $code): bool
    {
        return $this->available($code, (int)$quote->getStoreId())
            && (int)$quote->getId() > 0
            && $quote->getIsActive()
            && !$quote->getIsMultiShipping()
            && is_finite((float)$quote->getBaseGrandTotal())
            && (float)$this->formatPrice($quote->getBaseGrandTotal()) > 0
            && (float)$quote->getGrandTotal() > 0;
    }

    public function start(Quote $quote, string $code): array
    {
        [$context, $credentials] = $this->context($quote, $code);
        try {
            $token = $this->client->token($credentials, $context['merchantAccount']);
        } catch (\Exception) {
            throw $this->unavailable();
        }
        if (trim($token) === '') {
            throw $this->unavailable();
        }

        return [
            'public' => [
                'amount' => $context['amount'],
                'billingCountry' => $context['billingCountry'],
                'useCvv' => $context['useCvv'],
                'verify' => $context['verify'],
                'challenge' => $context['challenge'],
                'deviceData' => $context['deviceData'],
                'clientToken' => $token,
            ],
            'private' => $context,
        ];
    }

    public function additionalData(Quote $quote, string $code, array $private, array $input): array
    {
        [$context, $credentials] = $this->context($quote, $code);
        if ($context !== $private) {
            throw new LocalizedException(__('The order or payment settings changed. Review your order again.'));
        }
        $nonce = $input[PaymentInterface::PAYMENT_METHOD_NONCE] ?? null;
        if (!is_string($nonce) || !preg_match('/\A[A-Za-z0-9_-]{20,256}\z/', $nonce) || ctype_digit($nonce)) {
            throw $this->invalid();
        }
        $result = [PaymentInterface::PAYMENT_METHOD_NONCE => $nonce];
        if ($context['deviceData']) {
            $result[PaymentInterface::DEVICE_DATA] = $this->deviceData($input[PaymentInterface::DEVICE_DATA] ?? null);
        }
        if (array_diff_key($input, $result)) {
            throw $this->invalid();
        }

        try {
            $details = $this->client->inspect($credentials, $nonce);
        } catch (\Exception) {
            throw $this->invalid();
        }
        $type = $details->details['cardType'] ?? null;
        $cardCode = is_string($type) ? (self::CARD_TYPES[$type] ?? null) : null;
        if ($details->type !== 'CreditCard' || $cardCode === null
            || !in_array($cardCode, $context['cards'], true)
            || ($details->details['isNetworkTokenized'] ?? false)
        ) {
            throw new LocalizedException(__('This card is unavailable for this order. Choose another card or payment method.'));
        }
        if ($context['verify'] && !$this->acceptedVerification($details->threeDSecureInfo ?? null)) {
            throw new LocalizedException(__('Card verification was unsuccessful. Try again or choose another payment method.'));
        }
        return $result;
    }

    private function context(Quote $quote, string $code): array
    {
        $storeId = (int)$quote->getStoreId();
        if (!$this->supports($quote, $code) || (int)$this->storeResolver->getStoreId() !== $storeId) {
            throw $this->unavailable();
        }
        $country = (string)$quote->getBillingAddress()->getCountryId();
        if (!preg_match('/\A[A-Z]{2}\z/', $country)) {
            throw $this->unavailable();
        }
        $amount = $this->formatPrice($quote->getBaseGrandTotal());
        $merchantAccount = $this->config->getMerchantAccountId($storeId);
        $credentials = $this->credentials($storeId);
        if ($credentials === null || ($merchantAccount !== null && trim($merchantAccount) !== $merchantAccount)) {
            throw $this->unavailable();
        }

        // Use the amount and billing-country rules applied by Magento's native Braintree request builders.
        $verify = $this->config->isVerify3DSecure() && (float)$amount >= $this->config->getThresholdAmount();
        $countries = $verify ? $this->config->get3DSecureSpecificCountries() : [];
        $verify = $verify && (!$countries || in_array($country, $countries, true));
        $fraudThreshold = $this->config->getFraudProtectionThreshold();
        $cards = array_values(array_intersect(
            $this->config->getAvailableCardTypes(),
            $this->config->getCountryAvailableCardTypes($country) ?: array_values(self::CARD_TYPES)
        ));
        if (!$cards) {
            throw $this->unavailable();
        }

        return [[
            'quoteId' => (int)$quote->getId(),
            'storeId' => $storeId,
            'amount' => $amount,
            'currency' => $quote->getBaseCurrencyCode(),
            'billingCountry' => $country,
            'gateway' => hash('sha256', json_encode($credentials, JSON_THROW_ON_ERROR)),
            'merchantAccount' => $merchantAccount ?: null,
            'useCvv' => $this->config->isCvvEnabled(),
            'verify' => $verify,
            'challenge' => $verify && $this->config->is3DSAlwaysRequested(),
            'deviceData' => $verify || !$fraudThreshold || (float)$amount < $fraudThreshold,
            'cards' => $cards,
        ], $credentials];
    }

    private function credentials(int $storeId): ?array
    {
        $environment = $this->config->getValue(Config::KEY_ENVIRONMENT, $storeId);
        if (!in_array($environment, [Environment::ENVIRONMENT_SANDBOX, Environment::ENVIRONMENT_PRODUCTION], true)) {
            return null;
        }
        $prefix = $environment === Environment::ENVIRONMENT_SANDBOX ? 'sandbox_' : '';
        $credentials = ['environment' => $environment];
        foreach (['merchantId' => 'merchant_id', 'publicKey' => 'public_key', 'privateKey' => 'private_key'] as $key => $field) {
            $value = $this->config->getValue($prefix . $field, $storeId);
            if (!is_string($value) || trim($value) === '') {
                return null;
            }
            $credentials[$key] = $value;
        }
        return $credentials;
    }

    private function deviceData(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 1024) {
            throw $this->invalid();
        }
        $data = json_decode($value, false, 2);
        if (!$data instanceof \stdClass || !(array)$data) {
            throw $this->invalid();
        }
        foreach ($data as $key => $id) {
            if (!in_array($key, ['correlation_id', 'device_session_id', 'fraud_merchant_id'], true)
                || !(is_string($id) || is_int($id)) || !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', (string)$id)
            ) {
                throw $this->invalid();
            }
        }
        if (empty($data->correlation_id) && empty($data->device_session_id)) {
            throw $this->invalid();
        }
        return $value;
    }

    private function acceptedVerification(mixed $verification): bool
    {
        return $verification instanceof ThreeDSecureInfo && (
            ($verification->liabilityShifted ?? null) === true
            || (($verification->liabilityShiftPossible ?? null) === false && in_array($verification->status ?? null, [
                'lookup_bypassed', 'lookup_not_enrolled', 'skipped_due_to_rule',
            ], true))
        );
    }

    private function unavailable(): LocalizedException
    {
        return new LocalizedException(__('Braintree card payment is unavailable. Choose another payment method.'));
    }

    private function invalid(): LocalizedException
    {
        return new LocalizedException(__('We could not verify your card payment. Review your order and try again.'));
    }
}
