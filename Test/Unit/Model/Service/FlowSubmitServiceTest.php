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

use CheckoutCom\Magento2\Model\Formatter\PriceFormatter;
use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use CheckoutCom\Magento2\Model\Service\FlowPaymentAttemptService;
use CheckoutCom\Magento2\Model\Service\FlowSessionAmountGuard;
use CheckoutCom\Magento2\Model\Service\FlowSessionCurrencyGuard;
use CheckoutCom\Magento2\Model\Service\FlowSubmitOrderGuard;
use CheckoutCom\Magento2\Model\Service\FlowSubmitService;
use CheckoutCom\Magento2\Provider\AccountSettings;
use CheckoutCom\Magento2\Provider\FlowGeneralSettings;
use CheckoutCom\Magento2\Test\Unit\Support\PartialStubTrait;
use Exception;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(FlowSubmitService::class)]
class FlowSubmitServiceTest extends TestCase
{
    use PartialStubTrait;

    private const SESSION_ID = 'ps_submitted';
    private const STORE_ID = 3;
    private const GATEWAY_REACHED = 'gateway reached';
    private const ORDER_RESOLVED = 'order resolved';

    private ?Order $guardedOrder = null;

    /**
     * Calls made on the checkout session magic setters, in order, as [method, argument]
     *
     * @var array<int, array{0: string, 1: mixed}>
     */
    private array $sessionWrites = [];

    public function testSubmitsLastRealOrderBoundToTheFlowSession(): void
    {
        $lastOrder = $this->createOrder('000000010', self::SESSION_ID);
        $orderFactory = $this->createMock(OrderFactory::class);
        $orderFactory->expects($this->never())->method('create');

        $this->submitUntilOrderGuard($this->createService($lastOrder, $orderFactory), '000000099');

        $this->assertSame($lastOrder, $this->guardedOrder);
    }

    public function testKeepsLastRealOrderWithoutClientReference(): void
    {
        $lastOrder = $this->createOrder('000000010', 'ps_previous');
        $orderFactory = $this->createMock(OrderFactory::class);
        $orderFactory->expects($this->never())->method('create');

        $this->submitUntilOrderGuard($this->createService($lastOrder, $orderFactory), '');

        $this->assertSame($lastOrder, $this->guardedOrder);
    }

    public function testLocatesGuestOrderByReferenceWhenLastRealOrderIsStale(): void
    {
        $lastOrder = $this->createOrder('000000010', 'ps_previous');
        $order = $this->createOrder('000000011', self::SESSION_ID);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $logger->expects($this->once())->method('warning');

        $this->submitUntilOrderGuard(
            $this->createService($lastOrder, $this->createOrderFactory($order, '000000011'), logger: $logger),
            '000000011'
        );

        $this->assertSame($order, $this->guardedOrder);
    }

    public function testLocatesOrderOfTheLoggedInCustomerByReference(): void
    {
        $lastOrder = $this->createOrder('000000010', 'ps_previous', customerId: 42);
        $order = $this->createOrder('000000011', self::SESSION_ID, customerId: 42);

        $this->submitUntilOrderGuard(
            $this->createService(
                $lastOrder,
                $this->createOrderFactory($order, '000000011'),
                $this->createCustomerSession(42)
            ),
            '000000011'
        );

        $this->assertSame($order, $this->guardedOrder);
    }

    #[DataProvider('refusedReferenceProvider')]
    public function testKeepsLastRealOrderWhenReferencedOrderCannotBeSubmitted(
        bool $orderExists,
        ?string $orderSessionId,
        ?int $orderCustomerId,
        ?int $loggedInCustomerId
    ): void {
        $lastOrder = $this->createOrder('000000010', 'ps_previous');
        $order = $this->createOrder('000000011', $orderSessionId, $orderCustomerId, $orderExists);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $logger->expects($this->never())->method('warning');

        $this->submitUntilOrderGuard(
            $this->createService(
                $lastOrder,
                $this->createOrderFactory($order, '000000011'),
                $this->createCustomerSession($loggedInCustomerId),
                $logger
            ),
            '000000011'
        );

        $this->assertSame($lastOrder, $this->guardedOrder);
    }

    public static function refusedReferenceProvider(): array
    {
        return [
            'unknown increment id' => [false, self::SESSION_ID, null, null],
            'order bound to another Flow session' => [true, 'ps_other', null, null],
            'order without Flow session' => [true, null, null, null],
            'customer order for a guest' => [true, self::SESSION_ID, 42, null],
            'guest order for a logged-in customer' => [true, self::SESSION_ID, null, 42],
            'order of another customer' => [true, self::SESSION_ID, 7, 42],
        ];
    }

    public function testPointsCheckoutSessionToTheLocatedOrderOnceEveryCheckPassed(): void
    {
        $lastOrder = $this->createOrder('000000010', 'ps_previous');
        $order = $this->createOrder('000000011', self::SESSION_ID);
        $service = $this->createService(
            $lastOrder,
            $this->createOrderFactory($order, '000000011'),
            orderGuard: $this->createStub(FlowSubmitOrderGuard::class),
            lastRealOrderId: '000000010'
        );

        $this->submitUntilGateway($service, '000000011');

        $this->assertSame(
            [
                ['setLastQuoteId', 511],
                ['setLastSuccessQuoteId', 511],
                ['setLastOrderId', 11],
                ['setLastRealOrderId', '000000011'],
                ['setLastOrderStatus', Order::STATE_PENDING_PAYMENT],
            ],
            $this->sessionWrites
        );
    }

    public function testDoesNotRewriteCheckoutSessionWhenItAlreadyPointsToTheOrder(): void
    {
        $lastOrder = $this->createOrder('000000010', self::SESSION_ID);
        $service = $this->createService(
            $lastOrder,
            $this->createStub(OrderFactory::class),
            orderGuard: $this->createStub(FlowSubmitOrderGuard::class),
            lastRealOrderId: '000000010'
        );

        $this->submitUntilGateway($service, '');

        $this->assertSame([], $this->sessionWrites);
    }

    public function testLeavesCheckoutSessionUntouchedWhenTheAmountCheckFails(): void
    {
        $lastOrder = $this->createOrder('000000010', 'ps_previous');
        $order = $this->createOrder('000000011', self::SESSION_ID);
        $service = $this->createService(
            $lastOrder,
            $this->createOrderFactory($order, '000000011'),
            orderGuard: $this->createStub(FlowSubmitOrderGuard::class),
            lastRealOrderId: '000000010',
            amountChanged: true
        );

        try {
            $service->submit(self::SESSION_ID, 'session_data', '000000011');
            $this->fail('The submit should be refused');
        } catch (Exception $exception) {
            $this->assertStringContainsString('The order total has changed', $exception->getMessage());
        }

        $this->assertSame([], $this->sessionWrites);
    }

    private function submitUntilOrderGuard(FlowSubmitService $service, string $clientReference): void
    {
        try {
            $service->submit(self::SESSION_ID, 'session_data', $clientReference);
            $this->fail('The order guard should have been reached');
        } catch (RuntimeException $exception) {
            $this->assertSame(self::ORDER_RESOLVED, $exception->getMessage());
        }
    }

    private function submitUntilGateway(FlowSubmitService $service, string $clientReference): void
    {
        try {
            $service->submit(self::SESSION_ID, 'session_data', $clientReference);
            $this->fail('The gateway should have been reached');
        } catch (RuntimeException $exception) {
            $this->assertSame(self::GATEWAY_REACHED, $exception->getMessage());
        }
    }

    /**
     * Without an order guard given, the guard records the order it receives and stops the submit,
     * so the tests on order resolution never reach the currency, amount and gateway steps.
     */
    private function createService(
        Order $lastOrder,
        OrderFactory $orderFactory,
        ?CustomerSession $customerSession = null,
        ?LoggerInterface $logger = null,
        ?FlowSubmitOrderGuard $orderGuard = null,
        ?string $lastRealOrderId = null,
        bool $amountChanged = false
    ): FlowSubmitService {
        if ($orderGuard === null) {
            $orderGuard = $this->createStub(FlowSubmitOrderGuard::class);
            $orderGuard->method('assertSubmittable')->willReturnCallback(
                function (Order $order): void {
                    $this->guardedOrder = $order;

                    throw new RuntimeException(self::ORDER_RESOLVED);
                }
            );
        }

        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(self::STORE_ID);
        $store->method('getCode')->willReturn('default');
        $website = $this->createStub(WebsiteInterface::class);
        $website->method('getCode')->willReturn('base');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $storeManager->method('getWebsite')->willReturn($website);

        $flowGeneralSettings = $this->createStub(FlowGeneralSettings::class);
        $flowGeneralSettings->method('useFlow')->willReturn(true);

        $apiHandler = $this->createStub(ApiHandlerService::class);
        $apiHandler->method('init')->willReturnSelf();
        $apiHandler->method('getCheckoutApi')->willThrowException(new RuntimeException(self::GATEWAY_REACHED));

        $currencyGuard = $this->createStub(FlowSessionCurrencyGuard::class);
        $currencyGuard->method('hasCurrencyChanged')->willReturn(false);
        $amountGuard = $this->createStub(FlowSessionAmountGuard::class);
        $amountGuard->method('hasAmountChanged')->willReturn($amountChanged);
        $priceFormatter = $this->createStub(PriceFormatter::class);
        $priceFormatter->method('getFormattedPrice')->willReturn(1999.0);

        return new FlowSubmitService(
            $apiHandler,
            $this->createStub(AccountSettings::class),
            $this->createCheckoutSession($lastOrder, $lastRealOrderId),
            $customerSession ?? $this->createCustomerSession(null),
            $flowGeneralSettings,
            new FlowPaymentAttemptService(),
            $amountGuard,
            $currencyGuard,
            $orderGuard,
            $logger ?? $this->createStub(LoggerInterface::class),
            $orderFactory,
            $priceFormatter,
            $storeManager
        );
    }

    private function createCheckoutSession(Order $lastOrder, ?string $lastRealOrderId): CheckoutSession
    {
        $session = $this->createPartialStub(CheckoutSession::class, ['__call', 'getLastRealOrder']);
        $session->method('getLastRealOrder')->willReturn($lastOrder);
        $session->method('__call')->willReturnCallback(
            function (string $method, array $arguments) use ($session, $lastRealOrderId) {
                if ($method === 'getLastRealOrderId') {
                    return $lastRealOrderId;
                }

                $this->sessionWrites[] = [$method, $arguments[0] ?? null];

                return $session;
            }
        );

        return $session;
    }

    private function createCustomerSession(?int $customerId): CustomerSession
    {
        $customerSession = $this->createStub(CustomerSession::class);
        $customerSession->method('isLoggedIn')->willReturn($customerId !== null);
        $customerSession->method('getCustomerId')->willReturn($customerId);

        return $customerSession;
    }

    private function createOrderFactory(Order $order, string $expectedIncrementId): OrderFactory
    {
        $order->method('loadByIncrementIdAndStoreId')->willReturnCallback(
            function (string $incrementId, int $storeId) use ($order, $expectedIncrementId): Order {
                $this->assertSame($expectedIncrementId, $incrementId);
                $this->assertSame(self::STORE_ID, $storeId);

                return $order;
            }
        );
        $orderFactory = $this->createStub(OrderFactory::class);
        $orderFactory->method('create')->willReturn($order);

        return $orderFactory;
    }

    /**
     * A pending payment order, whose entity id is its increment id and whose quote id is 500 more,
     * placed for the given Flow session. Without a customer id, it is a guest order. An order that
     * does not exist has no entity id, as Order::loadByIncrementIdAndStoreId() returns it.
     */
    private function createOrder(
        string $incrementId,
        ?string $flowSessionId,
        ?int $customerId = null,
        bool $exists = true
    ): Order {
        $entityId = (int)$incrementId;
        $payment = $this->createStub(OrderPaymentInterface::class);
        $payment->method('getAdditionalInformation')->willReturnMap([
            [FlowPaymentAttemptService::SESSION_ID_KEY, $flowSessionId],
        ]);

        $order = $this->createStub(Order::class);
        $order->method('getEntityId')->willReturn($exists ? $entityId : null);
        $order->method('getIncrementId')->willReturn($incrementId);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getCustomerId')->willReturn($customerId);
        $order->method('getCustomerIsGuest')->willReturn($customerId === null ? 1 : 0);
        $order->method('getQuoteId')->willReturn(500 + $entityId);
        $order->method('getStatus')->willReturn(Order::STATE_PENDING_PAYMENT);
        $order->method('getOrderCurrencyCode')->willReturn('EUR');
        $order->method('getGrandTotal')->willReturn(19.99);

        return $order;
    }
}
