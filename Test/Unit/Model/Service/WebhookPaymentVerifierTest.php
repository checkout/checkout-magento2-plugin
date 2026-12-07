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

use CheckoutCom\Magento2\Api\WebhookInterface;
use CheckoutCom\Magento2\Exception\WebhookPaymentMismatchException;
use CheckoutCom\Magento2\Exception\WebhookStatusMismatchException;
use CheckoutCom\Magento2\Model\Service\ApiPaymentSessionGuard;
use CheckoutCom\Magento2\Model\Service\WebhookPaymentVerifier;
use Magento\Sales\Api\Data\OrderInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[CoversClass(WebhookPaymentVerifier::class)]
class WebhookPaymentVerifierTest extends TestCase
{
    private ApiPaymentSessionGuard&Stub $guard;
    private OrderInterface&Stub $order;

    protected function setUp(): void
    {
        $this->guard = $this->createStub(ApiPaymentSessionGuard::class);
        $this->order = $this->createStub(OrderInterface::class);
        $this->order->method('getIncrementId')->willReturn('000000042');
        $this->order->method('getGrandTotal')->willReturn(19.99);
        $this->order->method('getOrderCurrencyCode')->willReturn('EUR');
    }

    #[DataProvider('uncheckedEventProvider')]
    public function testSkipsUncheckedEvents(string $eventType): void
    {
        // WHK-10
        $guard = $this->guard = $this->createMock(ApiPaymentSessionGuard::class);
        $guard->expects($this->never())->method('matchesOrder');
        $guard->expects($this->never())->method('getExpectedAmount');

        $result = $this->createVerifier()->verify(
            $eventType,
            ['id' => 'pay_1', 'amount' => 1999, 'status' => 'Authorized'],
            $this->order
        );

        $this->assertSame([], $result);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function uncheckedEventProvider(): array
    {
        return [
            // WHK-10
            'payment_pending' => [WebhookInterface::PAYMENT_PENDING],
            // WHK-10
            'payment_declined' => [WebhookInterface::PAYMENT_DECLINED],
            // WHK-10
            'payment_capture_declined' => [WebhookInterface::PAYMENT_CAPTURE_DECLINED],
            // WHK-10
            'payment_expired' => [WebhookInterface::PAYMENT_EXPIRED],
            // WHK-10
            'unknown event' => ['payment_something_else'],
        ];
    }

    public function testThrowsOnPaymentMismatch(): void
    {
        // WHK-11
        $this->guard->method('matchesOrder')->willReturn(false);
        $this->guard->method('getExpectedAmount')->willReturn(1999);

        try {
            $this->createVerifier()->verify(
                WebhookInterface::PAYMENT_APPROVED,
                ['id' => 'pay_1', 'amount' => 500],
                $this->order
            );
            $this->fail('Expected a WebhookPaymentMismatchException');
        } catch (WebhookPaymentMismatchException $exception) {
            $message = $exception->getMessage();
        }

        $this->assertStringContainsString(WebhookInterface::PAYMENT_APPROVED, $message);
        $this->assertStringContainsString('pay_1', $message);
        $this->assertStringContainsString('000000042', $message);
        $this->assertStringContainsString('n/a', $message);
    }

    #[DataProvider('allowedStatusProvider')]
    public function testAcceptsAllowedStatuses(string $apiStatus, string $expectedStatus): void
    {
        $this->guard->method('matchesOrder')->willReturn(true);

        $result = $this->createVerifier()->verify(
            WebhookInterface::PAYMENT_APPROVED,
            ['id' => 'pay_1', 'amount' => 1999, 'status' => $apiStatus],
            $this->order
        );

        $this->assertSame($expectedStatus, $result['status']);
        $this->assertSame(1999, $result['amount']);
        $this->assertSame(0, $result['total_refunded']);
        $this->assertSame(0, $result['total_voided']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function allowedStatusProvider(): array
    {
        return [
            // WHK-12
            'authorized' => ['authorized', 'authorized'],
            // WHK-12
            'partially captured' => ['partially captured', 'partially captured'],
            // WHK-12
            'captured' => ['captured', 'captured'],
            // WHK-12
            'partially refunded' => ['partially refunded', 'partially refunded'],
            // WHK-12
            'refunded' => ['refunded', 'refunded'],
            // WHK-12
            'voided' => ['voided', 'voided'],
            // WHK-12
            'paid' => ['paid', 'paid'],
            // WHK-12
            'padded upper case' => [' CAPTURED ', 'captured'],
        ];
    }

    public function testStatusRejectionMessageNamesPaymentAndRawStatus(): void
    {
        // WHK-13
        $this->guard->method('matchesOrder')->willReturn(true);

        try {
            $this->createVerifier()->verify(
                WebhookInterface::PAYMENT_CAPTURED,
                ['id' => 'pay_1', 'amount' => 1999, 'status' => 'Declined'],
                $this->order
            );
            $this->fail('Expected a WebhookStatusMismatchException');
        } catch (WebhookStatusMismatchException $exception) {
            $message = $exception->getMessage();
        }

        $this->assertStringContainsString(WebhookInterface::PAYMENT_CAPTURED, $message);
        $this->assertStringContainsString('000000042', $message);
        $this->assertStringContainsString('pay_1', $message);
        $this->assertStringContainsString('"Declined"', $message);
    }

    /**
     * @param array<string, mixed> $payment
     */
    #[DataProvider('disallowedStatusProvider')]
    public function testRejectsDisallowedStatuses(string $eventType, array $payment): void
    {
        $this->guard->method('matchesOrder')->willReturn(true);

        $this->expectException(WebhookStatusMismatchException::class);

        $this->createVerifier()->verify($eventType, $payment + ['id' => 'pay_1', 'amount' => 1999], $this->order);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function disallowedStatusProvider(): array
    {
        return [
            // WHK-13
            'approved with declined' => [WebhookInterface::PAYMENT_APPROVED, ['status' => 'Declined']],
            // WHK-13
            'approved with pending' => [WebhookInterface::PAYMENT_APPROVED, ['status' => 'Pending']],
            // WHK-13
            'approved with missing status' => [WebhookInterface::PAYMENT_APPROVED, []],
            // WHK-13
            'captured with authorized' => [WebhookInterface::PAYMENT_CAPTURED, ['status' => 'Authorized']],
            // WHK-13
            'captured with voided' => [WebhookInterface::PAYMENT_CAPTURED, ['status' => 'Voided']],
            // WHK-13
            'refunded with captured' => [WebhookInterface::PAYMENT_REFUNDED, ['status' => 'Captured']],
            // WHK-13
            'voided with authorized' => [WebhookInterface::PAYMENT_VOIDED, ['status' => 'Authorized']],
            // WHK-13
            'voided with refunded' => [WebhookInterface::PAYMENT_VOIDED, ['status' => 'Refunded']],
        ];
    }

    /**
     * @param array<string, mixed> $payment
     */
    #[DataProvider('capturedBalanceResolutionProvider')]
    public function testResolvesCapturedBalance(array $payment, int $expectedTotalCaptured): void
    {
        $this->guard->method('matchesOrder')->willReturn(true);

        $result = $this->createVerifier()->verify(
            WebhookInterface::PAYMENT_APPROVED,
            $payment + ['id' => 'pay_1', 'amount' => 1999],
            $this->order
        );

        $this->assertSame($expectedTotalCaptured, $result['total_captured']);
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function capturedBalanceResolutionProvider(): array
    {
        return [
            // WHK-14
            'total_captured from balances' => [
                ['status' => 'Partially Captured', 'balances' => ['total_captured' => 500]],
                500,
            ],
            // WHK-14
            'captured without balances' => [['status' => 'Captured'], 1999],
            // WHK-14
            'paid without balances' => [['status' => 'Paid'], 1999],
            // WHK-14
            'partially captured without balances' => [['status' => 'Partially Captured'], 0],
            // WHK-14
            'balances not an array' => [['status' => 'Captured', 'balances' => 'invalid'], 1999],
        ];
    }

    /**
     * @param array<string, mixed> $balances
     * @param array<string, mixed>|null $expected
     * @param class-string<\Throwable>|null $exceptionClass
     */
    #[DataProvider('capturedBalanceProvider')]
    public function testChecksCapturedBalance(array $balances, ?array $expected, ?string $exceptionClass): void
    {
        $this->assertBalanceCheck(
            WebhookInterface::PAYMENT_CAPTURED,
            'Captured',
            $balances,
            $expected,
            $exceptionClass
        );
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>|null, string|null}>
     */
    public static function capturedBalanceProvider(): array
    {
        return [
            // WHK-15
            'zero captured' => [['total_captured' => 0], null, WebhookStatusMismatchException::class],
            // WHK-15
            'captured above amount' => [['total_captured' => 2000], null, WebhookStatusMismatchException::class],
            // WHK-15
            'partial capture' => [
                ['total_captured' => 500],
                ['status' => 'captured', 'amount' => 1999, 'total_captured' => 500,
                    'total_refunded' => 0, 'total_voided' => 0],
                null,
            ],
            // WHK-15
            'capture equal to amount' => [
                ['total_captured' => 1999],
                ['status' => 'captured', 'amount' => 1999, 'total_captured' => 1999,
                    'total_refunded' => 0, 'total_voided' => 0],
                null,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $balances
     * @param array<string, mixed>|null $expected
     * @param class-string<\Throwable>|null $exceptionClass
     */
    #[DataProvider('refundedBalanceProvider')]
    public function testChecksRefundedBalance(array $balances, ?array $expected, ?string $exceptionClass): void
    {
        $this->assertBalanceCheck(
            WebhookInterface::PAYMENT_REFUNDED,
            'Refunded',
            $balances,
            $expected,
            $exceptionClass
        );
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>|null, string|null}>
     */
    public static function refundedBalanceProvider(): array
    {
        return [
            // WHK-16
            'zero refunded' => [
                ['total_captured' => 1000, 'total_refunded' => 0],
                null,
                WebhookStatusMismatchException::class,
            ],
            // WHK-16
            'refunded above captured' => [
                ['total_captured' => 1000, 'total_refunded' => 1500],
                null,
                WebhookStatusMismatchException::class,
            ],
            // WHK-16
            'partial refund' => [
                ['total_captured' => 1000, 'total_refunded' => 400],
                ['status' => 'refunded', 'amount' => 1999, 'total_captured' => 1000,
                    'total_refunded' => 400, 'total_voided' => 0],
                null,
            ],
            // WHK-16
            'refund equal to captured' => [
                ['total_captured' => 1000, 'total_refunded' => 1000],
                ['status' => 'refunded', 'amount' => 1999, 'total_captured' => 1000,
                    'total_refunded' => 1000, 'total_voided' => 0],
                null,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $balances
     * @param array<string, mixed>|null $expected
     * @param class-string<\Throwable>|null $exceptionClass
     */
    #[DataProvider('voidedBalanceProvider')]
    public function testChecksVoidedBalance(
        string $apiStatus,
        array $balances,
        ?array $expected,
        ?string $exceptionClass
    ): void {
        $this->assertBalanceCheck(
            WebhookInterface::PAYMENT_VOIDED,
            $apiStatus,
            $balances,
            $expected,
            $exceptionClass
        );
    }

    /**
     * @return array<string, array{string, array<string, mixed>, array<string, mixed>|null, string|null}>
     */
    public static function voidedBalanceProvider(): array
    {
        return [
            // WHK-17
            'voided status with zero voided' => [
                'Voided',
                ['total_voided' => 0],
                ['status' => 'voided', 'amount' => 1999, 'total_captured' => 0,
                    'total_refunded' => 0, 'total_voided' => 0],
                null,
            ],
            // WHK-17
            'padded upper case voided status with zero voided' => [
                ' VOIDED ',
                ['total_voided' => 0],
                ['status' => 'voided', 'amount' => 1999, 'total_captured' => 0,
                    'total_refunded' => 0, 'total_voided' => 0],
                null,
            ],
            // WHK-17
            'captured status with voided balance' => [
                'Captured',
                ['total_captured' => 1000, 'total_voided' => 999],
                ['status' => 'captured', 'amount' => 1999, 'total_captured' => 1000,
                    'total_refunded' => 0, 'total_voided' => 999],
                null,
            ],
            // WHK-17
            'partially captured status with voided balance' => [
                'Partially Captured',
                ['total_captured' => 1000, 'total_voided' => 999],
                ['status' => 'partially captured', 'amount' => 1999, 'total_captured' => 1000,
                    'total_refunded' => 0, 'total_voided' => 999],
                null,
            ],
            // WHK-17
            'captured status with zero voided' => [
                'Captured',
                ['total_captured' => 1000, 'total_voided' => 0],
                null,
                WebhookStatusMismatchException::class,
            ],
            // WHK-17
            'partially captured status with zero voided' => [
                'Partially Captured',
                ['total_captured' => 1000, 'total_voided' => 0],
                null,
                WebhookStatusMismatchException::class,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $balances
     * @param array<string, mixed>|null $expected
     * @param class-string<\Throwable>|null $exceptionClass
     */
    private function assertBalanceCheck(
        string $eventType,
        string $apiStatus,
        array $balances,
        ?array $expected,
        ?string $exceptionClass
    ): void {
        $this->guard->method('matchesOrder')->willReturn(true);

        if ($exceptionClass !== null) {
            $this->expectException($exceptionClass);
        }

        $result = $this->createVerifier()->verify(
            $eventType,
            ['id' => 'pay_1', 'amount' => 1999, 'status' => $apiStatus, 'balances' => $balances],
            $this->order
        );

        $this->assertSame($expected, $result);
    }

    private function createVerifier(): WebhookPaymentVerifier
    {
        return new WebhookPaymentVerifier($this->guard);
    }
}
