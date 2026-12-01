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

use CheckoutCom\Magento2\Model\Service\FlowSessionCurrencyGuard;
use CheckoutCom\Magento2\Test\Unit\Support\PartialStubTrait;
use Magento\Checkout\Model\Session;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(FlowSessionCurrencyGuard::class)]
class FlowSessionCurrencyGuardTest extends TestCase
{
    use PartialStubTrait;

    #[DataProvider('currencyChangeProvider')]
    public function testDetectsCurrencyChange(
        ?array $sessions,
        string $sessionId,
        string $currency,
        bool $expected
    ): void
    {
        // PLC-19
        $session = $this->createSession($sessions);
        $guard = new FlowSessionCurrencyGuard($session);

        $this->assertSame($expected, $guard->hasCurrencyChanged($sessionId, $currency));
    }

    public static function currencyChangeProvider(): array
    {
        $map = ['sid' => 'EUR'];

        return [
            'same currency' => [$map, 'sid', 'EUR', false],
            'different currency' => [$map, 'sid', 'USD', true],
            'different case' => [$map, 'sid', 'eur', true],
            'other session id' => [$map, 'other', 'EUR', true],
            'no map' => [null, 'sid', 'EUR', true],
        ];
    }

    #[DataProvider('emptySessionIdProvider')]
    public function testTreatsEmptySessionIdAsChanged(?string $sessionId): void
    {
        // PLC-20
        $session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__call'])
            ->getMock();
        $session->expects($this->never())->method('__call');
        $guard = new FlowSessionCurrencyGuard($session);

        $this->assertTrue($guard->hasCurrencyChanged($sessionId, 'EUR'));
    }

    public static function emptySessionIdProvider(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'zero string' => ['0'],
        ];
    }

    #[DataProvider('sessionCurrencyProvider')]
    public function testReturnsRecordedSessionCurrency(?array $sessions, ?string $sessionId, ?string $expected): void
    {
        // PLC-19
        $guard = new FlowSessionCurrencyGuard($this->createSession($sessions));

        $this->assertSame($expected, $guard->getSessionCurrency($sessionId));
    }

    public static function sessionCurrencyProvider(): array
    {
        $map = ['sid' => 'EUR', 'other' => 'USD'];

        return [
            'known session' => [$map, 'sid', 'EUR'],
            'another known session' => [$map, 'other', 'USD'],
            'unknown session' => [$map, 'missing', null],
            'no map' => [null, 'sid', null],
        ];
    }

    #[DataProvider('emptySessionIdProvider')]
    public function testReturnsNoCurrencyForEmptySessionId(?string $sessionId): void
    {
        // PLC-20
        $session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__call'])
            ->getMock();
        $session->expects($this->never())->method('__call');
        $guard = new FlowSessionCurrencyGuard($session);

        $this->assertNull($guard->getSessionCurrency($sessionId));
    }

    private function createSession(?array $sessions): Session
    {
        $session = $this->createPartialStub(Session::class, ['__call']);
        $session->method('__call')->willReturnCallback(
            function (string $method) use ($sessions) {
                $this->assertSame('getFlowSessionCurrencies', $method);

                return $sessions;
            }
        );

        return $session;
    }
}
