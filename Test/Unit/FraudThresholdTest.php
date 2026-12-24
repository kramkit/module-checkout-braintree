<?php
declare(strict_types=1);

namespace KramKit\CheckoutBraintree\Test\Unit;

use KramKit\CheckoutBraintree\Plugin\FraudThreshold;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\LocalizedException;
use PayPal\Braintree\Gateway\Config\Config;
use PHPUnit\Framework\TestCase;

class FraudThresholdTest extends TestCase
{
    public function testOnlyConvertsTheConfiguredAmountForApprovalAndPlacement(): void
    {
        $config = $this->createStub(Config::class);
        foreach (['checkout_kramkit_update', 'checkout_kramkit_complete'] as $action) {
            $plugin = $this->plugin($action);
            self::assertSame('0', $plugin->afterGetValue($config, '0', 'active'));
            self::assertSame(125.5, $plugin->afterGetValue($config, '125.50', Config::FRAUD_PROTECTION_THRESHOLD));
            self::assertSame(0.0, $plugin->afterGetValue($config, '0', Config::FRAUD_PROTECTION_THRESHOLD));
            self::assertNull($plugin->afterGetValue($config, '', Config::FRAUD_PROTECTION_THRESHOLD));
            self::assertNull($plugin->afterGetValue($config, null, Config::FRAUD_PROTECTION_THRESHOLD));
        }
        $plugin = $this->plugin('checkout_index_index');
        self::assertSame('125.50', $plugin->afterGetValue($config, '125.50', Config::FRAUD_PROTECTION_THRESHOLD));
    }

    public function testInvalidAmountCannotChangeTheFraudPolicy(): void
    {
        $plugin = $this->plugin('checkout_kramkit_update');
        $this->expectException(LocalizedException::class);
        $plugin->afterGetValue($this->createStub(Config::class), '20invalid', Config::FRAUD_PROTECTION_THRESHOLD);
    }

    private function plugin(string $action): FraudThreshold
    {
        $request = $this->createStub(Http::class);
        $request->method('getFullActionName')->willReturn($action);
        return new FraudThreshold($request);
    }
}
