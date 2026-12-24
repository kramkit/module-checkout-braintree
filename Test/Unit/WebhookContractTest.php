<?php
declare(strict_types=1);

namespace KramKit\CheckoutBraintree\Test\Unit;

use Braintree\Configuration;
use Braintree\Exception\InvalidSignature;
use Braintree\Gateway;
use Braintree\WebhookNotification;
use Laminas\Stdlib\Parameters;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Api\Data\TransactionSearchResultInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\TransactionRepositoryInterface;
use Magento\Sales\Model\Order;
use PayPal\Braintree\Controller\Webhook\FraudProtection;
use PayPal\Braintree\Model\Adapter\BraintreeAdapter;
use PayPal\Braintree\Model\Webhook\Config;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WebhookContractTest extends TestCase
{
    // Braintree PHP 6.32.0 uses this fixed reference for the fraud review fixture.
    private const REFERENCE = 'my_id';

    public function testNativeSdkRejectsAnInvalidSignature(): void
    {
        $credentials = [
            'environment' => 'sandbox',
            'merchantId' => 'test-merchant',
            'publicKey' => bin2hex(random_bytes(16)),
            'privateKey' => bin2hex(random_bytes(16)),
        ];
        $sample = (new Gateway($credentials))->webhookTesting()->sampleNotification(
            WebhookNotification::TRANSACTION_REVIEWED,
            self::REFERENCE
        );
        $credentials['privateKey'] = bin2hex(random_bytes(16));
        $differentGateway = new Gateway($credentials);
        $this->expectException(InvalidSignature::class);
        $differentGateway->webhookNotification()->parse($sample['bt_signature'], $sample['bt_payload']);
    }

    /** The native controller uses the SDK's static configuration. Isolate it from other tests. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOnlySignedFraudReviewsCanUpdateTheMatchingOrder(): void
    {
        Configuration::reset();
        Configuration::environment('sandbox');
        Configuration::merchantId('test-merchant');
        Configuration::publicKey(bin2hex(random_bytes(16)));
        Configuration::privateKey(bin2hex(random_bytes(16)));
        $gateway = Configuration::gateway();
        $sample = $gateway->webhookTesting()->sampleNotification(
            WebhookNotification::TRANSACTION_REVIEWED,
            self::REFERENCE
        );
        $review = $gateway->webhookNotification()->parse($sample['bt_signature'], $sample['bt_payload']);
        self::assertSame(WebhookNotification::TRANSACTION_REVIEWED, $review->kind);
        self::assertSame(self::REFERENCE, $review->transactionReview->transactionId);
        $this->dispatchReview($sample, true);
        Configuration::privateKey(bin2hex(random_bytes(16)));
        $this->dispatchReview($sample, false);
    }

    private function dispatchReview(array $sample, bool $valid): void
    {
        $request = $this->createStub(Http::class);
        $request->method('getPost')->willReturn(new Parameters($sample));
        $results = $this->createStub(ResultFactory::class);
        $results->method('create')->willReturn($this->createStub(ResultInterface::class));
        $context = $this->createStub(Context::class);
        $context->method('getResultFactory')->willReturn($results);
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('getFraudRejectOrderStatus')->willReturn('fraud');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($valid ? self::never() : self::once())->method('info');

        $transaction = $this->createStub(TransactionInterface::class);
        $transaction->method('getOrderId')->willReturn(47);
        $matches = $this->createStub(TransactionSearchResultInterface::class);
        $matches->method('getTotalCount')->willReturn(1);
        $matches->method('getItems')->willReturn([$transaction]);
        $transactions = $this->createMock(TransactionRepositoryInterface::class);
        $transactions->expects($valid ? self::once() : self::never())->method('getList')->willReturn($matches);
        $criteria = $this->createMock(SearchCriteriaBuilder::class);
        $criteria->expects($valid ? self::once() : self::never())->method('addFilter')->with('txn_id', self::REFERENCE);
        $criteria->method('create')->willReturn($this->createStub(SearchCriteriaInterface::class));

        $order = $this->createPartialMock(Order::class, ['addCommentToStatusHistory']);
        $order->expects($valid ? self::once() : self::never())->method('addCommentToStatusHistory');
        $order->setState('payment_review');
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->expects($valid ? self::once() : self::never())->method('get')->with(47)->willReturn($order);
        $orders->expects($valid ? self::once() : self::never())->method('save')->with($order)->willReturn($order);
        $controller = new FraudProtection(
            $context, $config, $logger, $request, $this->createStub(BraintreeAdapter::class),
            $transactions, $criteria, $orders,
            $this->createStub(OrderPaymentRepositoryInterface::class),
            $this->createStub(OrderManagementInterface::class)
        );
        self::assertInstanceOf(ResultInterface::class, $controller->execute());
        self::assertSame($valid ? 'fraud' : 'payment_review', $order->getState());
    }
}
