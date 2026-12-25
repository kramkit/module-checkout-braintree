# KramKit Checkout Braintree

Accept new Braintree cards on the separate KramKit payment page. Braintree Hosted Fields collect the card details in provider iframes. The page submits a single-use payment method nonce to Magento. Magento's native Braintree payment method handles authorization, capture, invoice, refund and void.

## Install with Composer

This release candidate is for staging and provider sandbox testing. From your staging Magento project root, install the exact candidate with Composer.

```sh
composer require 'kramkit/module-checkout-braintree:0.1.0-rc.1'
```

## Setup

1. Install KramKit Checkout 0.6.2 or a later 0.6 release and Adobe Commerce or Magento Open Source with `paypal/module-braintree-core` 4.8.x and PHP 8.3 or later as supported by those dependencies.
2. Enable `PayPal_Braintree` and `KramKit_CheckoutBraintree`. Run the usual Magento upgrade, compilation and static content deployment steps for the storefront.
3. Configure and enable Braintree credit cards in Magento under **Stores > Configuration > Sales > Payment Methods**. Use a Braintree sandbox account for initial testing. If you enter a merchant account ID, choose the account that settles in the website's base currency. With no ID, Braintree uses the default account.
4. In KramKit Checkout, add Braintree Credit Card to the allowed methods. Use HTTPS for the storefront and keep the native Braintree Content Security Policy sources enabled for Hosted Fields, 3-D Secure and device collection.

Card number, expiry and the optional security code are entered after order review. Checkout uses the store's configured Braintree card types and billing-country restrictions. The native 3-D Secure threshold and country rules determine when the page loads the 3-D Secure SDK. If applicable, the page also uses the merchant's challenge request setting. Follow the normal Magento workflow to configure Advanced Fraud Tools and the fraud-check threshold.

The adapter checks the nonce with Braintree before passing it to Magento. A changed order amount, currency, billing country or applicable payment setting invalidates the payment page. If the card form or bank verification fails, the customer can return to review and choose another available method or use standard Magento checkout.

This adapter covers one-time payments with a newly entered card. Use standard Magento checkout for saved cards, wallets, multishipping, asynchronous checkout and stores that require Braintree-specific reCAPTCHA.

Magento updates the order from the card authorization or sale response. Braintree's `transaction_settled` and `transaction_settlement_declined` webhooks apply to ACH and SEPA Direct Debit. For card accounts using Fraud Protection Advanced or dispute notifications, configure and test Magento's native Braintree webhook in the applicable website scope.

## Verification

Run the PHPUnit tests against a Magento autoloader with KramKit Checkout 0.6.2 or a later 0.6 release and this module available. Run the SDK-mocked browser-script checks with Node.js.

```bash
vendor/bin/phpunit --bootstrap dev/tests/unit/framework/bootstrap.php --do-not-cache-result app/code/KramKit/CheckoutBraintree/Test/Unit
node --test app/code/KramKit/CheckoutBraintree/Test/Frontend/provider.test.cjs
```

In the Braintree sandbox, verify a new card without 3-D Secure, a frictionless 3-D Secure authentication, an issuer challenge and a declined payment. Check that an order change from a second tab invalidates the payment page. Confirm the successful Magento order has the expected Braintree transaction, base amount and currency. Verify capture and refund, and void a separate authorized payment. Check that the ordinary KramKit checkout and order review load without the Braintree SDK, and that only the nonce and applicable device data are submitted from the card page. For websites that use Fraud Protection Advanced, verify delivery to the native webhook and the configured order status change on a review decision.

## Provider documentation

- [Braintree Hosted Fields setup](https://developer.paypal.com/braintree/docs/guides/hosted-fields/setup-and-integration/javascript/v3/)
- [Braintree 3-D Secure with Hosted Fields](https://developer.paypal.com/braintree/docs/guides/3d-secure/step-by-step-integration/javascript/v3/)
- [Braintree device data collection](https://developer.paypal.com/braintree/docs/guides/premium-fraud-management-tools/client-side/javascript/v3)
- [Braintree payment method nonce lookup](https://developer.paypal.com/braintree/docs/reference/request/payment-method-nonce/find/php/)
- [Braintree transaction webhook availability](https://developer.paypal.com/braintree/docs/reference/general/webhooks/transaction/php)
- [Magento Braintree webhook configuration](https://experienceleague.adobe.com/en/docs/commerce-admin/config/sales/payment-methods/braintree)

## Third-party software

KramKit develops this extension independently. Product names identify compatible services and software. The trademarks belong to their respective owners. References to these products do not imply sponsorship or endorsement. The [MIT license](LICENSE) covers KramKit code. Each external package or service retains its own terms.
