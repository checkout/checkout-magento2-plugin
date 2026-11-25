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

use Checkout\HttpMetadata;
use Checkout\JsonSerializer;
use Checkout\Payments\PaymentsQueryFilterFactory;
use Checkout\Payments\Product;
use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Helper\Logger;
use CheckoutCom\Magento2\Helper\Utilities;
use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use CheckoutCom\Magento2\Model\Service\OrderHandlerService;
use CheckoutCom\Magento2\Model\Service\QuoteHandlerService;
use CheckoutCom\Magento2\Model\Service\VersionHandlerService;
use CheckoutCom\Magento2\Test\Unit\Support\PartialStubTrait;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use stdClass;

#[CoversClass(ApiHandlerService::class)]
class ApiHandlerServiceTest extends TestCase
{
    use PartialStubTrait;

    private Utilities $utilities;
    private ApiHandlerService $service;

    protected function setUp(): void
    {
        $json = $this->createStub(Json::class);
        $json->method('unserialize')->willReturn([]);
        $this->utilities = new Utilities(
            $json,
            $this->createStub(JsonSerializer::class)
        );
        $this->service = $this->createService();
    }

    private function createService(
        ?QuoteHandlerService $quoteHandler = null,
        ?Logger $logger = null
    ): ApiHandlerService {
        return new ApiHandlerService(
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(ProductMetadataInterface::class),
            $this->createStub(Config::class),
            $this->utilities,
            $logger ?? $this->createStub(Logger::class),
            $this->createStub(OrderHandlerService::class),
            $quoteHandler ?? $this->createStub(QuoteHandlerService::class),
            $this->createStub(VersionHandlerService::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(Json::class),
            $this->createStub(PaymentsQueryFilterFactory::class)
        );
    }

    public function testCreateItemsConvertsItemPriceWithQuoteCurrency(): void
    {
        // AMT-29
        $quote = $this->createQuote(
            [$this->createItem(['name' => 'Product', 'price_incl_tax' => 19.999, 'qty' => 2])],
            []
        );
        $quoteHandler = $this->createMock(QuoteHandlerService::class);
        $quoteHandler->expects($this->once())
            ->method('amountToGateway')
            ->with($this->identicalTo(20.0), $quote)
            ->willReturn(2000);

        $lines = $this->createService(quoteHandler: $quoteHandler)->createItems($quote);

        $this->assertCount(1, $lines);
        $this->assertInstanceOf(Product::class, $lines[0]);
        $this->assertSame('Product', $lines[0]->name);
        $this->assertSame(2000, $lines[0]->unit_price);
        $this->assertSame(2, $lines[0]->quantity);
    }

    public function testCreateItemsAddsZeroShippingLine(): void
    {
        // AMT-31
        $quote = $this->createQuote(
            [],
            ['shipping_description' => 'Free shipping', 'shipping_incl_tax' => null, 'shipping_amount' => null]
        );

        $lines = $this->service->createItems($quote);

        $this->assertCount(1, $lines);
        $this->assertSame('Free shipping', $lines[0]->name);
        $this->assertSame(1, $lines[0]->quantity);
        $this->assertSame(0, $lines[0]->unit_price);
        $this->assertSame(0, $lines[0]->total_amount);
    }

    public function testIsValidResponseRejectsMissingMetadata(): void
    {
        // PLC-01
        $logger = $this->createMock(Logger::class);
        $logger->expects($this->never())->method('additional');
        $service = $this->createService(logger: $logger);

        $this->assertFalse($service->isValidResponse([]));
        $this->assertFalse($service->isValidResponse(['http_metadata' => null]));
    }

    #[DataProvider('statusCodeProvider')]
    public function testIsValidResponseChecksStatusCode(int $statusCode, bool $expected): void
    {
        // PLC-02
        $response = ['http_metadata' => $this->createMetadata($statusCode)];

        $this->assertSame($expected, $this->service->isValidResponse($response));
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function statusCodeProvider(): array
    {
        return [
            // PLC-02
            'code 200' => [200, true],
            // PLC-02
            'code 201' => [201, true],
            // PLC-02
            'code 202' => [202, true],
            // PLC-02
            'code 204' => [204, false],
            // PLC-02
            'code 301' => [301, false],
            // PLC-02
            'code 400' => [400, false],
            // PLC-02
            'code 401' => [401, false],
            // PLC-02
            'code 404' => [404, false],
            // PLC-02
            'code 500' => [500, false],
        ];
    }

    #[DataProvider('foreignMetadataProvider')]
    public function testIsValidResponseRejectsForeignMetadata(mixed $metadata): void
    {
        // PLC-03
        $this->assertFalse($this->service->isValidResponse(['http_metadata' => $metadata]));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function foreignMetadataProvider(): array
    {
        $object = new stdClass();
        $object->status_code = 201;

        return [
            // PLC-03
            'array' => [['status_code' => 201]],
            // PLC-03
            'stdClass' => [$object],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('approvedPaymentProvider')]
    public function testIsApprovedPayment(array $payload, ?int $httpCode, bool $expected): void
    {
        $response = $payload;
        if ($httpCode !== null) {
            $response['http_metadata'] = $this->createMetadata($httpCode);
        }

        $this->assertSame($expected, $this->service->isApprovedPayment($response));
    }

    /**
     * @return array<string, array{array<string, mixed>, int|null, bool}>
     */
    public static function approvedPaymentProvider(): array
    {
        $redirect = ['redirect' => ['href' => 'https://3ds.example.com/redirect']];

        return [
            // PLC-04
            'PLC-04 no metadata with status Authorized' => [['status' => 'Authorized'], null, false],
            // PLC-04
            'PLC-04 no metadata with approved true' => [['approved' => true], null, false],
            // PLC-04
            'PLC-04 code 400 with status Authorized' => [['status' => 'Authorized'], 400, false],
            // PLC-04
            'PLC-04 code 400 with approved true' => [['approved' => true], 400, false],
            // PLC-05
            'PLC-05 Authorized' => [['status' => 'Authorized'], 201, true],
            // PLC-05
            'PLC-05 Captured' => [['status' => 'Captured'], 201, true],
            // PLC-05
            'PLC-05 Card Verified' => [['status' => 'Card Verified'], 201, true],
            // PLC-06
            'PLC-06 Declined' => [['status' => 'Declined'], 201, false],
            // PLC-06
            'PLC-06 Canceled' => [['status' => 'Canceled'], 201, false],
            // PLC-06
            'PLC-06 lowercase authorized' => [['status' => 'authorized'], 201, false],
            // PLC-06
            'PLC-06 Pending without link or source' => [['status' => 'Pending'], 201, false],
            // PLC-07
            'PLC-07 Pending with redirect link' => [['status' => 'Pending', '_links' => $redirect], 201, true],
            // PLC-07
            'PLC-07 Pending paypal source' => [['status' => 'Pending', 'source' => ['type' => 'paypal']], 201, true],
            // PLC-07
            'PLC-07 Pending card source without link' => [
                ['status' => 'Pending', 'source' => ['type' => 'card']],
                201,
                false,
            ],
            // PLC-08
            'PLC-08 no status approved true' => [['approved' => true], 201, true],
            // PLC-08
            'PLC-08 no status approved string true' => [['approved' => 'true'], 201, false],
            // PLC-08
            'PLC-08 no status approved 1' => [['approved' => 1], 201, false],
            // PLC-08
            'PLC-08 no status approved false' => [['approved' => false], 201, false],
            // PLC-08
            'PLC-08 no status approved missing' => [[], 201, false],
            // PLC-08
            'PLC-08 Declined with approved true' => [['status' => 'Declined', 'approved' => true], 201, false],
        ];
    }

    /**
     * @param array<string, mixed> $payment
     */
    #[DataProvider('pendingAlternativePaymentProvider')]
    public function testIsPendingAlternativePayment(array $payment, bool $expected): void
    {
        $this->assertSame($expected, ApiHandlerService::isPendingAlternativePayment($payment));
    }

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function pendingAlternativePaymentProvider(): array
    {
        return [
            // PLC-09
            'Pending ideal' => [['status' => 'Pending', 'source' => ['type' => 'ideal']], true],
            // PLC-09
            'Pending card' => [['status' => 'Pending', 'source' => ['type' => 'card']], false],
            // PLC-09
            'Pending without source' => [['status' => 'Pending'], false],
            // PLC-09
            'Authorized paypal' => [['status' => 'Authorized', 'source' => ['type' => 'paypal']], false],
            // PLC-09
            'lowercase pending paypal' => [['status' => 'pending', 'source' => ['type' => 'paypal']], false],
        ];
    }

    private function createMetadata(int $statusCode): HttpMetadata
    {
        return new HttpMetadata('Reason', $statusCode, [], 'HTTP/1.1');
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createItem(array $data): Item&Stub
    {
        $item = $this->createPartialStub(Item::class);
        $item->setData($data);

        return $item;
    }

    /**
     * @param array<int, mixed> $items
     * @param array<string, mixed> $shippingData
     */
    private function createQuote(array $items, array $shippingData): Quote&Stub
    {
        $shipping = $this->createPartialStub(Address::class);
        $shipping->setData($shippingData);

        $quote = $this->createPartialStub(Quote::class, ['getItems', 'getShippingAddress']);
        $quote->setData(['quote_currency_code' => 'EUR']);
        $quote->method('getItems')->willReturn($items);
        $quote->method('getShippingAddress')->willReturn($shipping);

        return $quote;
    }
}
