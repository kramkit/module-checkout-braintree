<?php
declare(strict_types=1);

namespace KramKit\CheckoutBraintree\Plugin;

use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\LocalizedException;
use PayPal\Braintree\Gateway\Config\Config;

/** Convert Magento's stored decimal string for the native Braintree 4.8 typed getter. */
class FraudThreshold
{
    public function __construct(private readonly Http $request)
    {
    }

    public function afterGetValue(Config $subject, mixed $result, $field): mixed
    {
        if ($field !== Config::FRAUD_PROTECTION_THRESHOLD || !is_string($result)
            || !in_array($this->request->getFullActionName(), [
                'checkout_kramkit_update', 'checkout_kramkit_complete'
            ], true)) {
            return $result;
        }
        if (trim($result) === '') {
            return null;
        }
        if (!is_numeric($result) || !is_finite((float)$result) || (float)$result < 0) {
            throw new LocalizedException(__('Check the Braintree fraud protection threshold.'));
        }
        return (float)$result;
    }
}
