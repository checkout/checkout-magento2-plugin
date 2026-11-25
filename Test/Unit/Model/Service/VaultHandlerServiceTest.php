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

use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use CheckoutCom\Magento2\Model\Service\CardHandlerService;
use CheckoutCom\Magento2\Model\Service\VaultHandlerService;
use CheckoutCom\Magento2\Model\Vault\VaultToken;
use CheckoutCom\Magento2\Test\Unit\Support\PartialStubTrait;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\Session;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Vault\Api\Data\PaymentTokenInterface;
use Magento\Vault\Api\PaymentTokenManagementInterface;
use Magento\Vault\Api\PaymentTokenRepositoryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[CoversClass(VaultHandlerService::class)]
class VaultHandlerServiceTest extends TestCase
{
    use PartialStubTrait;

    private const CUSTOMER_ID = 5;
    private const SESSION_CUSTOMER_ID = 7;

    private PaymentTokenManagementInterface&MockObject $paymentTokenManagement;
    private CardHandlerService&Stub $cardHandler;
    private Session&Stub $customerSession;

    protected function setUp(): void
    {
        $this->paymentTokenManagement = $this->createMock(PaymentTokenManagementInterface::class);
        $this->cardHandler = $this->createStub(CardHandlerService::class);
        $this->customerSession = $this->createPartialStub(Session::class, ['getCustomer']);
    }

    private function createService(): VaultHandlerService
    {
        return new VaultHandlerService(
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(VaultToken::class),
            $this->createStub(PaymentTokenRepositoryInterface::class),
            $this->paymentTokenManagement,
            $this->customerSession,
            $this->createStub(ApiHandlerService::class),
            $this->cardHandler,
            $this->createStub(Config::class)
        );
    }

    public function testReturnsCustomerCardFromHash(): void
    {
        // PLC-34
        $other = $this->createCard('h0');
        $card = $this->createCard('h1');
        $customerSession = $this->customerSession = $this->createCustomerSessionMock();
        $customerSession->expects($this->never())->method('getCustomer');
        $this->paymentTokenManagement->expects($this->once())->method('getListByCustomerId')
            ->with(self::CUSTOMER_ID)->willReturn([$other, $card]);
        $this->markActive([$other, $card]);

        $this->assertSame($card, $this->createService()->getCardFromHash('h1', self::CUSTOMER_ID));
    }

    /**
     * @param string[] $cardHashes
     * @param string[] $activeHashes
     */
    #[DataProvider('unknownOrInactiveCardProvider')]
    public function testReturnsNullForUnknownOrInactiveCard(
        string $hash,
        array $cardHashes,
        array $activeHashes,
        bool $expectLookup
    ): void {
        // PLC-35
        $cards = [];
        $active = [];
        foreach ($cardHashes as $cardHash) {
            $card = $this->createCard($cardHash);
            $cards[] = $card;
            if (in_array($cardHash, $activeHashes, true)) {
                $active[] = $card;
            }
        }
        $this->paymentTokenManagement->expects($expectLookup ? $this->once() : $this->never())
            ->method('getListByCustomerId')->willReturn($cards);
        $this->markActive($active);

        $this->assertNull($this->createService()->getCardFromHash($hash, self::CUSTOMER_ID));
    }

    public static function unknownOrInactiveCardProvider(): array
    {
        return [
            'hash not in the customer cards' => ['h9', ['h1', 'h2'], ['h1', 'h2'], true],
            'matching card is inactive' => ['h1', ['h1', 'h2'], ['h2'], true],
            'customer without cards' => ['h1', [], [], true],
            'empty hash does not look anything up' => ['', ['h1'], ['h1'], false],
        ];
    }

    /**
     * @param mixed $customerId
     */
    #[DataProvider('sessionFallbackProvider')]
    public function testGetUserCardsFallsBackOnSessionCustomer($customerId): void
    {
        // PLC-37
        $card = $this->createCard('h1');
        $customerSession = $this->customerSession = $this->createCustomerSessionMock();
        $customerSession->expects($this->once())->method('getCustomer')
            ->willReturn($this->createCustomer(self::SESSION_CUSTOMER_ID));
        $this->paymentTokenManagement->expects($this->once())->method('getListByCustomerId')
            ->with(self::SESSION_CUSTOMER_ID)->willReturn([$card]);
        $this->markActive([$card]);

        $this->assertSame([$card], $this->createService()->getUserCards($customerId));
    }

    public static function sessionFallbackProvider(): array
    {
        return [
            'null id' => [null],
            'zero id' => [0],
            'zero string id' => ['0'],
        ];
    }

    public function testGetUserCardsReturnsEmptyWithoutSessionCustomer(): void
    {
        // PLC-37
        $customerSession = $this->customerSession = $this->createCustomerSessionMock();
        $customerSession->expects($this->once())->method('getCustomer')
            ->willReturn($this->createCustomer(null));
        $this->paymentTokenManagement->expects($this->never())->method('getListByCustomerId');

        $this->assertSame([], $this->createService()->getUserCards());
    }

    public function testGetUserCards(): void
    {
        // PLC-37
        $active = $this->createCard('h1');
        $inactive = $this->createCard('h2');
        $activeToo = $this->createCard('h3');
        $customerSession = $this->customerSession = $this->createCustomerSessionMock();
        $customerSession->expects($this->never())->method('getCustomer');
        $this->paymentTokenManagement->expects($this->once())->method('getListByCustomerId')
            ->with(self::CUSTOMER_ID)->willReturn([$active, $inactive, $activeToo]);
        $this->markActive([$active, $activeToo]);

        $this->assertSame([$active, $activeToo], $this->createService()->getUserCards(self::CUSTOMER_ID));
    }

    private function createCustomerSessionMock(): Session&MockObject
    {
        return $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCustomer'])
            ->getMock();
    }

    private function createCard(string $publicHash): PaymentTokenInterface&Stub
    {
        $card = $this->createStub(PaymentTokenInterface::class);
        $card->method('getPublicHash')->willReturn($publicHash);

        return $card;
    }

    private function createCustomer(?int $id): Customer&Stub
    {
        $customer = $this->createPartialStub(Customer::class, ['getId']);
        $customer->method('getId')->willReturn($id);

        return $customer;
    }

    /**
     * @param PaymentTokenInterface[] $activeCards
     */
    private function markActive(array $activeCards): void
    {
        $this->cardHandler->method('isCardActive')
            ->willReturnCallback(static fn (PaymentTokenInterface $card): bool => in_array($card, $activeCards, true));
    }
}
