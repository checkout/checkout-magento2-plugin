<?php

/**
 * Checkout.com
 * Authorized and regulated as an electronic money institution
 * by the UK Financial Conduct Authority (FCA) under number 900816.
 *
 * @category  Magento2
 * @package   Checkout.com
 * @author    Platforms Development Team <platforms@checkout.com>
 * @copyright 2010-present Checkout.com all rights reserved
 * @license   https://opensource.org/licenses/mit-license.html MIT License
 * @link      https://docs.checkout.com/
 */

declare(strict_types=1);

namespace CheckoutCom\Magento2\Model\Service;

use Checkout\Payments\Sessions\PaymentSessionSubmitRequest;
use CheckoutCom\Magento2\Model\Formatter\PriceFormatter;
use CheckoutCom\Magento2\Provider\AccountSettings;
use CheckoutCom\Magento2\Provider\FlowGeneralSettings;
use Exception;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\OrderFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Submits a Flow payment session with reference (order increment id) so Checkout.com receives it.
 */
class FlowSubmitService
{
    private const EURO_CURRENCY_CODE = 'EUR';
    private const PAYMENT_TYPE_REGULAR = 'Regular';

    public function __construct(
        private readonly ApiHandlerService $apiHandler,
        private readonly AccountSettings $accountSettings,
        private readonly CheckoutSession $checkoutSession,
        private readonly CustomerSession $customerSession,
        private readonly FlowGeneralSettings $flowGeneralSettings,
        private readonly FlowPaymentAttemptService $attemptService,
        private readonly FlowSessionAmountGuard $amountGuard,
        private readonly FlowSessionCurrencyGuard $currencyGuard,
        private readonly FlowSubmitOrderGuard $orderGuard,
        private readonly LoggerInterface $logger,
        private readonly OrderFactory $orderFactory,
        private readonly PriceFormatter $priceFormatter,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Submit payment session to Checkout.com with session_data and the reference (increment id)
     * of the order placed for this Flow session. The client-provided reference is never forwarded.
     *
     * @throws LocalizedException
     * @throws Exception
     */
    public function submit(string $sessionId, string $sessionData, string $clientReference = ''): array
    {
        $order = $this->resolveOrder($sessionId, $clientReference);
        if (!$order || !$order->getEntityId()) {
            throw new LocalizedException(__('Order not found. Please try again.'));
        }

        $this->orderGuard->assertSubmittable($order, $sessionId, $clientReference);

        try {
            $storeCode = $this->storeManager->getStore()->getCode();
            $websiteCode = $this->storeManager->getWebsite()->getCode();
        } catch (Exception $exception) {
            $websiteCode = null;
            $storeCode = null;
            $this->logger->error(sprintf('%s: %s', __METHOD__, $exception->getMessage()));
        }

        if (!$this->flowGeneralSettings->useFlow($websiteCode)) {
            throw new LocalizedException(__('Flow is not enabled for this website.'));
        }

        $secretKey = $this->accountSettings->getSecretKey($websiteCode);
        $publicKey = $this->accountSettings->getPublicKey($websiteCode);
        $api = $this->apiHandler->init($storeCode, ScopeInterface::SCOPE_STORE, $secretKey, $publicKey);

        $currency = $order->getOrderCurrencyCode() ?? $order->getBaseCurrencyCode() ?? self::EURO_CURRENCY_CODE;

        $this->assertSessionCurrencyMatches($sessionId, $currency);

        $amount = $this->priceFormatter->getFormattedPrice(
            (float)$order->getGrandTotal(),
            $currency
        );

        $amount = (int)round($amount);

        $this->assertSessionAmountMatches($sessionId, $amount, (string)$order->getIncrementId());

        // Only once every check passed, so a refused submit leaves the checkout session untouched
        if ($this->checkoutSession->getLastRealOrderId() !== (string)$order->getIncrementId()) {
            $this->restoreLastOrderInSession($order);
        }

        $request = new PaymentSessionSubmitRequest();
        $request->session_data = $sessionData;
        $request->amount = $amount;
        $request->reference = (string)$order->getIncrementId();
        $request->payment_type = self::PAYMENT_TYPE_REGULAR;

        $client = $api->getCheckoutApi()->getPaymentSessionsClient();

        return $client->submitPaymentSession($sessionId, $request);
    }

    /**
     * The checkout session's last real order is the expected one. It can still point to the shopper's
     * previous order when the update made at placement was lost (a concurrent request saving an older
     * copy of the session back). The client reference is then used to locate the order placed for
     * this Flow session: it never authorizes it, FlowSubmitOrderGuard and the amount check still
     * require an order awaiting payment, bound to a Flow session prepared by this checkout session,
     * whose total is the session amount.
     */
    private function resolveOrder(string $sessionId, string $clientReference): ?OrderInterface
    {
        $lastOrder = $this->checkoutSession->getLastRealOrder();
        if ($lastOrder->getEntityId() && $this->attemptService->getOrderSessionId($lastOrder) === $sessionId) {
            return $lastOrder;
        }

        if ($clientReference === '') {
            return $lastOrder;
        }

        try {
            $storeId = (int)$this->storeManager->getStore()->getId();
        } catch (Exception $exception) {
            $this->logger->error(sprintf('%s: %s', __METHOD__, $exception->getMessage()));

            return $lastOrder;
        }

        $order = $this->orderFactory->create()->loadByIncrementIdAndStoreId($clientReference, $storeId);
        // Only an order placed for this very Flow session can replace the last real order: guest
        // increment ids are sequential, so being a guest order is not enough to belong to this guest
        if (!$order->getEntityId()
            || $this->attemptService->getOrderSessionId($order) !== $sessionId
            || !$this->belongsToCurrentShopper($order)
        ) {
            $this->logger->error(sprintf(
                '%s: order %s cannot be submitted for Flow session %s by the current shopper',
                __METHOD__,
                $clientReference,
                $sessionId
            ));

            return $lastOrder;
        }

        $this->logger->warning(sprintf(
            '%s: last real order %s is not bound to Flow session %s, using order %s',
            __METHOD__,
            (string)$lastOrder->getIncrementId(),
            $sessionId,
            (string)$order->getIncrementId()
        ));

        return $order;
    }

    /**
     * A logged-in shopper can only submit their own orders, a guest only guest orders.
     */
    private function belongsToCurrentShopper(OrderInterface $order): bool
    {
        if ($this->customerSession->isLoggedIn()) {
            return (int)$order->getCustomerId() === (int)$this->customerSession->getCustomerId();
        }

        return (bool)$order->getCustomerIsGuest();
    }

    /**
     * Point the checkout session back to the order being paid, as OrderHandlerService::afterPlaceOrder()
     * does, so the pages shown after payment use this order rather than the previous one.
     */
    private function restoreLastOrderInSession(OrderInterface $order): void
    {
        $this->checkoutSession->setLastQuoteId($order->getQuoteId())
            ->setLastSuccessQuoteId($order->getQuoteId())
            ->setLastOrderId($order->getEntityId())
            ->setLastRealOrderId($order->getIncrementId())
            ->setLastOrderStatus($order->getStatus());
    }

    /**
     * Refuse to submit a payment if the order's currency no longer matches the currency the
     * Flow session was created with (e.g. the shopper switched store currency, possibly from
     * another browser tab, between initializing payment and finalizing the order). Checkout.com
     * fixes the currency at session creation and does not accept a currency override on submit,
     * so sending it through would silently charge the wrong currency.
     *
     * @throws LocalizedException
     */
    private function assertSessionCurrencyMatches(string $sessionId, string $orderCurrency): void
    {
        if (!$this->currencyGuard->hasCurrencyChanged($sessionId, $orderCurrency)) {
            return;
        }

        $this->logger->error(sprintf(
            '%s: currency mismatch for Flow session %s (session: %s, order: %s)',
            __METHOD__,
            $sessionId,
            $this->currencyGuard->getSessionCurrency($sessionId) ?? 'unknown',
            $orderCurrency
        ));

        throw new LocalizedException(
            __('The currency has changed since payment was initialized. Please refresh the page and try again.')
        );
    }

    /**
     * Refuse to submit a payment if the order total no longer matches the amount the Flow session
     * was created with (e.g. the basket changed after the session was created and the session was
     * not recreated). The submit amount overrides the session amount at Checkout.com, so sending it
     * through would charge an amount the shopper did not confirm in the payment component.
     *
     * @throws LocalizedException
     */
    private function assertSessionAmountMatches(string $sessionId, int $orderAmount, string $incrementId): void
    {
        if (!$this->amountGuard->hasAmountChanged($sessionId, $orderAmount)) {
            return;
        }

        $this->logger->error(sprintf(
            '%s: amount mismatch for Flow session %s and order %s (session: %s, order: %d, gateway minor units)',
            __METHOD__,
            $sessionId,
            $incrementId,
            $this->amountGuard->getSessionAmount($sessionId) ?? 'unknown',
            $orderAmount
        ));

        throw new LocalizedException(
            __('The order total has changed since payment was initialized. Please refresh the page and try again.')
        );
    }
}
