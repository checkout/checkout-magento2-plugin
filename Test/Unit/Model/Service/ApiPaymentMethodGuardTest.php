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

use CheckoutCom\Magento2\Model\Methods\AbstractMethod;
use CheckoutCom\Magento2\Model\Methods\ApplePayMethod;
use CheckoutCom\Magento2\Model\Methods\CardPaymentMethod;
use CheckoutCom\Magento2\Model\Methods\VaultMethod;
use CheckoutCom\Magento2\Model\Service\ApiPaymentMethodGuard;
use CheckoutCom\Magento2\Model\Service\MethodHandlerService;
use CheckoutCom\Magento2\Test\Unit\Support\PartialStubTrait;
use Magento\Payment\Model\Checks\Composite;
use Magento\Payment\Model\Checks\SpecificationFactory;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[CoversClass(ApiPaymentMethodGuard::class)]
class ApiPaymentMethodGuardTest extends TestCase
{
    use PartialStubTrait;

    private const STORE_ID = 3;

    private MethodHandlerService&MockObject $methodHandler;
    private SpecificationFactory&MockObject $specificationFactory;
    private ApiPaymentMethodGuard $guard;

    protected function setUp(): void
    {
        $this->methodHandler = $this->createMock(MethodHandlerService::class);
        $this->specificationFactory = $this->createMock(SpecificationFactory::class);
        $this->guard = new ApiPaymentMethodGuard($this->methodHandler, $this->specificationFactory);
    }

    public function testRefusesUnknownMethod(): void
    {
        // PLC-25
        $this->methodHandler->method('has')->with('free')->willReturn(false);
        $this->methodHandler->expects($this->never())->method('get');
        $this->specificationFactory->expects($this->never())->method('create');

        $this->assertFalse($this->guard->isAllowed('free', $this->createQuote(5)));
    }

    public function testRefusesMethodWithoutPaymentRequest(): void
    {
        // PLC-25
        $this->methodHandler->method('has')->with('checkoutcom_foreign')->willReturn(true);
        $method = $this->createMethod(AbstractMethod::class);
        $method->expects($this->never())->method('isActive');
        $method->expects($this->never())->method('isAvailable');
        $this->methodHandler->method('get')->with('checkoutcom_foreign')->willReturn($method);
        $this->specificationFactory->expects($this->never())->method('create');

        $this->assertFalse($this->guard->isAllowed('checkoutcom_foreign', $this->createQuote(5)));
    }

    #[DataProvider('vaultProvider')]
    public function testVaultRequiresCustomerQuote(int $customerId, bool $active, bool $expected): void
    {
        // PLC-26
        $method = $this->createMethod(VaultMethod::class);
        $method->method('isActive')->with(self::STORE_ID)->willReturn($active);
        $method->expects($this->never())->method('isAvailable');
        $this->methodHandler->method('has')->with('checkoutcom_vault')->willReturn(true);
        $this->methodHandler->method('get')->with('checkoutcom_vault')->willReturn($method);

        $quote = $this->createQuote($customerId);
        if ($expected) {
            $this->expectSpecificationResult($method, $quote, true);
        } else {
            $this->specificationFactory->expects($this->never())->method('create');
        }

        $this->assertSame($expected, $this->guard->isAllowed('checkoutcom_vault', $quote));
    }

    public static function vaultProvider(): array
    {
        return [
            // PLC-26
            'quote without customer' => [0, true, false],
            // PLC-26
            'customer with inactive method' => [5, false, false],
            // PLC-26
            'customer with active method' => [5, true, true],
        ];
    }

    public function testApplePayOnlyNeedsToBeActive(): void
    {
        // PLC-27
        $method = $this->createMethod(ApplePayMethod::class);
        $method->method('isActive')->with(self::STORE_ID)->willReturn(true);
        $method->expects($this->never())->method('isAvailable');
        $this->methodHandler->method('has')->with('checkoutcom_apple_pay')->willReturn(true);
        $this->methodHandler->method('get')->with('checkoutcom_apple_pay')->willReturn($method);

        $quote = $this->createQuote(0);
        $this->expectSpecificationResult($method, $quote, true);

        $this->assertTrue($this->guard->isAllowed('checkoutcom_apple_pay', $quote));
    }

    public function testApplePayInactiveIsRefused(): void
    {
        // PLC-27
        $method = $this->createMethod(ApplePayMethod::class);
        $method->method('isActive')->with(self::STORE_ID)->willReturn(false);
        $method->expects($this->never())->method('isAvailable');
        $this->methodHandler->method('has')->with('checkoutcom_apple_pay')->willReturn(true);
        $this->methodHandler->method('get')->with('checkoutcom_apple_pay')->willReturn($method);
        $this->specificationFactory->expects($this->never())->method('create');

        $this->assertFalse($this->guard->isAllowed('checkoutcom_apple_pay', $this->createQuote(0)));
    }

    public function testOtherMethodsGoThroughSpecifications(): void
    {
        // PLC-28
        $quote = $this->createQuote(0);
        $method = $this->createMethod(CardPaymentMethod::class);
        $method->method('isAvailable')->with($quote)->willReturn(true);
        $method->expects($this->never())->method('isActive');
        $this->methodHandler->method('has')->with('checkoutcom_card_payment')->willReturn(true);
        $this->methodHandler->method('get')->with('checkoutcom_card_payment')->willReturn($method);
        $this->expectSpecificationResult($method, $quote, false);

        $this->assertFalse($this->guard->isAllowed('checkoutcom_card_payment', $quote));
    }

    public function testOtherMethodsReturnSpecificationResultAsIs(): void
    {
        // PLC-28
        $quote = $this->createQuote(0);
        $method = $this->createMethod(CardPaymentMethod::class);
        $method->method('isAvailable')->with($quote)->willReturn(true);
        $this->methodHandler->method('has')->with('checkoutcom_card_payment')->willReturn(true);
        $this->methodHandler->method('get')->with('checkoutcom_card_payment')->willReturn($method);
        $this->expectSpecificationResult($method, $quote, true);

        $this->assertTrue($this->guard->isAllowed('checkoutcom_card_payment', $quote));
    }

    public function testOtherMethodsUnavailableAreRefused(): void
    {
        // PLC-28
        $quote = $this->createQuote(0);
        $method = $this->createMethod(CardPaymentMethod::class);
        $method->method('isAvailable')->with($quote)->willReturn(false);
        $this->methodHandler->method('has')->with('checkoutcom_card_payment')->willReturn(true);
        $this->methodHandler->method('get')->with('checkoutcom_card_payment')->willReturn($method);
        $this->specificationFactory->expects($this->never())->method('create');

        $this->assertFalse($this->guard->isAllowed('checkoutcom_card_payment', $quote));
    }

    private function expectSpecificationResult(MockObject $method, Quote $quote, bool $result): void
    {
        $composite = $this->createMock(Composite::class);
        $composite->expects($this->once())->method('isApplicable')->with($method, $quote)->willReturn($result);
        $this->specificationFactory->expects($this->once())->method('create')
            ->with(['country', 'currency', 'total', 'zero_total'])
            ->willReturn($composite);
    }

    private function createMethod(string $class): MockObject
    {
        return $this->getMockBuilder($class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isActive', 'isAvailable'])
            ->getMock();
    }

    private function createQuote(int $customerId): Quote&Stub
    {
        $quote = $this->createPartialStub(Quote::class);
        $quote->setData(['customer_id' => $customerId, 'store_id' => self::STORE_ID]);

        return $quote;
    }
}
