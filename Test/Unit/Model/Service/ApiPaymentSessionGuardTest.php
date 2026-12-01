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

use Checkout\JsonSerializer;
use CheckoutCom\Magento2\Helper\Utilities;
use CheckoutCom\Magento2\Model\Service\ApiPaymentSessionGuard;
use CheckoutCom\Magento2\Model\Service\OrderHandlerService;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Api\Data\OrderInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[CoversClass(ApiPaymentSessionGuard::class)]
class ApiPaymentSessionGuardTest extends TestCase
{
    private OrderHandlerService&MockObject $orderHandler;
    private OrderInterface&Stub $order;
    private ApiPaymentSessionGuard $guard;

    protected function setUp(): void
    {
        $this->orderHandler = $this->createMock(OrderHandlerService::class);
        $this->order = $this->createStub(OrderInterface::class);
        $this->order->method('getGrandTotal')->willReturn(19.99);
        $this->order->method('getOrderCurrencyCode')->willReturn('EUR');
        $this->order->method('getIncrementId')->willReturn('000000042');
        $this->guard = new ApiPaymentSessionGuard(
            $this->orderHandler,
            new Utilities($this->createStub(Json::class), $this->createStub(JsonSerializer::class))
        );
    }

    /**
     * @param array<string, mixed> $payment
     */
    #[DataProvider('incompletePaymentProvider')]
    public function testRejectsIncompletePayment(array $payment): void
    {
        $this->orderHandler->expects($this->never())->method('amountToGateway');

        $this->assertFalse($this->guard->matchesOrder($payment, $this->order));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function incompletePaymentProvider(): array
    {
        return [
            // WHK-18
            'missing reference' => [['amount' => 1999, 'currency' => 'EUR']],
            // WHK-18
            'missing amount' => [['reference' => '000000042', 'currency' => 'EUR']],
            // WHK-18
            'missing currency' => [['reference' => '000000042', 'amount' => 1999]],
            // WHK-18
            'null reference' => [['reference' => null, 'amount' => 1999, 'currency' => 'EUR']],
            // WHK-18
            'null amount' => [['reference' => '000000042', 'amount' => null, 'currency' => 'EUR']],
            // WHK-18
            'null currency' => [['reference' => '000000042', 'amount' => 1999, 'currency' => null]],
            // WHK-18
            'empty payment' => [[]],
        ];
    }

    /**
     * @param array<string, mixed> $payment
     */
    #[DataProvider('matchingPaymentProvider')]
    public function testMatchesOrder(array $payment, string $incrementId, string $orderCurrency = 'EUR'): void
    {
        $order = $this->createStub(OrderInterface::class);
        $order->method('getIncrementId')->willReturn($incrementId);
        $order->method('getGrandTotal')->willReturn(19.99);
        $order->method('getOrderCurrencyCode')->willReturn($orderCurrency);
        $this->orderHandler->method('amountToGateway')->with(19.99, $order)->willReturn(1999.0);

        $this->assertTrue($this->guard->matchesOrder($payment, $order));
    }

    /**
     * @return array<string, array{array<string, mixed>, string, 2?: string}>
     */
    public static function matchingPaymentProvider(): array
    {
        return [
            // WHK-19
            'exact values' => [['reference' => '000000042', 'amount' => 1999, 'currency' => 'EUR'], '000000042'],
            // WHK-19
            'lowercase currency' => [['reference' => '000000042', 'amount' => 1999, 'currency' => 'eur'], '000000042'],
            // WHK-19
            'integer reference' => [['reference' => 42, 'amount' => 1999, 'currency' => 'EUR'], '42'],
            // WHK-19
            'string amount' => [['reference' => '000000042', 'amount' => '1999', 'currency' => 'EUR'], '000000042'],
            // WHK-19
            'lowercase order currency' => [
                ['reference' => '000000042', 'amount' => 1999, 'currency' => 'EUR'],
                '000000042',
                'eur',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payment
     */
    #[DataProvider('mismatchingPaymentProvider')]
    public function testRejectsMismatch(array $payment, bool $amountComputed): void
    {
        $this->orderHandler->expects($amountComputed ? $this->once() : $this->never())
            ->method('amountToGateway')
            ->willReturn(1999.0);

        $this->assertFalse($this->guard->matchesOrder($payment, $this->order));
    }

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function mismatchingPaymentProvider(): array
    {
        return [
            // WHK-20
            'reference mismatch' => [['reference' => '000000043', 'amount' => 1999, 'currency' => 'EUR'], false],
            // WHK-20
            'amount one above' => [['reference' => '000000042', 'amount' => 2000, 'currency' => 'EUR'], true],
            // WHK-20
            'amount one below' => [['reference' => '000000042', 'amount' => 1998, 'currency' => 'EUR'], true],
            // WHK-20
            'currency mismatch' => [['reference' => '000000042', 'amount' => 1999, 'currency' => 'USD'], true],
        ];
    }

    #[DataProvider('expectedAmountProvider')]
    public function testExpectedAmountRoundsGrandTotalFirst(
        float|null $grandTotal,
        float $expectedArgument,
        float|int $gatewayAmount,
        int $expected
    ): void {
        $order = $this->createStub(OrderInterface::class);
        $order->method('getGrandTotal')->willReturn($grandTotal);
        $this->orderHandler->expects($this->once())
            ->method('amountToGateway')
            ->with($expectedArgument, $order)
            ->willReturn($gatewayAmount);

        $this->assertSame($expected, $this->guard->getExpectedAmount($order));
    }

    /**
     * @return array<string, array{float|null, float, float|int, int}>
     */
    public static function expectedAmountProvider(): array
    {
        return [
            // WHK-22
            'total rounded to two decimals' => [19.999, 20.0, 2000.0, 2000],
            // WHK-22
            'grand total 1.234' => [1.234, 1.23, 1230.0, 1230],
            // WHK-22
            'conversion rounded to integer' => [29.0, 29.0, 28.999999, 29],
            // WHK-22
            'conversion rounded down' => [20.0, 20.0, 2000.4, 2000],
            // WHK-22
            'null grand total' => [null, 0.0, 0, 0],
        ];
    }
}
