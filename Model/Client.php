<?php
declare(strict_types=1);

namespace KramKit\CheckoutBraintree\Model;

use Braintree\Gateway;
use Braintree\PaymentMethodNonce;
use PayPal\Braintree\Gateway\Request\PaymentDataBuilder;

class Client
{
    public function token(array $credentials, ?string $merchantAccount): string
    {
        $options = $merchantAccount === null ? [] : [PaymentDataBuilder::MERCHANT_ACCOUNT_ID => $merchantAccount];
        return (new Gateway($credentials))->clientToken()->generate($options);
    }

    public function inspect(array $credentials, string $nonce): PaymentMethodNonce
    {
        return (new Gateway($credentials))->paymentMethodNonce()->find($nonce);
    }
}
