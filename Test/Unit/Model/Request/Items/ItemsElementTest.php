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

namespace CheckoutCom\Magento2\Test\Unit\Model\Request\Items;

use Checkout\JsonSerializer;
use Checkout\Payments\Product;
use Checkout\Payments\ProductFactory;
use CheckoutCom\Magento2\Helper\Utilities;
use CheckoutCom\Magento2\Model\Formatter\PriceFormatter;
use CheckoutCom\Magento2\Model\Request\Items\ItemsElement;
use CheckoutCom\Magento2\Provider\CurrenciesSettings;
use CheckoutCom\Magento2\Test\Unit\Support\PartialStubTrait;
use Magento\Directory\Model\Currency;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[CoversClass(ItemsElement::class)]
class ItemsElementTest extends TestCase
{
    use PartialStubTrait;

    private const CURRENCIES_X1 = 'BIF,DJF,GNF,ISK,KMF,XAF,CLF,XPF,JPY,PYG,RWF,KRW,VUV,VND,XOF';
    private const CURRENCIES_X1000 = 'BHD,LYD,JOD,KWD,OMR,TND';

    private StoreManagerInterface&Stub $storeManager;
    private ItemsElement $itemsElement;

    protected function setUp(): void
    {
        $factory = $this->createStub(ProductFactory::class);
        $factory->method('create')->willReturnCallback(static fn(): Product => new Product());

        $settings = $this->createStub(CurrenciesSettings::class);
        $settings->method('getCurrenciesX1Table')->willReturn(explode(',', self::CURRENCIES_X1));
        $settings->method('getCurrenciesX1000Table')->willReturn(explode(',', self::CURRENCIES_X1000));

        $this->storeManager = $this->createStub(StoreManagerInterface::class);

        $this->itemsElement = new ItemsElement(
            $factory,
            $settings,
            $this->storeManager,
            new PriceFormatter($settings),
            new Utilities($this->createStub(Json::class), $this->createStub(JsonSerializer::class))
        );
    }

    #[DataProvider('emptyItemsProvider')]
    public function testReturnsNoItemForEmptyQuote(?array $quoteItems): void
    {
        // AMT-22
        $quote = $this->createQuote($quoteItems, 'EUR', []);

        $this->assertSame([], $this->itemsElement->get($quote));
    }

    /**
     * @return array<string, array{array<int, mixed>|null}>
     */
    public static function emptyItemsProvider(): array
    {
        return [
            // AMT-22
            'empty array' => [[]],
            // AMT-22
            'null' => [null],
        ];
    }

    /**
     * @param array<string, mixed> $shippingData
     * @param array<int, array{string, float|int, float|int}> $expectedLines
     */
    #[DataProvider('itemLineProvider')]
    public function testBuildsItemLine(array $shippingData, array $expectedLines): void
    {
        $quote = $this->createQuote(
            [$this->createItem(['qty' => 3, 'row_total_incl_tax' => 59.25, 'discount_amount' => 0])],
            'EUR',
            $shippingData
        );

        $lines = $this->itemsElement->get($quote);

        $this->assertCount(count($expectedLines), $lines);
        foreach ($expectedLines as $index => [$quantity, $unitPrice, $totalAmount]) {
            $this->assertInstanceOf(Product::class, $lines[$index]);
            $this->assertSame($quantity, $lines[$index]->quantity);
            $this->assertSame($unitPrice, $lines[$index]->unit_price);
            $this->assertSame($totalAmount, $lines[$index]->total_amount);
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, array<int, array{int, float|int, float|int}>}>
     */
    public static function itemLineProvider(): array
    {
        return [
            // AMT-23
            'single item without shipping' => [
                [],
                [[3, 1975.0, 5925.0]],
            ],
            // AMT-23
            'item and flat-rate shipping' => [
                ['shipping_description' => 'Flat', 'shipping_incl_tax' => 5.0, 'shipping_amount' => 5.0],
                [[3, 1975.0, 5925.0], [1, 500.0, 500.0]],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $itemData
     */
    #[DataProvider('adjustmentProvider')]
    public function testAddsAdjustmentLineForX1Currency(
        array $itemData,
        int $expectedUnitPrice,
        int $expectedTotal,
        float $expectedAdjustment
    ): void {
        // AMT-25
        $quote = $this->createQuote([$this->createItem($itemData)], 'JPY', []);

        $lines = $this->itemsElement->get($quote);

        $this->assertCount(2, $lines);
        $this->assertSame(3, $lines[0]->quantity);
        $this->assertSame($expectedUnitPrice, $lines[0]->unit_price);
        $this->assertSame($expectedTotal, $lines[0]->total_amount);
        $this->assertSame('CKO_ADJUST', $lines[1]->reference);
        $this->assertSame(1, $lines[1]->quantity);
        $this->assertSame($expectedAdjustment, $lines[1]->unit_price);
        $this->assertSame($expectedAdjustment, $lines[1]->total_amount);
    }

    /**
     * @return array<string, array{array<string, mixed>, int, int, int}>
     */
    public static function adjustmentProvider(): array
    {
        return [
            // AMT-25
            'JPY 1000 qty 3' => [
                ['qty' => 3, 'row_total_incl_tax' => 1000, 'discount_amount' => 0],
                333,
                999,
                1.0,
            ],
            // AMT-25
            'JPY 1000 qty 3 with discount 2' => [
                ['qty' => 3, 'row_total_incl_tax' => 1000, 'discount_amount' => 2],
                332,
                996,
                2.0,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $itemData
     */
    #[DataProvider('skippedItemProvider')]
    public function testSkipsItemsWithoutQuantityOrPrice(array $itemData): void
    {
        // AMT-26
        $quote = $this->createQuote([$this->createItem($itemData)], 'EUR', []);

        $this->assertSame([], $this->itemsElement->get($quote));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function skippedItemProvider(): array
    {
        return [
            // AMT-26
            'quantity zero' => [['qty' => 0, 'row_total_incl_tax' => 10.0, 'discount_amount' => 0]],
            // AMT-26
            'quantity null' => [['qty' => null, 'row_total_incl_tax' => 10.0, 'discount_amount' => 0]],
            // AMT-26
            'free item' => [['qty' => 1, 'row_total_incl_tax' => 0, 'discount_amount' => 0]],
        ];
    }

    public function testFallsBackToStoreCurrency(): void
    {
        // AMT-28
        $currency = $this->createStub(Currency::class);
        $currency->method('getCode')->willReturn('JPY');
        $store = $this->createStub(Store::class);
        $store->method('getCurrentCurrency')->willReturn($currency);
        $this->storeManager->method('getStore')->willReturn($store);

        $quote = $this->createQuote(
            [$this->createItem(['qty' => 1, 'row_total_incl_tax' => 1000, 'discount_amount' => 0])],
            '',
            []
        );

        $lines = $this->itemsElement->get($quote);

        $this->assertCount(1, $lines);
        $this->assertSame(1000.0, $lines[0]->unit_price);
        $this->assertSame(1000.0, $lines[0]->total_amount);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createItem(array $data): Item&Stub
    {
        $item = $this->createPartialStub(Item::class);
        $item->setData($data + ['name' => 'Product', 'sku' => 'SKU-1']);

        return $item;
    }

    /**
     * @param array<int, mixed>|null $items
     * @param array<string, mixed> $shippingData
     */
    private function createQuote(?array $items, string $currencyCode, array $shippingData): Quote&Stub
    {
        $shipping = $this->createPartialStub(Address::class);
        $shipping->setData($shippingData);

        $quote = $this->createPartialStub(Quote::class, ['getItems', 'getShippingAddress']);
        $quote->setData(['quote_currency_code' => $currencyCode]);
        $quote->method('getItems')->willReturn($items);
        $quote->method('getShippingAddress')->willReturn($shipping);

        return $quote;
    }
}
