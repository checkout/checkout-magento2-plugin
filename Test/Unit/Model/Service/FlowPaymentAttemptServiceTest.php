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
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(FlowPaymentAttemptService::class)]
class FlowPaymentAttemptServiceTest extends TestCase
{
    public function testGeneratesRandomHexAttemptId(): void
    {
        // PLC-15
        $service = new FlowPaymentAttemptService();

        $first = $service->generateAttemptId();
        $second = $service->generateAttemptId();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $second);
        $this->assertNotSame($first, $second);
    }

    #[DataProvider('storedValueProvider')]
    public function testReadsOrderAttemptId(mixed $stored, ?string $expected): void
    {
        // PLC-16
        $order = $this->createOrder(FlowPaymentAttemptService::ATTEMPT_ID_KEY, $stored);

        $this->assertSame($expected, (new FlowPaymentAttemptService())->getOrderAttemptId($order));
    }

    #[DataProvider('storedValueProvider')]
    public function testReadsOrderSessionId(mixed $stored, ?string $expected): void
    {
        // PLC-16
        $order = $this->createOrder(FlowPaymentAttemptService::SESSION_ID_KEY, $stored);

        $this->assertSame($expected, (new FlowPaymentAttemptService())->getOrderSessionId($order));
    }

    public function testReturnsNullWithoutOrderPayment(): void
    {
        // PLC-16
        $order = $this->createStub(OrderInterface::class);
        $order->method('getPayment')->willReturn(null);
        $service = new FlowPaymentAttemptService();

        $this->assertNull($service->getOrderAttemptId($order));
        $this->assertNull($service->getOrderSessionId($order));
    }

    public static function storedValueProvider(): array
    {
        return [
            'null' => [null, null],
            'empty string' => ['', null],
            'integer' => [123, null],
            'array' => [['abc'], null],
            'non-empty string' => ['abc', 'abc'],
        ];
    }

    #[DataProvider('paymentAttemptProvider')]
    public function testReadsPaymentAttemptId(array $payment, ?string $expected): void
    {
        // PLC-17
        $this->assertSame($expected, (new FlowPaymentAttemptService())->getPaymentAttemptId($payment));
    }

    public static function paymentAttemptProvider(): array
    {
        $key = FlowPaymentAttemptService::ATTEMPT_ID_KEY;

        return [
            'empty payload' => [[], null],
            'metadata as string' => [['metadata' => 'att_1'], null],
            'empty attempt id' => [['metadata' => [$key => '']], null],
            'integer attempt id' => [['metadata' => [$key => 1]], null],
            'valid attempt id' => [['metadata' => [$key => 'att_1']], 'att_1'],
        ];
    }

    #[DataProvider('anotherAttemptProvider')]
    public function testDetectsAnotherAttempt(?string $orderAttempt, array $payment, bool $expected): void
    {
        // PLC-18
        $order = $this->createOrder(FlowPaymentAttemptService::ATTEMPT_ID_KEY, $orderAttempt);

        $this->assertSame($expected, (new FlowPaymentAttemptService())->isFromAnotherAttempt($order, $payment));
    }

    public static function anotherAttemptProvider(): array
    {
        $key = FlowPaymentAttemptService::ATTEMPT_ID_KEY;

        return [
            'different attempts' => ['A', ['metadata' => [$key => 'B']], true],
            'same attempt' => ['A', ['metadata' => [$key => 'A']], false],
            'missing order attempt' => [null, ['metadata' => [$key => 'B']], false],
            'missing payment attempt' => ['A', [], false],
            'both missing' => [null, [], false],
        ];
    }

    private function createOrder(string $key, mixed $value): OrderInterface
    {
        $payment = $this->createStub(OrderPaymentInterface::class);
        $payment->method('getAdditionalInformation')->willReturnMap([[$key, $value]]);
        $order = $this->createStub(OrderInterface::class);
        $order->method('getPayment')->willReturn($payment);

        return $order;
    }
}
