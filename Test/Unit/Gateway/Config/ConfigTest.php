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

namespace CheckoutCom\Magento2\Test\Unit\Gateway\Config;

use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Gateway\Config\Loader;
use CheckoutCom\Magento2\Helper\Logger;
use CheckoutCom\Magento2\Helper\Utilities;
use CheckoutCom\Magento2\Provider\FlowGeneralSettings;
use CheckoutCom\Magento2\Provider\FlowPaymentMethodSettings;
use CheckoutCom\Magento2\Test\Unit\Support\PartialStubTrait;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\View\Asset\Repository;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(Config::class)]
class ConfigTest extends TestCase
{
    use PartialStubTrait;

    private const PRIVATE_KEY = 'psk_secret_value';
    private const PUBLIC_KEY = 'pk_public_value';

    private Http&Stub $request;
    private Loader&Stub $loader;

    protected function setUp(): void
    {
        $this->request = $this->createPartialStub(Http::class, ['getHeader', 'isPost']);
        $this->loader = $this->createStub(Loader::class);
    }

    private function createRequestMock(): Http&MockObject
    {
        return $this->getMockBuilder(Http::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getHeader', 'isPost'])
            ->getMock();
    }

    public function testAcceptsValidPrivateSharedKey(): void
    {
        // WHK-01
        $this->loader->method('getValue')->willReturn(self::PRIVATE_KEY);
        $request = $this->request = $this->createRequestMock();
        $request->method('getHeader')->with('Authorization')->willReturn(self::PRIVATE_KEY);
        $request->method('isPost')->willReturn(true);

        $this->assertTrue($this->createConfig()->isValidAuth('psk'));
    }

    #[DataProvider('invalidPrivateKeyProvider')]
    public function testRejectsInvalidPrivateSharedKey(string $header, bool $isPost): void
    {
        $this->loader->method('getValue')->willReturn(self::PRIVATE_KEY);
        $this->request->method('getHeader')->willReturn($header);
        $this->request->method('isPost')->willReturn($isPost);

        $this->assertFalse($this->createConfig()->isValidAuth('psk'));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function invalidPrivateKeyProvider(): array
    {
        return [
            // WHK-02
            'wrong key' => ['another_value', true],
            // WHK-02
            'different case' => [strtoupper(self::PRIVATE_KEY), true],
            // WHK-02
            'trailing space' => [self::PRIVATE_KEY . ' ', true],
            // WHK-02
            'correct key but not POST' => [self::PRIVATE_KEY, false],
        ];
    }

    public function testRejectsMissingHeader(): void
    {
        // WHK-03
        $this->loader->method('getValue')->willReturn('');
        $this->request->method('getHeader')->willReturn(false);
        $this->request->method('isPost')->willReturn(true);

        $this->assertFalse($this->createConfig()->isValidAuth('psk'));
    }

    #[DataProvider('publicKeyProvider')]
    public function testPublicKeyAuthentication(
        ?string $configuredKey,
        string $header,
        bool $isPost,
        bool $expected
    ): void {
        $this->loader->method('getValue')->willReturn($configuredKey);
        $this->request->method('getHeader')->willReturn($header);
        $this->request->method('isPost')->willReturn($isPost);

        $this->assertSame($expected, $this->createConfig()->isValidAuth('pk'));
    }

    /**
     * @return array<string, array{string|null, string, bool, bool}>
     */
    public static function publicKeyProvider(): array
    {
        return [
            // WHK-05
            'valid key with POST' => [self::PUBLIC_KEY, self::PUBLIC_KEY, true, true],
            // WHK-05
            'wrong key' => [self::PUBLIC_KEY, 'another_value', true, false],
            // WHK-05
            'valid key with GET' => [self::PUBLIC_KEY, self::PUBLIC_KEY, false, false],
            // WHK-05
            'public key not configured and empty header' => [null, '', true, false],
        ];
    }

    public function testReadsCustomHeader(): void
    {
        // WHK-06
        $this->loader->method('getValue')->willReturn(self::PRIVATE_KEY);
        $request = $this->request = $this->createRequestMock();
        $request->expects($this->once())
            ->method('getHeader')
            ->with('Cko-Signature')
            ->willReturn(self::PRIVATE_KEY);
        $request->method('isPost')->willReturn(true);

        $this->assertTrue($this->createConfig()->isValidAuth('psk', 'Cko-Signature'));
    }

    #[DataProvider('emptyHeaderNameProvider')]
    public function testFallsBackToAuthorizationHeader(string $headerName): void
    {
        $this->loader->method('getValue')->willReturn(self::PRIVATE_KEY);
        $request = $this->request = $this->createRequestMock();
        $request->expects($this->once())
            ->method('getHeader')
            ->with('Authorization')
            ->willReturn(self::PRIVATE_KEY);
        $request->method('isPost')->willReturn(true);

        $this->assertTrue($this->createConfig()->isValidAuth('psk', $headerName));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function emptyHeaderNameProvider(): array
    {
        return [
            // WHK-06
            'empty header name' => [''],
            // WHK-06
            'zero header name' => ['0'],
        ];
    }

    #[DataProvider('unknownTypeProvider')]
    public function testRejectsUnknownType(string $type): void
    {
        // WHK-07
        $loader = $this->loader = $this->createMock(Loader::class);
        $loader->expects($this->never())->method('getValue');
        $this->request->method('getHeader')->willReturn(self::PRIVATE_KEY);
        $this->request->method('isPost')->willReturn(true);

        $this->assertFalse($this->createConfig()->isValidAuth($type));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownTypeProvider(): array
    {
        return [
            // WHK-07
            'uppercase PSK' => ['PSK'],
            // WHK-07
            'sk' => ['sk'],
            // WHK-07
            'empty type' => [''],
        ];
    }

    private function createConfig(): Config
    {
        return new Config(
            $this->createStub(Repository::class),
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->request,
            $this->loader,
            $this->createStub(Utilities::class),
            $this->createStub(Logger::class),
            $this->createStub(FlowGeneralSettings::class),
            $this->createStub(FlowPaymentMethodSettings::class),
            $this->createStub(LoggerInterface::class)
        );
    }
}
