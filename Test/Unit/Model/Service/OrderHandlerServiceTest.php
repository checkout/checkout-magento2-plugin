<?php

/**
 * Checkout.com
 * Authorized and regulated as an electronic money institution
 * by the UK Financial Conduct Authority (FCA) under number 900816.
 *
 * PHP version 8
 *
 * @category  Magento2
 * @package   Checkout.com
 * @author    Platforms Development Team <platforms@checkout.com>
 * @copyright 2010-present Checkout.com all rights reserved
 * @license   https://opensource.org/licenses/mit-license.html MIT License
 * @link      https://docs.checkout.com/
 */

declare(strict_types=1);

namespace CheckoutCom\Magento2\Test\Unit\Model\Service;

use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Helper\Logger;
use CheckoutCom\Magento2\Model\Service\OrderHandlerService;
use CheckoutCom\Magento2\Model\Service\QuoteHandlerService;
use CheckoutCom\Magento2\Model\Service\TransactionHandlerService;
use Magento\Checkout\Model\Session;
use Magento\Directory\Model\Currency;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrderBuilderFactory;
use Magento\Framework\Registry;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(OrderHandlerService::class)]
class OrderHandlerServiceTest extends TestCase
{
    private const CURRENCIES_X1 = 'BIF,DJF,GNF,ISK,KMF,XAF,CLF,XPF,JPY,PYG,RWF,KRW,VUV,VND,XOF';
    private const CURRENCIES_X1000 = 'BHD,LYD,JOD,KWD,OMR,TND';

    #[DataProvider('orderCurrencyProvider')]
    public function testAmountToGatewayUsesOrderCurrency(float $amount, string $currency, float $expected): void
    {
        $service = $this->createService('USD');

        $this->assertSame($expected, $service->amountToGateway($amount, $this->createOrder($currency)));
    }

    public function testAmountToGatewayFallsBackToStoreCurrency(): void
    {
        // AMT-07
        $service = $this->createService('JPY');

        $this->assertSame(1000.0, $service->amountToGateway(1000.0, $this->createOrder(null)));
    }

    /**
     * @return array<string, array{float, string, float}>
     */
    public static function orderCurrencyProvider(): array
    {
        return [
            // AMT-06
            'EUR 19.75' => [19.75, 'EUR', 1975.0],
            // AMT-06
            'KWD 1.234' => [1.234, 'KWD', 1234.0],
            // AMT-06
            'JPY 1000' => [1000.0, 'JPY', 1000.0],
        ];
    }

    private function createOrder(?string $currencyCode): Order
    {
        $order = $this->createStub(Order::class);
        $order->method('getOrderCurrencyCode')->willReturn($currencyCode);

        return $order;
    }

    private function createService(string $storeCurrencyCode): OrderHandlerService
    {
        $currency = $this->createStub(Currency::class);
        $currency->method('getCode')->willReturn($storeCurrencyCode);

        $store = $this->createStub(Store::class);
        $store->method('getCurrentCurrency')->willReturn($currency);

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $config = $this->createStub(Config::class);
        $config->method('getValue')->willReturnCallback(
            static fn (string $field): ?string => match ($field) {
                'currencies_x1' => self::CURRENCIES_X1,
                'currencies_x1000' => self::CURRENCIES_X1000,
                default => null,
            }
        );

        return new OrderHandlerService(
            $this->createStub(Session::class),
            $this->createStub(QuoteManagement::class),
            $this->createStub(OrderRepositoryInterface::class),
            $this->createStub(SearchCriteriaBuilder::class),
            $config,
            $this->createStub(QuoteHandlerService::class),
            $storeManager,
            $this->createStub(Logger::class),
            $this->createStub(TransactionHandlerService::class),
            $this->createStub(SortOrderBuilderFactory::class),
            $this->createStub(OrderManagementInterface::class),
            $this->createStub(Registry::class)
        );
    }
}
