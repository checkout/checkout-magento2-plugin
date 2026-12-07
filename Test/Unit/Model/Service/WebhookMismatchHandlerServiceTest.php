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
use CheckoutCom\Magento2\Model\Service\TransactionHandlerService;
use CheckoutCom\Magento2\Model\Service\WebhookMismatchHandlerService;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[CoversClass(WebhookMismatchHandlerService::class)]
class WebhookMismatchHandlerServiceTest extends TestCase
{
    private const REASON = 'Amount mismatch';

    private Config&MockObject $config;
    private OrderRepositoryInterface&MockObject $orderRepository;
    private TransactionHandlerService&Stub $transactionHandler;
    private Logger&Stub $logger;
    private Order&MockObject $order;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('getValue')->with('order_status_flagged')->willReturn('fraud');
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->transactionHandler = $this->createStub(TransactionHandlerService::class);
        $this->logger = $this->createStub(Logger::class);
        $this->order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getIncrementId',
                'getId',
                'getState',
                'hasInvoices',
                'getTotalPaid',
                'setStatus',
                'addCommentToStatusHistory',
            ])
            ->getMock();
        $this->order->method('getIncrementId')->willReturn('000000042');
        $this->order->method('getId')->willReturn(42);
    }

    public function testFlagsUnpaidOrder(): void
    {
        // WHK-29
        $logger = $this->logger = $this->createMock(Logger::class);
        $transactionHandler = $this->transactionHandler = $this->createMock(TransactionHandlerService::class);
        $this->order->method('getState')->willReturn(Order::STATE_NEW);
        $this->order->method('hasInvoices')->willReturn(false);
        $this->order->method('getTotalPaid')->willReturn('0.0000');
        $transactionHandler->method('getTransactions')->with(42)->willReturn([]);

        $logger->expects($this->once())
            ->method('critical')
            ->with('Order 000000042: ' . self::REASON);
        $this->order->expects($this->once())->method('setStatus')->with('fraud');
        $this->order->expects($this->once())
            ->method('addCommentToStatusHistory')
            ->with(self::REASON, 'fraud');
        $this->orderRepository->expects($this->once())->method('save')->with($this->order);

        $this->createService()->flagOrder($this->order, self::REASON);
    }

    #[DataProvider('finalStateProvider')]
    public function testOnlyCommentsFinalOrders(string $state): void
    {
        // WHK-30
        $transactionHandler = $this->transactionHandler = $this->createMock(TransactionHandlerService::class);
        $this->order->method('getState')->willReturn($state);
        $this->order->expects($this->never())->method('hasInvoices');
        $transactionHandler->expects($this->never())->method('getTransactions');

        $this->order->expects($this->never())->method('setStatus');
        $this->order->expects($this->once())
            ->method('addCommentToStatusHistory')
            ->with(self::REASON);
        $this->orderRepository->expects($this->once())->method('save')->with($this->order);

        $this->createService()->flagOrder($this->order, self::REASON);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function finalStateProvider(): array
    {
        return [
            // WHK-30
            'canceled' => [Order::STATE_CANCELED],
            // WHK-30
            'closed' => [Order::STATE_CLOSED],
            // WHK-30
            'complete' => [Order::STATE_COMPLETE],
        ];
    }

    /**
     * @param array<int, string> $transactionTypes
     */
    #[DataProvider('paidOrderProvider')]
    public function testOnlyCommentsPaidOrders(bool $hasInvoices, string $totalPaid, array $transactionTypes): void
    {
        // WHK-31
        $this->order->method('getState')->willReturn(Order::STATE_NEW);
        $this->order->method('hasInvoices')->willReturn($hasInvoices);
        $this->order->method('getTotalPaid')->willReturn($totalPaid);
        $this->transactionHandler->method('getTransactions')->willReturn(
            $this->createTransactions($transactionTypes)
        );

        $this->order->expects($this->never())->method('setStatus');
        $this->order->expects($this->once())
            ->method('addCommentToStatusHistory')
            ->with(self::REASON);
        $this->orderRepository->expects($this->once())->method('save')->with($this->order);

        $this->createService()->flagOrder($this->order, self::REASON);
    }

    /**
     * @return array<string, array{bool, string, array<int, string>}>
     */
    public static function paidOrderProvider(): array
    {
        return [
            // WHK-31
            'has an invoice' => [true, '0.0000', []],
            // WHK-31
            'total paid 0.01' => [false, '0.0100', []],
            // WHK-31
            'authorization transaction' => [false, '0.0000', [TransactionInterface::TYPE_AUTH]],
            // WHK-31
            'capture transaction' => [false, '0.0000', [TransactionInterface::TYPE_CAPTURE]],
        ];
    }

    public function testFlagsOrderWithOnlyVoidOrRefundTransactions(): void
    {
        // WHK-32
        $this->order->method('getState')->willReturn(Order::STATE_NEW);
        $this->order->method('hasInvoices')->willReturn(false);
        $this->order->method('getTotalPaid')->willReturn('0.0000');
        $this->transactionHandler->method('getTransactions')->willReturn(
            $this->createTransactions([TransactionInterface::TYPE_VOID, TransactionInterface::TYPE_REFUND])
        );

        $this->order->expects($this->once())->method('setStatus')->with('fraud');
        $this->order->expects($this->once())
            ->method('addCommentToStatusHistory')
            ->with(self::REASON, 'fraud');
        $this->orderRepository->expects($this->once())->method('save')->with($this->order);

        $this->createService()->flagOrder($this->order, self::REASON);
    }

    /**
     * @param array<int, string> $types
     *
     * @return array<int, TransactionInterface&Stub>
     */
    private function createTransactions(array $types): array
    {
        return array_map(function (string $type): TransactionInterface {
            $transaction = $this->createStub(TransactionInterface::class);
            $transaction->method('getTxnType')->willReturn($type);

            return $transaction;
        }, $types);
    }

    private function createService(): WebhookMismatchHandlerService
    {
        return new WebhookMismatchHandlerService(
            $this->config,
            $this->orderRepository,
            $this->transactionHandler,
            $this->logger
        );
    }
}
