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

namespace CheckoutCom\Magento2\Test\Unit\Model\Api;

use CheckoutCom\Magento2\Exception\WebhookEventAlreadyExistsException;
use CheckoutCom\Magento2\Model\Api\WebhookEntityRepository;
use CheckoutCom\Magento2\Model\Entity\WebhookEntity;
use CheckoutCom\Magento2\Model\Entity\WebhookEntityFactory;
use CheckoutCom\Magento2\Model\ResourceModel\WebhookEntity as WebhookResource;
use Exception;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[CoversClass(WebhookEntityRepository::class)]
class WebhookEntityRepositoryTest extends TestCase
{
    private WebhookResource&Stub $resource;
    private WebhookEntityFactory&Stub $factory;
    private WebhookEntity&Stub $entity;

    protected function setUp(): void
    {
        $this->resource = $this->createStub(WebhookResource::class);
        $this->factory = $this->createStub(WebhookEntityFactory::class);
        $this->entity = $this->createStub(WebhookEntity::class);
    }

    public function testSavesEntity(): void
    {
        // WHK-35
        $resource = $this->resource = $this->createMock(WebhookResource::class);
        $resource->expects($this->once())->method('save')->with($this->entity);

        $repository = $this->createRepository();

        $this->assertSame($repository, $repository->save($this->entity));
    }

    public function testConvertsDuplicateIntoWebhookEventAlreadyExistsException(): void
    {
        // WHK-36
        $original = new AlreadyExistsException(new Phrase('Event evt_1 already stored'));
        $this->resource->method('save')->willThrowException($original);

        try {
            $this->createRepository()->save($this->entity);
            $this->fail('Expected WebhookEventAlreadyExistsException was not thrown.');
        } catch (WebhookEventAlreadyExistsException $exception) {
            $this->assertSame('Event evt_1 already stored', $exception->getMessage());
            $this->assertSame($original, $exception->getPrevious());
        }
    }

    #[DataProvider('otherExceptionProvider')]
    public function testRethrowsOtherExceptions(Exception $thrown): void
    {
        // WHK-37
        $this->resource->method('save')->willThrowException($thrown);

        try {
            $this->createRepository()->save($this->entity);
            $this->fail('Expected exception was not thrown.');
        } catch (Exception $exception) {
            $this->assertSame($thrown, $exception);
        }
    }

    /**
     * @return array<string, array{Exception}>
     */
    public static function otherExceptionProvider(): array
    {
        return [
            // WHK-37
            'generic exception' => [new Exception('Database unavailable')],
            // WHK-37
            'localized exception' => [new LocalizedException(new Phrase('Unable to save webhook'))],
        ];
    }

    private function createRepository(): WebhookEntityRepository
    {
        return new WebhookEntityRepository($this->resource, $this->factory);
    }
}
