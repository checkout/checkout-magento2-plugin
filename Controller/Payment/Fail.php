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

namespace CheckoutCom\Magento2\Controller\Payment;

use Checkout\CheckoutApi;
use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Helper\Logger;
use CheckoutCom\Magento2\Helper\Utilities;
use CheckoutCom\Magento2\Model\Service\ApiFailureUrlToken;
use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use CheckoutCom\Magento2\Model\Service\CallbackUrlValidator;
use CheckoutCom\Magento2\Model\Service\OrderHandlerService;
use CheckoutCom\Magento2\Model\Service\OrderStatusHandlerService;
use CheckoutCom\Magento2\Model\Service\PaymentErrorHandlerService;
use CheckoutCom\Magento2\Model\Service\TransactionHandlerService;
use Exception;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Class Fail
 */
class Fail extends Action
{
    /**
     * Payment statuses for which the order can be cancelled, any other one is left to the webhooks
     */
    private const FAILED_PAYMENT_STATUSES = ['Declined', 'Canceled', 'Expired'];

    /**
     * Payment statuses for which the order is left untouched and the shopper told the payment went through
     */
    private const SUCCESSFUL_PAYMENT_STATUSES = ['Authorized', 'Captured', 'Partially Captured', 'Paid'];

    /**
     * Payment statuses Checkout.com can still turn into a successful payment: the order and the cart are left untouched
     */
    private const PENDING_PAYMENT_STATUSES = ['Pending', 'Retry Scheduled'];

    /**
     * Order states of an order still waiting for its payment, the only ones a failed payment can cancel or delete
     */
    private const AWAITING_PAYMENT_ORDER_STATES = [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT];

    private TransactionHandlerService $transactionHandler;
    private StoreManagerInterface $storeManager;
    private ApiHandlerService $apiHandler;
    private OrderHandlerService $orderHandler;
    private OrderStatusHandlerService $orderStatusHandler;
    private Logger $logger;
    private PaymentErrorHandlerService $paymentErrorHandlerService;
    private Config $config;
    private Session $session;
    private Utilities $utilities;
    private CallbackUrlValidator $callbackUrlValidator;
    private ApiFailureUrlToken $apiFailureUrlToken;

    public function __construct(
        Context $context,
        ManagerInterface $messageManager,
        TransactionHandlerService $transactionHandler,
        StoreManagerInterface $storeManager,
        ApiHandlerService $apiHandler,
        OrderHandlerService $orderHandler,
        OrderStatusHandlerService $orderStatusHandler,
        Logger $logger,
        PaymentErrorHandlerService $paymentErrorHandlerService,
        Config $config,
        Session $session,
        Utilities $utilities,
        CallbackUrlValidator $callbackUrlValidator,
        ApiFailureUrlToken $apiFailureUrlToken
    ) {
        parent::__construct($context);

        $this->messageManager = $messageManager;
        $this->storeManager = $storeManager;
        $this->apiHandler = $apiHandler;
        $this->orderHandler = $orderHandler;
        $this->orderStatusHandler = $orderStatusHandler;
        $this->logger = $logger;
        $this->paymentErrorHandlerService = $paymentErrorHandlerService;
        $this->config = $config;
        $this->session = $session;
        $this->transactionHandler = $transactionHandler;
        $this->utilities = $utilities;
        $this->callbackUrlValidator = $callbackUrlValidator;
        $this->apiFailureUrlToken = $apiFailureUrlToken;
    }

    /**
     * Handles the controller method
     *
     * @return ResponseInterface
     */
    public function execute(): ResponseInterface
    {
        try {
            // Get the session id
            $sessionId = $this->getRequest()->getParam('cko-session-id', null);
            if ($sessionId) {
                // Get the store code
                $storeCode = $this->storeManager->getStore()->getCode();

                // Initialize the API handler
                $api = $this->apiHandler->init($storeCode, ScopeInterface::SCOPE_STORE);

                // Get the payment details
                $response = $api->getPaymentDetails($sessionId);

                // Logging
                $this->logger->display($response);

                // Don't restore quote if saved card request
                if ($response['amount'] !== 0 && $response['amount'] !== 100) {
                    // Find the order from increment id
                    $order = $this->orderHandler->getOrder([
                        'increment_id' => $response['reference'],
                    ]);

                    // This URL can be called by anyone with any payment id: only handle a failed payment that is
                    // the one stored on the order, when the caller owns the order and the order still waits for its
                    // payment. The owner is the current checkout session or, for orders placed through the API which
                    // have no checkout session, the browser redirected by Checkout.com to the failure URL signed for
                    // the order.
                    $paymentId = is_string($response['id'] ?? null) ? $response['id'] : '';
                    // An unknown reference gives an empty order without payment
                    $orderPaymentId = $order->getPayment()
                        ? (string)($this->utilities->getPaymentData($order)['id'] ?? '')
                        : '';
                    $lastOrderId = (string)$this->session->getLastRealOrderId();
                    $paymentStatus = is_string($response['status'] ?? null) ? $response['status'] : '';
                    $failureUrl = is_string($response['metadata']['failureUrl'] ?? null)
                        ? $response['metadata']['failureUrl']
                        : '';
                    $isOrderPayment = $paymentId !== '' && $paymentId === $orderPaymentId;
                    $isSessionOrder = $lastOrderId !== '' && $order->getIncrementId() === $lastOrderId;
                    $orderToken = $this->getRequest()->getParam(ApiFailureUrlToken::PARAM, '');
                    $isOrderOwner = $isSessionOrder || $this->apiFailureUrlToken->isValid(
                        (string)$order->getIncrementId(),
                        is_string($orderToken) ? $orderToken : ''
                    );
                    // A late failure must not cancel or delete an order paid or invoiced in the meantime
                    $isAwaitingPayment = $order instanceof Order
                        && in_array($order->getState(), self::AWAITING_PAYMENT_ORDER_STATES, true)
                        && !$order->hasInvoices();
                    if (!$isOrderPayment
                        || !$isOrderOwner
                        || !$isAwaitingPayment
                        || !in_array($paymentStatus, self::FAILED_PAYMENT_STATUSES, true)
                    ) {
                        $this->logger->write(
                            sprintf(
                                'Failed payment %s ignored for order %s (state "%s"): not the payment of the order, '
                                . 'order not owned by the caller (checkout session or signed failure URL), order not '
                                . 'waiting for its payment or payment status "%s" is not a failure',
                                $paymentId,
                                (string)$order->getIncrementId(),
                                (string)$order->getState(),
                                $paymentStatus
                            )
                        );

                        // The URL can be replayed after a successful payment (open tab, history): tell the
                        // shopper the payment went through. A pending payment may still succeed: tell the
                        // shopper to wait instead of showing an error on an empty cart
                        if ($isOrderPayment && in_array($paymentStatus, self::SUCCESSFUL_PAYMENT_STATUSES, true)) {
                            $this->messageManager->addNoticeMessage(
                                __('The payment of order %1 has already been accepted.', $order->getIncrementId())
                            );
                        } elseif ($isOrderPayment && in_array($paymentStatus, self::PENDING_PAYMENT_STATUSES, true)) {
                            $this->messageManager->addNoticeMessage(
                                __(
                                    'The payment for order %1 is still pending. Please wait a few minutes before placing a new order.',
                                    $order->getIncrementId()
                                )
                            );
                        } else {
                            $this->messageManager->addErrorMessage(__('The transaction could not be processed.'));
                        }

                        if ($isOrderPayment && $failureUrl !== '') {
                            return $this->_redirect($failureUrl);
                        }

                        return $this->_redirect('checkout/cart', ['_secure' => true]);
                    }

                    $storeCode = $this->storeManager->getStore()->getCode();
                    $action = $this->config->getValue('order_action_failed_payment', null, $storeCode);
                    $status = $action === 'cancel' ? 'canceled' : 'false';

                    // Log the payment error
                    $this->paymentErrorHandlerService->logPaymentError(
                        $response,
                        $order,
                        $status
                    );

                    // Restore the quote
                    $this->session->restoreQuote();

                    // Handle the failed order
                    $this->orderStatusHandler->handleFailedPayment($order);

                    //Delete order if payment first
                    $this->orderHandler->deleteOrder($order);

                    $errorMessage = null;
                    if (isset($response['actions'][0]['response_code'])) {
                        $errorMessage = $this->paymentErrorHandlerService->getErrorMessage(
                            $response['actions'][0]['response_code']
                        );
                    }

                    if ($response['source']['type'] === 'knet') {
                        $amount = $this->transactionHandler->amountFromGateway(
                            $response['amount'] ?? null,
                            $order
                        );

                        // Display error message
                        $this->messageManager->addErrorMessage(
                            __('The transaction could not be processed.')
                        );
                    } else {
                        $this->messageManager->addErrorMessage(
                            $errorMessage ? $errorMessage->getText() : __('The transaction could not be processed.')
                        );
                    }

                    // Return to the cart
                    if ($this->callbackUrlValidator->isAllowed($response['metadata']['failureUrl'] ?? null)) {
                        return $this->_redirect($response['metadata']['failureUrl']);
                    }

                    return $this->_redirect('checkout/cart', ['_secure' => true]);
                }

                $this->messageManager->addErrorMessage(
                    __('The card could not be saved.')
                );

                // Return to the saved card page
                return $this->_redirect('vault/cards/listaction', ['_secure' => true]);
            }
        } catch (Exception $e) {
            // Restore the quote
            $this->session->restoreQuote();

            $this->messageManager->addErrorMessage(
                __('The transaction could not be processed.')
            );

            return $this->_redirect('checkout/cart', ['_secure' => true]);
        }

        return $this->_redirect('checkout/cart', ['_secure' => true]);
    }
}
