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

namespace CheckoutCom\Magento2\Test\Unit\Controller\ApplePay;

use CheckoutCom\Magento2\Controller\ApplePay\Validation;
use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Test\Unit\Support\PartialStubTrait;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(Validation::class)]
class ValidationTest extends TestCase
{
    use PartialStubTrait;

    private const METHOD_ID = 'checkoutcom_apple_pay';
    private const ERROR_URL = '{"error":"Invalid Apple Pay validation URL."}';
    private const ERROR_RESPONSE = '{"error":"Invalid response from Apple Pay endpoint."}';

    private Http&Stub $request;
    private RawFactory&Stub $rawFactory;
    private Raw&Stub $raw;
    private Curl&MockObject $curl;
    private Config&Stub $config;
    private LoggerInterface&MockObject $logger;

    /** @var array<string, mixed> */
    private array $result = [];

    protected function setUp(): void
    {
        $this->result = ['headers' => [], 'options' => []];
        $this->raw = $this->createStub(Raw::class);
        $this->raw->method('setHttpResponseCode')->willReturnCallback(function (int $code): Raw {
            $this->result['code'] = $code;
            return $this->raw;
        });
        $this->raw->method('setHeader')->willReturnCallback(function (string $name, string $value): Raw {
            $this->result['headers'][$name] = $value;
            return $this->raw;
        });
        $this->raw->method('setContents')->willReturnCallback(function (string $contents): Raw {
            $this->result['contents'] = $contents;
            return $this->raw;
        });
        $this->rawFactory = $this->createStub(RawFactory::class);
        $this->rawFactory->method('create')->willReturn($this->raw);

        $this->curl = $this->createMock(Curl::class);
        $this->curl->method('setOption')->willReturnCallback(function (int $name, mixed $value): void {
            $this->result['options'][$name] = $value;
        });
        $this->config = $this->createStub(Config::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function createController(): Validation
    {
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($this->request);
        $context->method('getResponse')->willReturn($this->createStub(HttpResponse::class));
        $context->method('getResultRedirectFactory')->willReturn(
            $this->createStub(\Magento\Framework\Controller\Result\RedirectFactory::class)
        );
        $context->method('getResultFactory')->willReturn(
            $this->createStub(\Magento\Framework\Controller\ResultFactory::class)
        );
        $context->method('getObjectManager')->willReturn(
            $this->createStub(\Magento\Framework\ObjectManagerInterface::class)
        );
        $context->method('getEventManager')->willReturn(
            $this->createStub(\Magento\Framework\Event\ManagerInterface::class)
        );
        $context->method('getUrl')->willReturn($this->createStub(\Magento\Framework\UrlInterface::class));
        $context->method('getActionFlag')->willReturn(
            $this->createStub(\Magento\Framework\App\ActionFlag::class)
        );
        $context->method('getRedirect')->willReturn(
            $this->createStub(\Magento\Framework\App\Response\RedirectInterface::class)
        );
        $context->method('getView')->willReturn($this->createStub(\Magento\Framework\App\ViewInterface::class));
        $context->method('getMessageManager')->willReturn(
            $this->createStub(\Magento\Framework\Message\ManagerInterface::class)
        );

        return new Validation(
            $context,
            $this->rawFactory,
            $this->curl,
            $this->config,
            $this->logger,
            new Json()
        );
    }

    private function stubRequest(mixed $url, bool $withHost = false): void
    {
        if ($withHost) {
            $this->request = $this->getMockBuilder(Http::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['getParam', 'getServer'])
                ->getMock();
            $this->request->method('getServer')->with('HTTP_HOST')->willReturn('shop.example.com');
        } else {
            $this->request = $this->createPartialStub(Http::class, ['getParam', 'getServer']);
        }
        $this->request->method('getParam')->willReturnMap([
            ['method_id', null, self::METHOD_ID],
            ['u', null, $url],
        ]);
    }

    private function stubConfig(): void
    {
        $values = [
            'merchant_id' => 'merchant.com.example',
            'processing_certificate' => '/certs/processing.pem',
            'processing_certificate_password' => 'secret-pass',
            'merchant_id_certificate' => '/certs/merchant.pem',
        ];
        $this->config->method('getValue')->willReturnCallback(
            function (string $field, string $methodId) use ($values): string {
                $this->assertSame(self::METHOD_ID, $methodId);
                return $values[$field];
            }
        );
        $this->config->method('getStoreName')->willReturn('Example Store');
    }

    private function assertRejectedWithBadRequest(): void
    {
        $this->assertSame(400, $this->result['code']);
        $this->assertSame(self::ERROR_URL, $this->result['contents']);
        $this->assertSame('application/json', $this->result['headers']['Content-Type']);
        $this->assertSame('nosniff', $this->result['headers']['X-Content-Type-Options']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function missingOrInvalidUrlProvider(): array
    {
        return [
            // PLC-40
            'param missing' => [null],
            // PLC-40
            'param is an array' => [['https://apple-pay-gateway.apple.com/']],
            // PLC-40
            'param is an integer' => [42],
        ];
    }

    #[DataProvider('missingOrInvalidUrlProvider')]
    public function testRejectsMissingOrInvalidUrlParam(mixed $url): void
    {
        // PLC-40
        $this->stubRequest($url);
        $this->curl->expects($this->never())->method('post');
        $this->logger->expects($this->once())->method('warning')->with(
            'Apple Pay validation request rejected: URL is missing.',
            ['url' => $url]
        );

        $returned = $this->createController()->execute();

        $this->assertSame($this->raw, $returned);
        $this->assertRejectedWithBadRequest();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function disallowedUrlProvider(): array
    {
        return [
            // PLC-41
            'http scheme' => ['http://apple-pay-gateway.apple.com/paymentservices/startSession'],
            // PLC-41
            'userinfo before foreign host' => ['https://apple-pay-gateway.apple.com@example.net/'],
            // PLC-41
            'credentials' => ['https://user:pass@apple-pay-gateway.apple.com/paymentservices/startSession'],
            // PLC-41
            'port 8443' => ['https://apple-pay-gateway.apple.com:8443/paymentservices/startSession'],
            // PLC-41
            'foreign host' => ['https://example.net/paymentservices/startSession'],
            // PLC-41
            'apple.com as subdomain of foreign host' => ['https://apple-pay-gateway.apple.com.example.net/'],
            // PLC-41
            'trailing dot' => ['https://apple-pay-gateway.apple.com./paymentservices/startSession'],
        ];
    }

    #[DataProvider('disallowedUrlProvider')]
    public function testRejectsUrlOutsideAllowList(string $url): void
    {
        // PLC-41
        $this->stubRequest($url);
        $this->curl->expects($this->never())->method('post');
        $this->logger->expects($this->once())->method('warning')->with(
            'Apple Pay validation request rejected: URL is not an allow-listed Apple endpoint.',
            ['url' => $url]
        );

        $this->createController()->execute();

        $this->assertRejectedWithBadRequest();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowedUrlProvider(): array
    {
        return [
            // PLC-42
            'production host' => ['https://apple-pay-gateway.apple.com/paymentservices/startSession'],
            // PLC-42
            'china host' => ['https://cn-apple-pay-gateway.apple.com/paymentservices/startSession'],
            // PLC-42
            'pod host' => ['https://apple-pay-gateway-nc-pod5.apple.com/paymentservices/startSession'],
            // PLC-42
            'explicit port 443' => ['https://apple-pay-gateway.apple.com:443/paymentservices/startSession'],
            // PLC-42
            'uppercase host' => ['https://APPLE-PAY-GATEWAY.APPLE.COM/paymentservices/startSession'],
        ];
    }

    #[DataProvider('allowedUrlProvider')]
    public function testForwardsAllowedUrl(string $url): void
    {
        // PLC-42
        $this->stubRequest($url, true);
        $this->stubConfig();
        $body = '{"epochTimestamp":1,"merchantSessionIdentifier":"abc"}';
        $this->curl->expects($this->once())->method('post')->with($url, []);
        $this->curl->method('getBody')->willReturn($body);
        $this->logger->expects($this->never())->method('warning');

        $returned = $this->createController()->execute();

        $this->assertSame($this->raw, $returned);
        $this->assertFalse($this->result['options'][CURLOPT_FOLLOWLOCATION]);
        $this->assertSame('/certs/merchant.pem', $this->result['options'][CURLOPT_SSLCERT]);
        $this->assertSame('/certs/processing.pem', $this->result['options'][CURLOPT_SSLKEY]);
        $this->assertSame('secret-pass', $this->result['options'][CURLOPT_SSLKEYPASSWD]);
        $this->assertSame(
            '{"merchantIdentifier":"merchant.com.example", "domainName":"shop.example.com",'
            . ' "displayName":"Example Store"}',
            $this->result['options'][CURLOPT_POSTFIELDS]
        );
        $this->assertSame($body, $this->result['contents']);
        $this->assertSame('application/json', $this->result['headers']['Content-Type']);
        $this->assertSame('nosniff', $this->result['headers']['X-Content-Type-Options']);
        $this->assertArrayNotHasKey('code', $this->result);
    }

    public function testReturns502OnInvalidAppleResponse(): void
    {
        // PLC-44
        $this->stubRequest('https://apple-pay-gateway.apple.com/paymentservices/startSession', true);
        $this->stubConfig();
        $this->curl->expects($this->once())->method('post');
        $this->curl->method('getBody')->willReturn('<html>not json</html>');
        $this->logger->expects($this->once())->method('warning')->with(
            'Apple Pay validation rejected: upstream response was not valid JSON.'
        );

        $this->createController()->execute();

        $this->assertSame(502, $this->result['code']);
        $this->assertSame(self::ERROR_RESPONSE, $this->result['contents']);
        $this->assertSame('application/json', $this->result['headers']['Content-Type']);
        $this->assertSame('nosniff', $this->result['headers']['X-Content-Type-Options']);
    }
}
