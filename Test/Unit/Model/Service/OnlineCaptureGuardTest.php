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

use CheckoutCom\Magento2\Model\Service\OnlineCaptureGuard;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(OnlineCaptureGuard::class)]
class OnlineCaptureGuardTest extends TestCase
{
    public function testAllowsAdminSession(): void
    {
        // WHK-39
        $session = $this->createStub(Session::class);
        $session->method('isLoggedIn')->willReturn(true);
        $state = $this->createMock(State::class);
        $state->expects($this->never())->method('getAreaCode');

        $guard = new OnlineCaptureGuard($session, $state);

        $this->assertTrue($guard->canCaptureOnline());
    }

    #[DataProvider('areaProvider')]
    public function testDependsOnAreaWithoutAdminSession(string $areaCode, bool $expected): void
    {
        $session = $this->createStub(Session::class);
        $session->method('isLoggedIn')->willReturn(false);
        $state = $this->createStub(State::class);
        $state->method('getAreaCode')->willReturn($areaCode);

        $guard = new OnlineCaptureGuard($session, $state);

        $this->assertSame($expected, $guard->canCaptureOnline());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function areaProvider(): array
    {
        return [
            // WHK-40
            'webapi rest' => [Area::AREA_WEBAPI_REST, true],
            // WHK-40
            'webapi soap' => [Area::AREA_WEBAPI_SOAP, true],
            // WHK-40
            'frontend' => [Area::AREA_FRONTEND, false],
            // WHK-40
            'adminhtml' => [Area::AREA_ADMINHTML, false],
            // WHK-40
            'crontab' => [Area::AREA_CRONTAB, false],
            // WHK-40
            'graphql' => [Area::AREA_GRAPHQL, false],
        ];
    }

    public function testRefusesWhenAreaIsNotSet(): void
    {
        // WHK-40
        $session = $this->createStub(Session::class);
        $session->method('isLoggedIn')->willReturn(false);
        $state = $this->createStub(State::class);
        $state->method('getAreaCode')->willThrowException(new LocalizedException(new Phrase('Area code is not set')));

        $guard = new OnlineCaptureGuard($session, $state);

        $this->assertFalse($guard->canCaptureOnline());
    }
}
