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

namespace CheckoutCom\Magento2\Controller\Webhook;

use CheckoutCom\Magento2\Api\WebhookInterface;
use CheckoutCom\Magento2\Exception\WebhookEventAlreadyExistsException;
use CheckoutCom\Magento2\Exception\WebhookPaymentMismatchException;
use CheckoutCom\Magento2\Exception\WebhookStatusMismatchException;
use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Helper\Logger;
use CheckoutCom\Magento2\Helper\Utilities;
use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use CheckoutCom\Magento2\Model\Service\FlowPaymentAttemptService;
use CheckoutCom\Magento2\Model\Service\OrderHandlerService;
use CheckoutCom\Magento2\Model\Service\PaymentErrorHandlerService;
use CheckoutCom\Magento2\Model\Service\ShopperHandlerService;
use CheckoutCom\Magento2\Model\Service\VaultHandlerService;
use CheckoutCom\Magento2\Model\Service\WebhookHandlerService;
use CheckoutCom\Magento2\Model\Service\WebhookMismatchHandlerService;
use CheckoutCom\Magento2\Model\Service\WebhookPaymentVerifier;
use CheckoutCom\Magento2\Provider\FlowGeneralSettings;
use Exception;
use InvalidArgumentException;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\Framework\Webapi\Exception as WebException;
use Magento\Framework\Webapi\Response;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Callback extends Action implements CsrfAwareActionInterface
{
    private StoreManagerInterface $storeManager;
    private ScopeConfigInterface $scopeConfig;
    private ApiHandlerService $apiHandler;
    private OrderHandlerService $orderHandler;
    private ShopperHandlerService $shopperHandler;
    private WebhookHandlerService $webhookHandler;
    private VaultHandlerService $vaultHandler;
    private PaymentErrorHandlerService $paymentErrorHandler;
    private Config $config;
    private OrderRepositoryInterface $orderRepository;
    private Logger $logger;
    private Utilities $utilities;
    private JsonSerializer $json;
    private FlowPaymentAttemptService $paymentAttemptService;
    private WebhookPaymentVerifier $paymentVerifier;
    private WebhookMismatchHandlerService $mismatchHandler;

    public function __construct(
        Context $context,
        StoreManagerInterface $storeManager,
        ScopeConfigInterface $scopeConfig,
        ApiHandlerService $apiHandler,
        OrderHandlerService $orderHandler,
        ShopperHandlerService $shopperHandler,
        WebhookHandlerService $webhookHandler,
        VaultHandlerService $vaultHandler,
        PaymentErrorHandlerService $paymentErrorHandler,
        Config $config,
        OrderRepositoryInterface $orderRepository,
        Logger $logger,
        Utilities $utilities,
        JsonSerializer $json,
        FlowPaymentAttemptService $paymentAttemptService,
        WebhookPaymentVerifier $paymentVerifier,
        WebhookMismatchHandlerService $mismatchHandler
    ) {
        parent::__construct($context);

        $this->storeManager = $storeManager;
        $this->scopeConfig = $scopeConfig;
        $this->apiHandler = $apiHandler;
        $this->orderHandler = $orderHandler;
        $this->shopperHandler = $shopperHandler;
        $this->webhookHandler = $webhookHandler;
        $this->vaultHandler = $vaultHandler;
        $this->paymentErrorHandler = $paymentErrorHandler;
        $this->config = $config;
        $this->orderRepository = $orderRepository;
        $this->logger = $logger;
        $this->utilities = $utilities;
        $this->json = $json;
        $this->paymentAttemptService = $paymentAttemptService;
        $this->paymentVerifier = $paymentVerifier;
        $this->mismatchHandler = $mismatchHandler;
    }

    /**
     * Handles the controller method
     *
     * @return ResponseInterface|Json|ResultInterface|void
     */
    public function execute()
    {
        // Prepare the response handler
        $resultFactory = $this->resultFactory->create(ResultFactory::TYPE_JSON);

        try {
            // Set the payload data
            $payload = $this->getPayload();

            // The verified payment figures are set by this controller only, never by the webhook sender
            unset($payload['cko_verified_payment']);

            // Process the request
            if ($this->config->isValidAuth('psk')) {
                // Filter out verification requests
                if (isset($payload['type']) && $payload['type'] !== "card_verified") {
                    // Ignore unsupported webhooks
                    if (!in_array($payload['type'], WebhookInterface::SUPPORTED_EVENTS, true)) {
                        $this->logger->additional(
                            sprintf('Webhook %s ignored: unsupported event type', $payload['type']),
                            'webhook'
                        );

                        // Set a valid response to avoid gateway retry mechanism
                        $resultFactory->setHttpResponseCode(Response::HTTP_OK);

                        return $resultFactory->setData([
                            'result' => __('Webhook ignored, the event type is not supported.'),
                        ]);
                    }

                    // Process authentication webhooks as the payment webhook they relate to
                    if (isset(WebhookInterface::AUTHENTICATION_EVENTS[$payload['type']])) {
                        // Ignore authentication webhooks not linked to a payment, no order can match them
                        if (!isset($payload['data']['payment_id'])) {
                            $this->logger->additional(
                                sprintf(
                                    'Webhook %s ignored: session %s is not linked to a payment',
                                    $payload['type'],
                                    $payload['data']['session_id'] ?? ''
                                ),
                                'webhook'
                            );

                            // Set a valid response to avoid gateway retry mechanism
                            $resultFactory->setHttpResponseCode(Response::HTTP_OK);

                            return $resultFactory->setData([
                                'result' => __('Webhook ignored, the authentication is not linked to a payment.'),
                            ]);
                        }

                        $payload['data']['id'] = $payload['data']['payment_id'];
                        $payload['data']['action_id'] = $payload['type'];
                        $payload['type'] = WebhookInterface::AUTHENTICATION_EVENTS[$payload['type']];
                    }

                    // Process the request
                    if (isset($payload['data']['id'])) {
                        // Get the store code
                        $storeCode = $this->storeManager->getStore()->getCode();
                        $metadata = $payload['data']['metadata'] ?? [];
                        $quoteData = $metadata['quoteData'] ?? $metadata['quote_data'] ?? null;
                        $quoteData = is_string($quoteData) ? $this->unserializeQuoteData($quoteData) : null;
                        if (isset($quoteData['store_id'])
                            && (is_int($quoteData['store_id']) || is_string($quoteData['store_id']))
                        ) {
                            $storeCode = $quoteData['store_id'];
                        }

                        // Initialize the API handler
                        $api = $this->apiHandler->init($storeCode, ScopeInterface::SCOPE_STORE);

                        // Get the payment details
                        $response = $api->getPaymentDetails($payload['data']['id']);

                        if (isset($response['reference'])) {
                            // Find the order from increment id
                            $order = $this->orderHandler->getOrder([
                                'increment_id' => $response['reference'],
                            ]);

                            // Ignore events of another payment attempt sharing the same reference
                            if ($this->orderHandler->isOrder($order)
                                && $this->isFromAnotherAttempt($order, $response, $payload)
                            ) {
                                $this->logger->additional(
                                    sprintf(
                                        'Webhook %s ignored: payment %s belongs to another attempt than order %s',
                                        $payload['type'],
                                        $payload['data']['id'],
                                        $response['reference']
                                    ),
                                    'webhook'
                                );

                                // Set a valid response to avoid gateway retry mechanism
                                $resultFactory->setHttpResponseCode(Response::HTTP_OK);

                                return $resultFactory->setData([
                                    'result' => __('Webhook ignored, the payment belongs to another attempt.'),
                                ]);
                            }

                            // Process the order
                            if ($this->orderHandler->isOrder($order)) {
                                if ($api->isValidResponse($response)) {
                                    // Check the webhook against the API payment before any order change
                                    try {
                                        $verifiedPayment = $this->paymentVerifier->verify(
                                            $payload['type'],
                                            $response,
                                            $order
                                        );
                                    } catch (WebhookPaymentMismatchException $exception) {
                                        // The payment is not the one of the order: flag it, never process it
                                        $this->mismatchHandler->flagOrder($order, $exception->getMessage());

                                        // Set a valid response to avoid gateway retry mechanism
                                        $resultFactory->setHttpResponseCode(Response::HTTP_OK);

                                        return $resultFactory->setData([
                                            'result' => __('Webhook ignored, the payment does not match the order.'),
                                        ]);
                                    } catch (WebhookStatusMismatchException $exception) {
                                        $this->logger->critical($exception->getMessage());

                                        // Let the gateway retry, the API payment state may not be up to date yet
                                        $resultFactory->setHttpResponseCode(WebException::HTTP_BAD_REQUEST);

                                        return $resultFactory->setData([
                                            'error_message' => __('The webhook contradicts the payment status.'),
                                        ]);
                                    }

                                    if ($verifiedPayment !== []) {
                                        $payload['cko_verified_payment'] = $verifiedPayment;
                                    }

                                    // Get Source and set it to the order
                                    $order->getPayment()
                                        ->getMethodInstance()
                                        ->getInfoInstance()
                                        ->setAdditionalInformation(
                                            'cko_payment_information',
                                            array_intersect_key($response, array_flip(['source'])),
                                        );

                                    // Get 3ds information and set it to the order
                                    $order->getPayment()
                                        ->getMethodInstance()
                                        ->getInfoInstance()
                                        ->setAdditionalInformation(
                                            'cko_threeDs',
                                            array_intersect_key($response, array_flip(['threeDs'])),
                                        );

                                    $existingTransactionInfo = $this->utilities->getPaymentData($order);
                                    if (!isset($existingTransactionInfo['id'])) {
                                        if (!isset($response['id'])) {
                                            $this->logger->additional(
                                                sprintf(
                                                    'Transaction id is empty. Order %s, Payment %s', 
                                                    $response['reference'],
                                                    $payload['data']['id']
                                                ),
                                                'webhook'
                                            );
                                        } else {
                                            $this->utilities->setPaymentData($order, $response);
                                        }
                                    }

                                    // Save the order
                                    $this->orderRepository->save($order);

                                    // Handle the save card request
                                    if ($this->cardNeedsSaving($payload,$order)) {
                                        try {
                                            $this->saveCard($response, $payload);
                                        } catch (Exception $exception) {
                                            // A card saving failure must not block the order authorization
                                            $this->logger->error(
                                                sprintf(
                                                    'Unable to save the card. Order %s, Payment %s: %s',
                                                    $order->getIncrementId(),
                                                    $payload['data']['id'] ?? '',
                                                    $exception->getMessage()
                                                )
                                            );
                                        }
                                    }

                                    // Clean the webhooks table
                                    $clean = $this->scopeConfig->getValue(
                                        'settings/checkoutcom_configuration/webhooks_table_clean',
                                        ScopeInterface::SCOPE_WEBSITE
                                    );

                                    $cleanOn = $this->scopeConfig->getValue(
                                        'settings/checkoutcom_configuration/webhooks_clean_on',
                                        ScopeInterface::SCOPE_WEBSITE
                                    );

                                    // Save the webhook
                                    $this->webhookHandler->processSingleWebhook(
                                        $order,
                                        $payload
                                    );

                                    if ($clean && $cleanOn === 'webhook') {
                                        $this->webhookHandler->clean(true);
                                    }
                                } else {
                                    // Log the payment error
                                    $this->paymentErrorHandler->logError(
                                        $payload,
                                        $order
                                    );
                                }
                                // Set a valid response
                                $resultFactory->setHttpResponseCode(Response::HTTP_OK);

                                // Return the 200 success response
                                return $resultFactory->setData([
                                    'result' => __('Webhook and order successfully processed.'),
                                ]);
                            } elseif ($this->isOrderDeletedByFailedPayment($payload)) {
                                $this->logger->additional(
                                    sprintf(
                                        'Webhook %s ignored: order %s already deleted after a failed payment',
                                        $payload['type'],
                                        $response['reference']
                                    ),
                                    'webhook'
                                );

                                // Set a valid response to avoid gateway retry mechanism
                                $resultFactory->setHttpResponseCode(Response::HTTP_OK);

                                return $resultFactory->setData([
                                    'result' => __('Webhook ignored, the order was deleted after a failed payment.'),
                                ]);
                            } else {
                                $resultFactory->setHttpResponseCode(WebException::HTTP_INTERNAL_ERROR);

                                return $resultFactory->setData([
                                    'error_message' => __(
                                        'The order creation failed. Please check the error logs.'
                                    ),
                                ]);
                            }
                        } else {
                            $resultFactory->setHttpResponseCode(WebException::HTTP_BAD_REQUEST);

                            return $resultFactory->setData(['error_message' => __('The webhook response is invalid.')]);
                        }
                    } else {
                        $resultFactory->setHttpResponseCode(WebException::HTTP_BAD_REQUEST);

                        return $resultFactory->setData(
                            ['error_message' => __('The webhook payment response is invalid.')]
                        );
                    }
                }
            } else {
                $resultFactory->setHttpResponseCode(WebException::HTTP_UNAUTHORIZED);

                return $resultFactory->setData([
                    'error_message' => __('Unauthorized request. No matching private shared key.'),
                ]);
            }
        } catch (WebhookEventAlreadyExistsException $e) {
            // Set a valid response to avoid gateway retry mechanism
            $resultFactory->setHttpResponseCode(Response::HTTP_OK);

            // Return the 200 success response
            return $resultFactory->setData([
                'result' => __('Webhook was already processed.'),
            ]);
        } catch (Exception $e) {
            // Throw 400 error for gateway retry mechanism
            $resultFactory->setHttpResponseCode(WebException::HTTP_BAD_REQUEST);
            $this->logger->write($e->getMessage());

            return $resultFactory->setData([
                'error_message' => __(
                    'There was an error processing the webhook. Please check the error logs.'
                ),
            ]);
        }
    }

    /**
     * Get the request payload
     *
     * @return mixed
     */
    public function getPayload()
    {
        $this->logger->additional($this->getRequest()->getContent(), 'webhook');

        return $this->json->unserialize($this->getRequest()->getContent());
    }

    /**
     * Decode the quote data stored in the payment metadata
     *
     * @param string $quoteData
     *
     * @return mixed
     */
    private function unserializeQuoteData(string $quoteData)
    {
        try {
            return $this->json->unserialize($quoteData);
        } catch (InvalidArgumentException $exception) {
            return null;
        }
    }

    /**
     * Check if the webhook payment belongs to another Flow attempt than the order
     *
     * @param OrderInterface $order
     * @param array $response
     * @param array $payload
     *
     * @return bool
     */
    protected function isFromAnotherAttempt(OrderInterface $order, array $response, array $payload): bool
    {
        $payment = isset($response['metadata']) ? $response : ($payload['data'] ?? []);

        return $this->paymentAttemptService->isFromAnotherAttempt($order, $payment);
    }

    /**
     * Check if a missing order is expected because a previous failed payment webhook deleted it
     *
     * @param array $payload
     *
     * @return bool
     */
    protected function isOrderDeletedByFailedPayment(array $payload): bool
    {
        return in_array($payload['type'], WebhookInterface::FAILED_PAYMENT_EVENTS, true)
            && $this->config->getValue('order_action_failed_payment') === 'delete';
    }

    /**
     * Check if the card needs saving
     *
     * @param array $payload
     *
     * @return bool
     */
    protected function cardNeedsSaving(array $payload, OrderInterface $order): bool
    {
        if (!isset($payload['data']['metadata'])) {
            return false;
        }
        $metadata = $payload['data']['metadata'];
        $id = $payload['data']['source']['id'] ?? '';
        $saveCard = 0;
        if (isset($metadata['saveCard']) || isset($metadata['save_card'])) {
            $saveCard = $metadata['saveCard'] ?? $metadata['save_card'];
        }
        $saveCard = $saveCard || (bool)$order->getData(FlowGeneralSettings::SALES_ATTRIBUTE_SHOULD_SAVE_CARD);
        $customerId = 0;
        if (isset($metadata['customerId']) || isset($metadata['customer_id'])) {
            $customerId = $metadata['customerId'] ?? $metadata['customer_id'];
        }

        return isset($saveCard, $customerId, $id) &&
               (int)$saveCard === 1 &&
               (int)$customerId > 0 &&
               !empty($id);
    }

    /**
     * Save a card
     *
     * @param array $response
     * @param array $payload
     *
     * @return bool
     * @throws LocalizedException
     * @throws NoSuchEntityException
     * @throws Exception
     */
    protected function saveCard(array $response, array $payload): bool
    {
        // Get the customer
        $customerId = $payload['data']['metadata']['customerId'] ?? $payload['data']['metadata']['customer_id'];
        $customer = $this->shopperHandler->getCustomerData(['id' => $customerId]);

        // Save the card
        return $this->vaultHandler->setCardToken($payload['data']['source']['id'])->setCustomerId(
            $customer->getId()
        )->setCustomerEmail($customer->getEmail())->setResponse($response)->saveCard();
    }

    /**
     * createCsrfValidationException method
     *
     * @param RequestInterface $request
     *
     * @return InvalidRequestException|null
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * validateForCsrf method
     *
     * @param RequestInterface $request
     *
     * @return bool|null
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
