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

namespace CheckoutCom\Magento2\Test\Unit\Helper;

use Checkout\JsonSerializer;
use CheckoutCom\Magento2\Helper\Utilities;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Model\MethodInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(Utilities::class)]
class UtilitiesTest extends TestCase
{
    private Utilities $utilities;

    protected function setUp(): void
    {
        $this->utilities = new Utilities(
            $this->createStub(Json::class),
            $this->createStub(JsonSerializer::class)
        );
    }

    #[DataProvider('decimalsProvider')]
    public function testFormatDecimals(float|int|null $amount, float $expected): void
    {
        $this->assertSame($expected, $this->utilities->formatDecimals($amount));
    }

    /**
     * @return array<string, array{float|int|null, float}>
     */
    public static function decimalsProvider(): array
    {
        return [
            // AMT-15
            '19.999 rounds to 20' => [19.999, 20.0],
            // AMT-15
            '10.005 rounds up' => [10.005, 10.01],
            // AMT-15
            '2.675 rounds up' => [2.675, 2.68],
            // AMT-15
            '19.99 unchanged' => [19.99, 19.99],
            // AMT-15
            'zero' => [0, 0.0],
            // AMT-15
            'null' => [null, 0.0],
        ];
    }

    #[DataProvider('nonNumericProvider')]
    public function testFormatDecimalsRejectsNonNumericString(string $amount): void
    {
        // AMT-17
        $this->expectException(\TypeError::class);

        $this->utilities->formatDecimals($amount);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonNumericProvider(): array
    {
        return [
            // AMT-17
            'letters' => ['abc'],
            // AMT-17
            'empty string' => [''],
        ];
    }

    public function testSetPaymentDataKeepsOnlyTheTransactionId(): void
    {
        // AMT-18
        $calls = [];
        $paymentInfo = $this->createPaymentInfo(null, 1, $calls);
        $order = $this->createOrder($paymentInfo);

        $result = $this->utilities->setPaymentData($order, ['id' => 'pay_1', 'amount' => 1999, 'foo' => 1]);

        $this->assertSame($order, $result);
        $this->assertSame([['transaction_info', ['id' => 'pay_1']]], $calls);
    }

    public function testSetPaymentDataDoesNotOverwriteStoredTransactionIdWithEmptyOne(): void
    {
        // AMT-19
        foreach ([[], ['id' => '']] as $data) {
            $calls = [];
            $paymentInfo = $this->createPaymentInfo(['transaction_info' => ['id' => 'pay_stored']], 0, $calls);
            $order = $this->createOrder($paymentInfo);

            $result = $this->utilities->setPaymentData($order, $data);

            $this->assertSame($order, $result);
            $this->assertSame([], $calls);
        }
    }

    public function testSetPaymentDataStoresEmptyIdWhenNothingIsStored(): void
    {
        // AMT-19
        $datasets = [
            [[], []],
            [['id' => ''], ['id' => '']],
        ];
        foreach ($datasets as [$data, $expectedInfo]) {
            $calls = [];
            $paymentInfo = $this->createPaymentInfo([], 1, $calls);
            $order = $this->createOrder($paymentInfo);

            $this->utilities->setPaymentData($order, $data);

            $this->assertSame([['transaction_info', $expectedInfo]], $calls);
        }
    }

    public function testSetPaymentDataStoresApmMethodId(): void
    {
        // AMT-20
        $calls = [];
        $paymentInfo = $this->createPaymentInfo(null, 2, $calls);
        $order = $this->createOrder($paymentInfo);

        $this->utilities->setPaymentData(
            $order,
            ['id' => 'pay_1'],
            ['methodId' => 'checkoutcom_apm', 'source' => 'ideal']
        );

        $this->assertSame(
            [['transaction_info', ['id' => 'pay_1']], ['method_id', 'ideal']],
            $calls
        );
    }

    public function testSetPaymentDataStoresVaultPublicHash(): void
    {
        // AMT-20
        $calls = [];
        $paymentInfo = $this->createPaymentInfo(null, 2, $calls);
        $order = $this->createOrder($paymentInfo);

        $this->utilities->setPaymentData(
            $order,
            ['id' => 'pay_1'],
            ['methodId' => 'checkoutcom_vault', 'publicHash' => 'h']
        );

        $this->assertSame(
            [['transaction_info', ['id' => 'pay_1']], ['public_hash', 'h']],
            $calls
        );
    }

    public function testSetPaymentDataForCardStoresOnlyTransactionInfo(): void
    {
        // AMT-20
        $calls = [];
        $paymentInfo = $this->createPaymentInfo(null, 1, $calls);
        $order = $this->createOrder($paymentInfo);

        $this->utilities->setPaymentData(
            $order,
            ['id' => 'pay_1'],
            ['methodId' => 'checkoutcom_card']
        );

        $this->assertSame([['transaction_info', ['id' => 'pay_1']]], $calls);
    }

    /**
     * Build the payment info mock recording every setAdditionalInformation call.
     *
     * @param array<string, mixed>|null $stored Value returned by getAdditionalInformation (null = nothing stored)
     * @param int $expectedSets
     * @param array<int, array{string, mixed}> $calls
     */
    private function createPaymentInfo(?array $stored, int $expectedSets, array &$calls): MockObject
    {
        $paymentInfo = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAdditionalInformation', 'setAdditionalInformation'])
            ->getMock();
        $paymentInfo->method('getAdditionalInformation')->willReturn($stored ?? []);
        $paymentInfo->expects($this->exactly($expectedSets))
            ->method('setAdditionalInformation')
            ->willReturnCallback(function ($key, $value = null) use (&$calls, $paymentInfo) {
                $calls[] = [$key, $value];

                return $paymentInfo;
            });

        return $paymentInfo;
    }

    private function createOrder(MockObject $paymentInfo): OrderInterface
    {
        $method = $this->createStub(MethodInterface::class);
        $method->method('getInfoInstance')->willReturn($paymentInfo);

        $payment = $this->createStub(Payment::class);
        $payment->method('getMethodInstance')->willReturn($method);

        $order = $this->createStub(OrderInterface::class);
        $order->method('getPayment')->willReturn($payment);

        return $order;
    }
}
