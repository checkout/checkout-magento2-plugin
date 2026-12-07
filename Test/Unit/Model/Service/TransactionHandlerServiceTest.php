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
use CheckoutCom\Magento2\Helper\Utilities;
use CheckoutCom\Magento2\Model\Service\InvoiceHandlerService;
use CheckoutCom\Magento2\Model\Service\TransactionHandlerService;
use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Convert\OrderFactory as ConvertorFactory;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface;
use Magento\Sales\Model\Order\Payment\Transaction\Repository;
use Magento\Sales\Model\Service\CreditmemoService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(TransactionHandlerService::class)]
class TransactionHandlerServiceTest extends TestCase
{
    private const CURRENCIES_X1 = 'BIF,DJF,GNF,ISK,KMF,XAF,CLF,XPF,JPY,PYG,RWF,KRW,VUV,VND,XOF';
    private const CURRENCIES_X1000 = 'BHD,LYD,JOD,KWD,OMR,TND';

    #[DataProvider('amountFromGatewayProvider')]
    public function testAmountFromGateway(float $amount, string $currency, float $expected): void
    {
        $service = $this->createService();

        $this->assertSame($expected, $service->amountFromGateway($amount, $this->createOrder($currency)));
    }

    /**
     * @return array<string, array{float, string, float}>
     */
    public static function amountFromGatewayProvider(): array
    {
        return [
            // AMT-12
            'EUR 1999' => [1999.0, 'EUR', 19.99],
            // AMT-12
            'KWD 1234' => [1234.0, 'KWD', 1.234],
            // AMT-12
            'JPY 1000' => [1000.0, 'JPY', 1000.0],
            // AMT-12
            'EUR 0' => [0.0, 'EUR', 0.0],
        ];
    }

    #[DataProvider('captureProvider')]
    public function testResolvesCaptureAmountFromVerifiedTotal(
        int $totalCaptured,
        float $totalInvoiced,
        float $expected
    ): void {
        $order = $this->createOrder('EUR', $totalInvoiced);
        $payload = $this->createPayload(['cko_verified_payment' => ['total_captured' => $totalCaptured]]);

        $this->assertSame(
            $expected,
            $this->createService()->resolveWebhookAmount($order, ['event_type' => 'payment_captured'], $payload)
        );
    }

    /**
     * @return array<string, array{int, float, float}>
     */
    public static function captureProvider(): array
    {
        return [
            // WHK-23
            'partly invoiced' => [15000, 50.0, 100.0],
            // WHK-23
            'nothing invoiced' => [15000, 0.0, 150.0],
            // WHK-23
            'over invoiced is clamped' => [10000, 150.0, 0.0],
        ];
    }

    #[DataProvider('refundProvider')]
    public function testResolvesRefundAmountFromVerifiedTotal(
        int $totalRefunded,
        float $alreadyRefunded,
        float $expected
    ): void {
        $order = $this->createOrder('EUR', 0.0, $alreadyRefunded);
        $payload = $this->createPayload(['cko_verified_payment' => ['total_refunded' => $totalRefunded]]);

        $this->assertSame(
            $expected,
            $this->createService()->resolveWebhookAmount($order, ['event_type' => 'payment_refunded'], $payload)
        );
    }

    /**
     * @return array<string, array{int, float, float}>
     */
    public static function refundProvider(): array
    {
        return [
            // WHK-24
            'partly refunded' => [5000, 20.0, 30.0],
            // WHK-24
            'already fully refunded' => [5000, 50.0, 0.0],
        ];
    }

    #[DataProvider('voidAndApprovedProvider')]
    public function testResolvesVoidAndApprovedAmounts(string $eventType, string $field, float $expected): void
    {
        $payload = $this->createPayload(['cko_verified_payment' => [$field => 10000]]);

        $this->assertSame(
            $expected,
            $this->createService()->resolveWebhookAmount(
                $this->createOrder('EUR'),
                ['event_type' => $eventType],
                $payload
            )
        );
    }

    /**
     * @return array<string, array{string, string, float}>
     */
    public static function voidAndApprovedProvider(): array
    {
        return [
            // WHK-25
            'voided' => ['payment_voided', 'total_voided', 100.0],
            // WHK-25
            'approved' => ['payment_approved', 'amount', 100.0],
        ];
    }

    #[DataProvider('currencyMultiplierProvider')]
    public function testResolvedAmountUsesCurrencyMultiplier(string $currency, int $total, float $expected): void
    {
        $payload = $this->createPayload(['cko_verified_payment' => ['total_voided' => $total]]);

        $this->assertSame(
            $expected,
            $this->createService()->resolveWebhookAmount(
                $this->createOrder($currency),
                ['event_type' => 'payment_voided'],
                $payload
            )
        );
    }

    /**
     * @return array<string, array{string, int, float}>
     */
    public static function currencyMultiplierProvider(): array
    {
        return [
            // WHK-26
            'JPY 15000' => ['JPY', 15000, 15000.0],
            // WHK-26
            'KWD 15005' => ['KWD', 15005, 15.005],
            // WHK-26
            'EUR default divisor' => ['EUR', 15005, 150.05],
        ];
    }

    #[DataProvider('financialEventProvider')]
    public function testThrowsWhenVerifiedDataIsMissingForCaptureOrRefund(string $eventType): void
    {
        // WHK-27
        $payload = $this->createPayload(['data' => ['amount' => 10000]]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Missing verified payment data');

        $this->createService()->resolveWebhookAmount($this->createOrder('EUR'), ['event_type' => $eventType], $payload);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function financialEventProvider(): array
    {
        return [
            // WHK-27
            'captured' => ['payment_captured'],
            // WHK-27
            'refunded' => ['payment_refunded'],
        ];
    }

    #[DataProvider('bodyAmountEventProvider')]
    public function testUsesBodyAmountForApprovedOrVoidedWithoutVerifiedData(string $eventType): void
    {
        // WHK-28
        $payload = $this->createPayload(['data' => ['amount' => 10000]]);

        $this->assertSame(
            100.0,
            $this->createService()->resolveWebhookAmount(
                $this->createOrder('EUR'),
                ['event_type' => $eventType],
                $payload
            )
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bodyAmountEventProvider(): array
    {
        return [
            // WHK-28
            'approved' => ['payment_approved'],
            // WHK-28
            'voided' => ['payment_voided'],
        ];
    }

    #[DataProvider('bodyAmountEventProvider')]
    public function testThrowsWhenBodyAmountIsMissing(string $eventType): void
    {
        // WHK-28
        $payload = $this->createPayload(['data' => []]);

        $this->expectException(LocalizedException::class);

        $this->createService()->resolveWebhookAmount($this->createOrder('EUR'), ['event_type' => $eventType], $payload);
    }

    private function createOrder(
        ?string $currencyCode,
        float $totalInvoiced = 0.0,
        float $totalRefunded = 0.0
    ): OrderInterface
    {
        $order = $this->createStub(OrderInterface::class);
        $order->method('getOrderCurrencyCode')->willReturn($currencyCode);
        $order->method('getTotalInvoiced')->willReturn($totalInvoiced);
        $order->method('getTotalRefunded')->willReturn($totalRefunded);

        return $order;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createPayload(array $data): object
    {
        return json_decode(json_encode($data));
    }

    private function createService(): TransactionHandlerService
    {
        $config = $this->createStub(Config::class);
        $config->method('getValue')->willReturnCallback(
            static fn (string $field): ?string => match ($field) {
                'currencies_x1' => self::CURRENCIES_X1,
                'currencies_x1000' => self::CURRENCIES_X1000,
                default => null,
            }
        );

        return new TransactionHandlerService(
            $this->createStub(OrderSender::class),
            $this->createStub(BuilderInterface::class),
            $this->createStub(Repository::class),
            $this->createStub(CreditmemoFactory::class),
            $this->createStub(CreditmemoService::class),
            $this->createStub(FilterBuilder::class),
            $this->createStub(SearchCriteriaBuilder::class),
            $this->createStub(Utilities::class),
            $this->createStub(InvoiceHandlerService::class),
            $config,
            $this->createStub(OrderManagementInterface::class),
            $this->createStub(ConvertorFactory::class),
            $this->createStub(OrderPaymentRepositoryInterface::class),
            $this->createStub(OrderRepositoryInterface::class),
            $this->createStub(OrderStatusHistoryRepositoryInterface::class),
            $this->createStub(Logger::class)
        );
    }
}
