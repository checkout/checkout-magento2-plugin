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

use CheckoutCom\Magento2\Model\Service\FlowPaymentAttemptService;
use CheckoutCom\Magento2\Model\Service\FlowSessionCurrencyGuard;
use CheckoutCom\Magento2\Model\Service\FlowSubmitOrderGuard;
use Exception;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(FlowSubmitOrderGuard::class)]
class FlowSubmitOrderGuardTest extends TestCase
{
    private const PREPARED_SESSION_ID = 'sess_1';

    private LoggerInterface&MockObject $logger;
    private FlowSubmitOrderGuard $guard;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->guard = new FlowSubmitOrderGuard(
            new FlowPaymentAttemptService(),
            $this->createCurrencyGuard([self::PREPARED_SESSION_ID => 'EUR']),
            $this->logger
        );
    }

    public function testAcceptsSubmittableOrder(): void
    {
        // PLC-10
        $order = $this->createOrder('pending_payment', '000000001', 'sess_1');
        $this->logger->expects($this->never())->method('error');
        $this->logger->expects($this->never())->method('warning');

        $this->guard->assertSubmittable($order, 'sess_1');

        $this->addToAssertionCount(1);
    }

    public function testRejectsSessionNotPreparedByCheckout(): void
    {
        $order = $this->createOrder('pending_payment', '000000001', 'sess_unknown');
        $this->logger->expects($this->once())->method('error');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('The payment session does not match the order. Please try again.');

        $this->guard->assertSubmittable($order, 'sess_unknown');
    }

    #[DataProvider('notAwaitingPaymentProvider')]
    public function testRejectsOrderNotAwaitingPayment(?string $status): void
    {
        // PLC-11
        $order = $this->createOrder($status, '000000001', 'sess_1');
        $this->logger->expects($this->once())->method('error');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('This order can no longer be paid. Please try again.');

        $this->guard->assertSubmittable($order, 'sess_1');
    }

    public static function notAwaitingPaymentProvider(): array
    {
        return [
            'processing' => ['processing'],
            'canceled' => ['canceled'],
            'null status' => [null],
        ];
    }

    #[DataProvider('sessionMismatchProvider')]
    public function testRejectsSessionMismatch(?string $orderSessionId, bool $hasPayment): void
    {
        // PLC-13
        $order = $this->createOrder('pending_payment', '000000001', $orderSessionId, $hasPayment);
        $this->logger->expects($this->once())->method('error');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('The payment session does not match the order. Please try again.');

        $this->guard->assertSubmittable($order, 'sess_1');
    }

    public static function sessionMismatchProvider(): array
    {
        return [
            'different session id' => ['sess_other', true],
            'no recorded session id' => [null, true],
            'order without payment' => [null, false],
        ];
    }

    public function testLogsDifferentClientReference(): void
    {
        // PLC-14
        $order = $this->createOrder('pending_payment', '000000001', 'sess_1');
        $this->logger->expects($this->once())->method('error');

        $this->guard->assertSubmittable($order, 'sess_1', '000000002');
    }

    public function testDoesNotLogMatchingClientReference(): void
    {
        // PLC-14
        $order = $this->createOrder('pending_payment', '000000001', 'sess_1');
        $this->logger->expects($this->never())->method('error');

        $this->guard->assertSubmittable($order, 'sess_1', '000000001');

        $this->addToAssertionCount(1);
    }

    /**
     * @param array<string, string> $preparedSessions currency recorded per Flow session id
     */
    private function createCurrencyGuard(array $preparedSessions): FlowSessionCurrencyGuard
    {
        $currencyGuard = $this->createStub(FlowSessionCurrencyGuard::class);
        $currencyGuard->method('getSessionCurrency')->willReturnCallback(
            static fn (?string $sessionId): ?string => $preparedSessions[(string)$sessionId] ?? null
        );

        return $currencyGuard;
    }

    private function createOrder(
        ?string $status,
        string $incrementId,
        ?string $sessionId,
        bool $hasPayment = true
    ): OrderInterface {
        $payment = null;
        if ($hasPayment) {
            $payment = $this->createStub(OrderPaymentInterface::class);
            $payment->method('getAdditionalInformation')->willReturnMap([
                [FlowPaymentAttemptService::SESSION_ID_KEY, $sessionId],
            ]);
        }
        $order = $this->createStub(OrderInterface::class);
        $order->method('getStatus')->willReturn($status);
        $order->method('getIncrementId')->willReturn($incrementId);
        $order->method('getPayment')->willReturn($payment);

        return $order;
    }
}
