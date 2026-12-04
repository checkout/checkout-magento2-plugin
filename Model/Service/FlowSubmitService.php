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
        private readonly FlowGeneralSettings $flowGeneralSettings,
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
     * Submit payment session to Checkout.com with session_data, the amount and the reference
     * (increment id) of the order the shopper just placed.
     *
     * @throws Exception
     */
    public function submit(string $sessionId, string $sessionData, string $clientReference = ''): array
    {
        $order = $this->getOrderToSubmit($clientReference);
        if (!$order || !$order->getEntityId()) {
            throw new Exception(__('Order not found. Please try again.')->render());
        }

        $this->orderGuard->assertSubmittable($order, $sessionId);

        try {
            $storeCode = $this->storeManager->getStore()->getCode();
            $websiteCode = $this->storeManager->getWebsite()->getCode();
        } catch (Exception $exception) {
            $websiteCode = null;
            $storeCode = null;
            $this->logger->error(sprintf('%s: %s', __METHOD__, $exception->getMessage()));
        }

        if (!$this->flowGeneralSettings->useFlow($websiteCode)) {
            throw new Exception(__('Flow is not enabled for this website.')->render());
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

        $request = new PaymentSessionSubmitRequest();
        $request->session_data = $sessionData;
        $request->amount = $amount;
        $request->reference = (string)$order->getIncrementId();
        $request->payment_type = self::PAYMENT_TYPE_REGULAR;

        $client = $api->getCheckoutApi()->getPaymentSessionsClient();

        return $client->submitPaymentSession($sessionId, $request);
    }

    /**
     * Order returned by PlaceFlowOrder (its increment id is the reference sent by the storefront),
     * loaded in the current store. The checkout session's last real order is not reliable: a
     * concurrent request can save an older copy of the session back and lose the update made when
     * the order was placed, leaving it on the shopper's previous order.
     *
     * The reference comes from the client, so FlowSubmitOrderGuard then makes sure the order belongs
     * to this shopper: it must be bound to the submitted Flow session, itself prepared by this
     * checkout session. The last real order is only kept for storefront scripts sending no reference.
     */
    private function getOrderToSubmit(string $clientReference): ?OrderInterface
    {
        if ($clientReference === '') {
            return $this->checkoutSession->getLastRealOrder();
        }

        try {
            $storeId = (int)$this->storeManager->getStore()->getId();
        } catch (Exception $exception) {
            $this->logger->error(sprintf('%s: %s', __METHOD__, $exception->getMessage()));

            return null;
        }

        return $this->orderFactory->create()->loadByIncrementIdAndStoreId($clientReference, $storeId);
    }

    /**
     * Refuse to submit a payment if the order's currency no longer matches the currency the
     * Flow session was created with (e.g. the shopper switched store currency, possibly from
     * another browser tab, between initializing payment and finalizing the order). Checkout.com
     * fixes the currency at session creation and does not accept a currency override on submit,
     * so sending it through would silently charge the wrong currency.
     *
     * @throws Exception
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

        throw new Exception(
            __('The currency has changed since payment was initialized. Please refresh the page and try again.')->render()
        );
    }

    /**
     * Refuse to submit a payment if the order total no longer matches the amount the Flow session
     * was created with (e.g. the basket changed after the session was created and the session was
     * not recreated). The submit amount overrides the session amount at Checkout.com, so sending it
     * through would charge an amount the shopper did not confirm in the payment component.
     *
     * @throws Exception
     */
    private function assertSessionAmountMatches(string $sessionId, int $orderAmount, string $incrementId): void
    {
        if (!$this->amountGuard->hasAmountChanged($sessionId, $orderAmount)) {
            return;
        }

        $this->logger->error(sprintf(
            '%s: amount mismatch for Flow session %s and order %s (session: %d, order: %d, gateway minor units)',
            __METHOD__,
            $sessionId,
            $incrementId,
            (int)$this->amountGuard->getSessionAmount($sessionId),
            $orderAmount
        ));

        throw new Exception(
            __('The order total has changed since payment was initialized. Please refresh the page and try again.')->render()
        );
    }
}
