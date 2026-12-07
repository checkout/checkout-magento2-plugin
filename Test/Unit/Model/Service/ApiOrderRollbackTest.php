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
use CheckoutCom\Magento2\Model\Service\ApiOrderRollback;
use CheckoutCom\Magento2\Model\Service\OrderHandlerService;
use CheckoutCom\Magento2\Model\Service\OrderStatusHandlerService;
use Magento\Framework\Registry;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ApiOrderRollback::class)]
class ApiOrderRollbackTest extends TestCase
{
    private const ORDER_ID = 42;

    private Config&Stub $config;
    private OrderHandlerService&Stub $orderHandler;
    private OrderStatusHandlerService&Stub $orderStatusHandler;
    private OrderManagementInterface&Stub $orderManagement;
    private OrderRepositoryInterface&Stub $orderRepository;
    private Registry&Stub $registry;

    protected function setUp(): void
    {
        $this->config = $this->createStub(Config::class);
        $this->orderHandler = $this->createStub(OrderHandlerService::class);
        $this->orderStatusHandler = $this->createStub(OrderStatusHandlerService::class);
        $this->orderManagement = $this->createStub(OrderManagementInterface::class);
        $this->orderRepository = $this->createStub(OrderRepositoryInterface::class);
        $this->registry = $this->createStub(Registry::class);
    }

    private function createRollback(
        ?Config $config = null,
        ?OrderHandlerService $orderHandler = null,
        ?OrderStatusHandlerService $orderStatusHandler = null,
        ?OrderManagementInterface $orderManagement = null,
        ?OrderRepositoryInterface $orderRepository = null,
        ?Registry $registry = null
    ): ApiOrderRollback {
        return new ApiOrderRollback(
            $config ?? $this->config,
            $orderHandler ?? $this->orderHandler,
            $orderStatusHandler ?? $this->orderStatusHandler,
            $orderManagement ?? $this->orderManagement,
            $orderRepository ?? $this->orderRepository,
            $registry ?? $this->registry
        );
    }

    public function testRollbackInOrderFirstMode(): void
    {
        // PLC-29
        $order = $this->createOrder(Order::STATE_NEW);
        $log = [];
        $this->config->method('isPaymentWithOrderFirst')->willReturn(true);
        $orderStatusHandler = $this->createMock(OrderStatusHandlerService::class);
        $orderHandler = $this->createMock(OrderHandlerService::class);
        $orderStatusHandler->expects($this->once())->method('handleFailedPayment')->with($order)
            ->willReturnCallback(function () use (&$log): void {
                $log[] = 'handleFailedPayment';
            });
        $orderHandler->expects($this->once())->method('deleteOrder')->with($order)
            ->willReturnCallback(function () use (&$log): void {
                $log[] = 'deleteOrder';
            });

        $this->createRollback(orderHandler: $orderHandler, orderStatusHandler: $orderStatusHandler)->rollback($order);

        $this->assertSame(['handleFailedPayment', 'deleteOrder'], $log);
    }

    public function testRollbackInPaymentFirstMode(): void
    {
        // PLC-29
        $order = $this->createOrder(Order::STATE_NEW);
        $log = [];
        $this->config->method('isPaymentWithOrderFirst')->willReturn(false);
        $orderStatusHandler = $this->createMock(OrderStatusHandlerService::class);
        $orderHandler = $this->createMock(OrderHandlerService::class);
        $orderStatusHandler->expects($this->never())->method('handleFailedPayment');
        $orderHandler->expects($this->once())->method('deleteOrder')->with($order)
            ->willReturnCallback(function () use (&$log): void {
                $log[] = 'deleteOrder';
            });

        $this->createRollback(orderHandler: $orderHandler, orderStatusHandler: $orderStatusHandler)->rollback($order);

        $this->assertSame(['deleteOrder'], $log);
    }

    #[DataProvider('cancelProvider')]
    public function testRollbackOnErrorCancelsInOrderFirstMode(
        string $state,
        bool $cancelResult,
        int $cancelCalls,
        bool $expected
    ): void {
        // PLC-30
        $order = $this->createOrder($state);
        $config = $this->createMock(Config::class);
        $orderManagement = $this->createMock(OrderManagementInterface::class);
        $orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $registry = $this->createMock(Registry::class);
        $config->method('isPaymentWithPaymentFirst')->willReturn(false);
        $config->method('getValue')->with('order_action_failed_payment')->willReturn('cancel');
        $orderManagement->expects($this->exactly($cancelCalls))->method('cancel')
            ->with(self::ORDER_ID)->willReturn($cancelResult);
        $orderRepository->expects($this->never())->method('delete');
        $registry->expects($this->never())->method('register');

        $rollback = $this->createRollback(
            config: $config,
            orderManagement: $orderManagement,
            orderRepository: $orderRepository,
            registry: $registry
        );

        $this->assertSame($expected, $rollback->rollbackOnError($order));
    }

    public static function cancelProvider(): array
    {
        return [
            // PLC-30
            'already canceled' => [Order::STATE_CANCELED, false, 0, true],
            // PLC-30
            'cancel succeeds' => [Order::STATE_NEW, true, 1, true],
            // PLC-30
            'cancel fails' => [Order::STATE_NEW, false, 1, false],
        ];
    }

    #[DataProvider('deleteProvider')]
    public function testRollbackOnErrorDeletesOrder(
        bool $paymentFirst,
        string $action,
        string $state,
        bool $cancelResult = true
    ): void
    {
        // PLC-31
        $order = $this->createOrder($state);
        $log = [];
        $config = $this->createMock(Config::class);
        $registry = $this->createMock(Registry::class);
        $orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $config->method('isPaymentWithPaymentFirst')->willReturn($paymentFirst);
        $config->method('getValue')->with('order_action_failed_payment')->willReturn($action);
        $this->orderManagement->method('cancel')->willReturn($cancelResult);
        $registry->expects($this->once())->method('register')->with('isSecureArea', true)
            ->willReturnCallback(function () use (&$log): void {
                $log[] = 'register';
            });
        $orderRepository->expects($this->once())->method('delete')->with($order)
            ->willReturnCallback(function () use (&$log): bool {
                $log[] = 'delete';

                return true;
            });
        $registry->expects($this->once())->method('unregister')->with('isSecureArea')
            ->willReturnCallback(function () use (&$log, $registry): Registry {
                $log[] = 'unregister';

                return $registry;
            });

        $rollback = $this->createRollback(config: $config, orderRepository: $orderRepository, registry: $registry);

        $this->assertTrue($rollback->rollbackOnError($order));
        $this->assertSame(['register', 'delete', 'unregister'], $log);
    }

    public static function deleteProvider(): array
    {
        return [
            // PLC-31
            'payment first' => [true, 'cancel', Order::STATE_NEW],
            // PLC-31
            'payment first already canceled' => [true, 'cancel', Order::STATE_CANCELED],
            // PLC-31
            'order first with delete action' => [false, 'delete', Order::STATE_NEW],
            // PLC-31
            'order first with delete action already canceled' => [false, 'delete', Order::STATE_CANCELED],
            // PLC-31
            'payment first with cancel refused' => [true, 'cancel', Order::STATE_NEW, false],
        ];
    }

    public function testRollbackOnErrorUnregistersSecureAreaWhenDeleteFails(): void
    {
        // PLC-32
        $order = $this->createOrder(Order::STATE_CANCELED);
        $registry = $this->createMock(Registry::class);
        $orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->config->method('isPaymentWithPaymentFirst')->willReturn(true);
        $registry->expects($this->once())->method('register')->with('isSecureArea', true);
        $orderRepository->expects($this->once())->method('delete')->with($order)
            ->willThrowException(new RuntimeException('delete failed'));
        $registry->expects($this->once())->method('unregister')->with('isSecureArea');
        $rollback = $this->createRollback(orderRepository: $orderRepository, registry: $registry);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('delete failed');

        $rollback->rollbackOnError($order);
    }

    #[DataProvider('quoteOrderProvider')]
    public function testFindQuoteOrder(
        bool $hasQuote,
        ?string $reservedOrderId,
        bool $isOrder,
        bool $expectsLookup,
        bool $expectsOrder
    ): void {
        // PLC-33
        $quote = null;
        if ($hasQuote) {
            $quote = $this->createStub(CartInterface::class);
            $quote->method('getReservedOrderId')->willReturn($reservedOrderId);
            $quote->method('getId')->willReturn('7');
        }
        $order = $this->createOrder(Order::STATE_NEW);

        $orderHandler = $this->createMock(OrderHandlerService::class);
        if ($expectsLookup) {
            $orderHandler->expects($this->once())->method('getOrder')
                ->with(['increment_id' => $reservedOrderId, 'quote_id' => '7'])
                ->willReturn($order);
            $orderHandler->expects($this->once())->method('isOrder')->with($order)->willReturn($isOrder);
        } else {
            $orderHandler->expects($this->never())->method('getOrder');
            $orderHandler->expects($this->never())->method('isOrder');
        }

        $rollback = $this->createRollback(orderHandler: $orderHandler);

        $this->assertSame($expectsOrder ? $order : null, $rollback->findQuoteOrder($quote));
    }

    public static function quoteOrderProvider(): array
    {
        return [
            // PLC-33
            'no quote' => [false, null, true, false, false],
            // PLC-33
            'no reserved order id' => [true, null, true, false, false],
            // PLC-33
            'empty reserved order id' => [true, '', true, false, false],
            // PLC-33
            'order found' => [true, '000000123', true, true, true],
            // PLC-33
            'lookup result is not an order' => [true, '000000123', false, true, false],
        ];
    }

    private function createOrder(string $state): OrderInterface&Stub
    {
        $order = $this->createStub(OrderInterface::class);
        $order->method('getState')->willReturn($state);
        $order->method('getEntityId')->willReturn(self::ORDER_ID);

        return $order;
    }
}
