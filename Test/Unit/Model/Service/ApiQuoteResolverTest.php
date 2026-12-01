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

use CheckoutCom\Magento2\Model\Service\ApiQuoteResolver;
use CheckoutCom\Magento2\Model\Service\QuoteHandlerService;
use CheckoutCom\Magento2\Test\Unit\Support\PartialStubTrait;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteIdMask;
use Magento\Quote\Model\QuoteIdMaskFactory;
use Magento\Quote\Model\ResourceModel\Quote\QuoteIdMask as QuoteIdMaskResource;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[CoversClass(ApiQuoteResolver::class)]
class ApiQuoteResolverTest extends TestCase
{
    use PartialStubTrait;

    private const MASKED_ID = 'abcdefghijklmnopqrstuvwxyz012345';

    private QuoteHandlerService&Stub $quoteHandler;
    private QuoteIdMaskFactory&Stub $quoteIdMaskFactory;
    private QuoteIdMaskResource&Stub $quoteIdMaskResource;

    protected function setUp(): void
    {
        $this->quoteHandler = $this->createStub(QuoteHandlerService::class);
        $this->quoteIdMaskFactory = $this->createStub(QuoteIdMaskFactory::class);
        $this->quoteIdMaskResource = $this->createStub(QuoteIdMaskResource::class);
    }

    private function createResolver(): ApiQuoteResolver
    {
        $website = $this->createStub(Website::class);
        $website->method('getStoreIds')->willReturn([1 => 1, 2 => 2]);
        $store = $this->createStub(Store::class);
        $store->method('getWebsite')->willReturn($website);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new ApiQuoteResolver(
            $this->quoteHandler,
            $this->quoteIdMaskFactory,
            $this->quoteIdMaskResource,
            $storeManager
        );
    }

    public function testResolvesGuestMaskedQuote(): void
    {
        // PLC-21
        $quoteHandler = $this->quoteHandler = $this->createMock(QuoteHandlerService::class);
        $quote = $this->createQuote(0);
        $this->expectMaskLookup(self::MASKED_ID, 12);
        $quoteHandler->expects($this->once())
            ->method('getQuote')
            ->with([
                'entity_id' => 12,
                'is_active' => 1,
                'store_id' => ['in' => [1 => 1, 2 => 2]],
            ])
            ->willReturn($quote);
        $quoteHandler->method('isQuote')->willReturn(true);

        $this->assertSame($quote, $this->createResolver()->resolve(self::MASKED_ID, null));
    }

    #[DataProvider('foreignMaskedQuoteCallerProvider')]
    public function testRefusesQuoteOfAnotherCustomer(?int $callerId): void
    {
        // PLC-22
        $this->expectMaskLookup(self::MASKED_ID, 12);
        $this->quoteHandler->method('getQuote')->willReturn($this->createQuote(5));
        $this->quoteHandler->method('isQuote')->willReturn(true);

        $this->assertNull($this->createResolver()->resolve(self::MASKED_ID, $callerId));
    }

    public static function foreignMaskedQuoteCallerProvider(): array
    {
        return [
            'guest caller' => [null],
            'other customer' => [7],
        ];
    }

    public function testRefusesUnknownMaskedId(): void
    {
        // PLC-22
        $quoteHandler = $this->quoteHandler = $this->createMock(QuoteHandlerService::class);
        $this->expectMaskLookup(self::MASKED_ID, 0);
        $quoteHandler->expects($this->never())->method('getQuote');

        $this->assertNull($this->createResolver()->resolve(self::MASKED_ID, 5));
    }

    #[DataProvider('ownerNumericIdProvider')]
    public function testResolvesNumericIdForOwner(mixed $quoteId, int $entityId): void
    {
        // PLC-23
        $quoteIdMaskFactory = $this->quoteIdMaskFactory = $this->createMock(QuoteIdMaskFactory::class);
        $quoteHandler = $this->quoteHandler = $this->createMock(QuoteHandlerService::class);
        $quote = $this->createQuote(5);
        $quoteIdMaskFactory->expects($this->never())->method('create');
        $quoteHandler->expects($this->once())
            ->method('getQuote')
            ->with([
                'entity_id' => $entityId,
                'is_active' => 1,
                'store_id' => ['in' => [1 => 1, 2 => 2]],
            ])
            ->willReturn($quote);
        $quoteHandler->method('isQuote')->willReturn(true);

        $this->assertSame($quote, $this->createResolver()->resolve($quoteId, 5));
    }

    public static function numericIdProvider(): array
    {
        return [
            'string id' => ['12'],
            'integer id' => [12],
        ];
    }

    public static function ownerNumericIdProvider(): array
    {
        return [
            'string id' => ['12', 12],
            'integer id' => [12, 12],
            'lowest string id' => ['1', 1],
            'lowest integer id' => [1, 1],
        ];
    }

    public function testResolvesMaskedQuoteWithLowestEntityId(): void
    {
        // PLC-21
        $quoteHandler = $this->quoteHandler = $this->createMock(QuoteHandlerService::class);
        $quote = $this->createQuote(0);
        $this->expectMaskLookup(self::MASKED_ID, 1);
        $quoteHandler->expects($this->once())
            ->method('getQuote')
            ->with([
                'entity_id' => 1,
                'is_active' => 1,
                'store_id' => ['in' => [1 => 1, 2 => 2]],
            ])
            ->willReturn($quote);
        $quoteHandler->method('isQuote')->willReturn(true);

        $this->assertSame($quote, $this->createResolver()->resolve(self::MASKED_ID, null));
    }

    public function testResolvesQuoteWhoseCustomerIdIsNumericString(): void
    {
        // PLC-23
        $quote = $this->createQuote('5');
        $this->quoteHandler->method('getQuote')->willReturn($quote);
        $this->quoteHandler->method('isQuote')->willReturn(true);

        $this->assertSame($quote, $this->createResolver()->resolve('12', 5));
    }

    #[DataProvider('numericIdProvider')]
    public function testRefusesNumericIdForGuest(mixed $quoteId): void
    {
        // PLC-23
        $quoteIdMaskFactory = $this->quoteIdMaskFactory = $this->createMock(QuoteIdMaskFactory::class);
        $quoteHandler = $this->quoteHandler = $this->createMock(QuoteHandlerService::class);
        $quoteIdMaskFactory->expects($this->never())->method('create');
        $quoteHandler->expects($this->never())->method('getQuote');

        $this->assertNull($this->createResolver()->resolve($quoteId, null));
    }

    #[DataProvider('invalidIdProvider')]
    public function testRefusesInvalidIds(string $quoteId): void
    {
        // PLC-24
        $quoteIdMaskFactory = $this->quoteIdMaskFactory = $this->createMock(QuoteIdMaskFactory::class);
        $quoteHandler = $this->quoteHandler = $this->createMock(QuoteHandlerService::class);
        $quoteIdMaskFactory->expects($this->never())->method('create');
        $quoteHandler->expects($this->never())->method('getQuote');

        $this->assertNull($this->createResolver()->resolve($quoteId, 5));
    }

    public static function invalidIdProvider(): array
    {
        return [
            'negative number' => ['-1'],
            'digits followed by letters' => ['12abc'],
            'empty string' => [''],
            'thirty-one characters' => [str_repeat('a', 31)],
            'thirty-three characters' => [str_repeat('a', 33)],
        ];
    }

    public function testRefusesInactiveOrForeignQuote(): void
    {
        // PLC-24
        $quoteHandler = $this->quoteHandler = $this->createMock(QuoteHandlerService::class);
        $quoteHandler->expects($this->once())
            ->method('getQuote')
            ->willReturn($this->createQuote(5));
        $quoteHandler->method('isQuote')->willReturn(false);

        $this->assertNull($this->createResolver()->resolve('12', 5));
    }

    private function expectMaskLookup(string $maskedId, int $quoteId): void
    {
        $quoteIdMaskFactory = $this->quoteIdMaskFactory = $this->createMock(QuoteIdMaskFactory::class);
        $quoteIdMaskResource = $this->quoteIdMaskResource = $this->createMock(QuoteIdMaskResource::class);
        $mask = $this->createPartialStub(QuoteIdMask::class);
        $quoteIdMaskFactory->expects($this->once())->method('create')->willReturn($mask);
        $quoteIdMaskResource->expects($this->once())
            ->method('load')
            ->with($mask, $maskedId, 'masked_id')
            ->willReturnCallback(function (QuoteIdMask $model) use ($quoteId) {
                $model->setData(['quote_id' => $quoteId]);

                return $this->quoteIdMaskResource;
            });
    }

    private function createQuote(int|string $customerId): Quote&Stub
    {
        $quote = $this->createPartialStub(Quote::class);
        $quote->setData(['customer_id' => $customerId]);

        return $quote;
    }
}
