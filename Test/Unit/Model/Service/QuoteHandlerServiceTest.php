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
use CheckoutCom\Magento2\Model\Service\QuoteHandlerService;
use CheckoutCom\Magento2\Model\Service\ShopperHandlerService;
use CheckoutCom\Magento2\Test\Unit\Support\PartialStubTrait;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Checkout\Model\Session;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Directory\Model\Currency;
use Magento\Directory\Model\CurrencyFactory;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(QuoteHandlerService::class)]
class QuoteHandlerServiceTest extends TestCase
{
    use PartialStubTrait;

    private const CURRENCIES_X1 = 'BIF,DJF,GNF,ISK,KMF,XAF,CLF,XPF,JPY,PYG,RWF,KRW,VUV,VND,XOF';
    private const CURRENCIES_X1000 = 'BHD,LYD,JOD,KWD,OMR,TND';

    #[DataProvider('currencyAmountProvider')]
    public function testAmountToGatewayForCurrency(float $amount, string $currency, float $expected): void
    {
        $service = $this->createService('USD');

        $this->assertSame($expected, $service->amountToGatewayForCurrency($amount, $currency));
    }

    public function testAmountToGatewayUsesQuoteCurrency(): void
    {
        // AMT-11
        $service = $this->createService('USD');

        $this->assertSame(1234.0, $service->amountToGateway(1.234, $this->createQuote('KWD')));
    }

    public function testAmountToGatewayFallsBackToStoreCurrency(): void
    {
        // AMT-11
        $service = $this->createService('JPY');

        $this->assertSame(1000.0, $service->amountToGateway(1000.0, $this->createQuote('')));
    }

    /**
     * @return array<string, array{float, string, float}>
     */
    public static function currencyAmountProvider(): array
    {
        return [
            // AMT-09
            'EUR 19.75' => [19.75, 'EUR', 1975.0],
            // AMT-09
            'KWD 1.234' => [1.234, 'KWD', 1234.0],
            // AMT-09
            'JPY 1000' => [1000.0, 'JPY', 1000.0],
            // AMT-09
            'XXX 10' => [10.0, 'XXX', 1000.0],
        ];
    }

    private function createQuote(string $currencyCode): Quote
    {
        $quote = $this->createPartialStub(Quote::class);
        $quote->setData(['quote_currency_code' => $currencyCode]);

        return $quote;
    }

    private function createService(string $storeCurrencyCode): QuoteHandlerService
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

        return new QuoteHandlerService(
            $this->createStub(Session::class),
            $this->createStub(CustomerSession::class),
            $this->createStub(CookieManagerInterface::class),
            $this->createStub(QuoteFactory::class),
            $this->createStub(CartRepositoryInterface::class),
            $storeManager,
            $this->createStub(ProductRepositoryInterface::class),
            $config,
            $this->createStub(ShopperHandlerService::class),
            $this->createStub(Logger::class),
            $this->createStub(DataObjectFactory::class),
            $this->createStub(CurrencyFactory::class)
        );
    }
}
