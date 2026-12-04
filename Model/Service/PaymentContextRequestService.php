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

namespace CheckoutCom\Magento2\Model\Service;

use Checkout\Payments\AuthorizationType;
use Checkout\Payments\Contexts\PaymentContextsItems;
use Checkout\Payments\Contexts\PaymentContextsRequest;
use Checkout\Payments\PaymentType;
use Checkout\Payments\ProcessingSettings;
use Checkout\Payments\Request\Source\AbstractRequestSource;
use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Helper\Logger as MagentoLoggerHelper;
use CheckoutCom\Magento2\Helper\Utilities;
use Exception;
use Magento\Checkout\Model\Session;
use Magento\Directory\Model\ResourceModel\Region\CollectionFactory as RegionCollectionFactory;
use Magento\Framework\UrlInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\AddressInterface;
use Magento\Quote\Api\Data\AddressInterfaceFactory;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class PaymentContextRequestService
{
    /**
     * Checkout session key holding the payment context ids created for the current quote
     */
    private const SESSION_PAYMENT_CONTEXTS_KEY = 'checkoutcom_payment_contexts';
    /**
     * Maximum number of payment context ids kept in session for a quote
     */
    private const MAX_STORED_PAYMENT_CONTEXTS = 10;

    /**
     * Should we set the shipping fils as an item line (if no it's used on "processing" request part)
     */
    protected bool $setShippingFeesAsItem = false;
    /**
     * Should we substract the dicount amount from the unit price of each item ?
     */
    protected bool $collectDiscountAmountOnItemUnitPrice = true;
    /**
     * Should we force authorise mode instead of capture for this context
     */
    protected bool $forceAuthorize = false;
    /**
     * The payment type for this context (default Regular)
     *
     * @see PaymentType
     */
    protected ?string $paymentType = null;
    /**
     * The Authorize type type for this context (Default Final)
     *
     * @see AuthorizationType
     */
    protected ?string $authorizeType = null;

    protected StoreManagerInterface $storeManager;
    protected ApiHandlerService $apiHandler;
    protected Session $checkoutSession;
    protected Config $checkoutConfigProvider;
    protected UrlInterface $urlBuilder;
    protected ApiHandlerService $apiHandlerService;
    protected MagentoLoggerHelper $ckoLogger;
    protected Utilities $utilities;
    protected AddressInterfaceFactory $addressInterfaceFactory;
    protected RegionCollectionFactory $regionCollectionFactory;
    protected CartRepositoryInterface $cartRepository;
    protected ShopperHandlerService $shopperHandlerService;

    public function __construct(
        StoreManagerInterface $storeManager,
        ApiHandlerService $apiHandler,
        Session $checkoutSession,
        Config $checkoutConfigProvider,
        UrlInterface $urlBuilder,
        ApiHandlerService $apiHandlerService,
        MagentoLoggerHelper $ckoLogger,
        Utilities $utilities,
        AddressInterfaceFactory $addressInterfaceFactory,
        RegionCollectionFactory $regionCollectionFactory,
        CartRepositoryInterface $cartRepository,
        ShopperHandlerService $shopperHandlerService
    ) {
        $this->storeManager = $storeManager;
        $this->apiHandler = $apiHandler;
        $this->checkoutSession = $checkoutSession;
        $this->checkoutConfigProvider = $checkoutConfigProvider;
        $this->urlBuilder = $urlBuilder;
        $this->apiHandlerService = $apiHandlerService;
        $this->ckoLogger = $ckoLogger;
        $this->addressInterfaceFactory = $addressInterfaceFactory;
        $this->regionCollectionFactory = $regionCollectionFactory;
        $this->cartRepository = $cartRepository;
        $this->shopperHandlerService = $shopperHandlerService;
        $this->utilities = $utilities;
    }

    public function makePaymentContextRequests(
        AbstractRequestSource $source
    ): array {
        $quote = $this->getQuote();
        if (!$quote->getId() || ($quote->getId() && !$quote->getItemsQty())) {
            return [];
        }

        $request = $this->getContextRequest($quote, $source);

        $this->ckoLogger->additional($this->utilities->objectToArray($request), 'payment');

        $storeCode = $this->storeManager->getStore($quote->getStoreId())->getCode();
        $api = $this->apiHandlerService->init($storeCode, ScopeInterface::SCOPE_STORE);

        $response = $api->getCheckoutApi()
            ->getPaymentContextsClient()
            ->createPaymentContexts($request);

        if (!empty($response['id']) && is_string($response['id'])) {
            $this->storePaymentContextId($response['id'], (int)$quote->getId());
        }

        return $response;
    }

    /**
     * Check that the given payment context id has been created for the current checkout session quote
     */
    public function isPaymentContextIdAllowed(string $paymentContextId): bool
    {
        $quoteId = (int)$this->getQuote()->getId();
        $storedContexts = $this->checkoutSession->getData(self::SESSION_PAYMENT_CONTEXTS_KEY);
        if ($paymentContextId === ''
            || !$quoteId
            || !is_array($storedContexts)
            || (int)($storedContexts['quote_id'] ?? 0) !== $quoteId
        ) {
            return false;
        }

        return in_array($paymentContextId, $storedContexts['ids'] ?? [], true);
    }

    public function getPaymentContextById(string $paymentContextId, int $storeId, ?bool $refreshQuote = false, ?PaymentInterface $paymentMethod = null): array
    {
        if (!$this->isPaymentContextIdAllowed($paymentContextId)) {
            $this->ckoLogger->write('Payment context id rejected: not created for the current quote');

            return [];
        }

        $storeCode = $this->storeManager->getStore($storeId)->getCode();
        $api = $this->apiHandlerService->init($storeCode, ScopeInterface::SCOPE_STORE);
        try {
            $contextDatas = $api->getCheckoutApi()->getPaymentContextsClient()->getPaymentContextDetails($paymentContextId);
            if ($refreshQuote) {
                $this->refreshQuoteWithPaymentContext($contextDatas, $paymentMethod);
            }

            return $contextDatas;
        } catch (Exception $e) {
            return [];
        }
    }

    public function refreshQuoteWithPaymentContext(array $contextDatas, ?PaymentInterface $paymentMethod = null): void
    {
        if (empty($contextDatas)) {
            return;
        }

        $quote = $this->getQuote();
        $paymentRequestsDatas = $contextDatas['payment_request'] ?? [];
        $accountHolder = $paymentRequestsDatas['source']['account_holder'] ?? [];
        $name = !empty($paymentRequestsDatas['customer']['name']) ? explode(' ', $paymentRequestsDatas['customer']['name'], 2) : [];
        $quote->setCustomerFirstname($name[0] ?? $quote->getCustomerFirstname());
        $quote->setCustomerLastname($name[1] ?? $quote->getCustomerLastname());
        $customerEmail = $paymentRequestsDatas['customer']['email'] ?? ($accountHolder['email'] ?? null);
        $quote->setCustomerEmail($customerEmail ?: $quote->getCustomerEmail());

        /** @var AddressInterface $quoteAddress */
        $quoteAddress = $this->addressInterfaceFactory->create();
        $shippingAddressRequesDatas = $paymentRequestsDatas['shipping']['address'] ?? [];
        $shippingName = !empty($paymentRequestsDatas['shipping']['first_name']) ? explode(' ', $paymentRequestsDatas['shipping']['first_name'], 2) : [];
        $payerName = !empty($accountHolder['full_name']) ? explode(' ', trim((string)$accountHolder['full_name']), 2) : [];
        $firstname = $shippingName[0] ?? ($payerName[0] ?? null);
        $lastname = $shippingName[1] ?? ($payerName[1] ?? ($payerName[0] ?? null));
        $quoteAddress->setFirstname($firstname ?: $quoteAddress->getFirstname());
        $quoteAddress->setLastname($lastname ?: $quoteAddress->getLastname());
        $quoteAddress->setEmail($customerEmail ?: $quote->getCustomerEmail());
        $quoteAddress->setCity($shippingAddressRequesDatas['city'] ?? $quoteAddress->getCity());
        $quoteAddress->setCountryId($shippingAddressRequesDatas['country'] ?? $quoteAddress->getCountry());
        $quoteAddress->setPostcode($shippingAddressRequesDatas['zip'] ?? $quoteAddress->getPostcode());

        $streets = [];
        $i = 1;
        while ($i < 4) {
            if (!empty($shippingAddressRequesDatas['address_line' . $i])) {
                $streets[] = $shippingAddressRequesDatas['address_line' . $i];
            }
            $i++;
        }
        $quoteAddress->setStreet($streets);

        // Manage region
        $stateName = $shippingAddressRequesDatas['state'] ?? null;
        if ($stateName) {
            $regionCollection = $this->regionCollectionFactory->create();
            $region = $regionCollection->addFieldToFilter('default_name', ['eq' => $stateName])->getFirstItem();
            if ($region->getId()) {
                $quoteAddress->setRegionCode($region->getCode());
                $quoteAddress->setRegionId($region->getRegionId());
            }
        }

        // Set Payment method if given
        if ($paymentMethod) {
            $quote->setPayment($paymentMethod);
        }

        //Assign addresse and save quote
        $quote->setBillingAddress($quoteAddress)->setShippingAddress($quoteAddress);
        $this->cartRepository->save($quote);
    }

    private function getContextRequest(
        CartInterface $quote,
        AbstractRequestSource $source
    ): PaymentContextsRequest {
        $capture = $this->forceAuthorize ? false : $this->checkoutConfigProvider->needsAutoCapture();

        // Global informations
        $request = new PaymentContextsRequest();
        $request->amount = $this->utilities->formatDecimals($quote->getGrandTotal() * 100);
        $request->payment_type = $this->getPaymentType();
        $request->currency = $quote->getCurrency()->getQuoteCurrencyCode();
        $request->capture = $capture;
        $request->processing_channel_id = $this->checkoutConfigProvider->getValue('channel_id');
        $request->authorizationType = $this->getAuthorizeType();

        $processing = new ProcessingSettings();
        $processing->locale = str_replace('_', '-', $this->shopperHandlerService->getCustomerLocale());

        $shipping = $quote->getShippingAddress();
        if ($shipping->getShippingDescription() && $shipping->getShippingInclTax() > 0) {
            if (!$this->setShippingFeesAsItem) {
                $processing->shipping_amount = $this->utilities->formatDecimals($shipping->getShippingInclTax() * 100);
            }
        }
        $request->processing = $processing;

        // Source
        $request->source = $source;

        // Items
        $request->items = $this->getRequestItems($quote);

        // Urls
        $request->success_url = $this->urlBuilder->getUrl('checkout/onepage/success');
        $request->failure_url = $this->urlBuilder->getUrl('checkout/onepage/failure');

        return $request;
    }

    public function getRequestItems(CartInterface $quote): array
    {
        $items = [];
        /** @var Quote\Item $item */
        foreach ($quote->getAllVisibleItems() as $item) {
            $discount = $discountOnUnitPrice = $this->utilities->formatDecimals($item->getDiscountAmount()) * 100;
            if (!$this->collectDiscountAmountOnItemUnitPrice) {
                $discountOnUnitPrice = 0;
            }
            $rowAmount = ($this->utilities->formatDecimals($item->getRowTotalInclTax()) * 100) -
                         ($this->utilities->formatDecimals($discount));
            $unitPrice = ($this->utilities->formatDecimals($item->getRowTotalInclTax() / $item->getQty()) * 100) -
                         ($this->utilities->formatDecimals($discountOnUnitPrice / $item->getQty()));
            // Api does not accept 0 prices
            if (!$unitPrice) {
                continue;
            }

            $contextItem = new PaymentContextsItems();
            $contextItem->reference = $item->getSku();
            $contextItem->quantity = $item->getQty();
            $contextItem->name = $item->getName();
            $contextItem->discount_amount = $discount;
            $contextItem->unit_price = $unitPrice;
            $contextItem->total_amount = $rowAmount;

            $items[] = $contextItem;
        }

        // Shipping fee
        $shipping = $quote->getShippingAddress();

        if ($this->setShippingFeesAsItem && $shipping->getShippingDescription() && $shipping->getShippingInclTax() > 0) {
            $product = new PaymentContextsItems();
            $product->name = $shipping->getShippingDescription();
            $product->quantity = 1;
            $product->unit_price = $shipping->getShippingInclTax() * 100;
            $product->total_amount = $shipping->getShippingInclTax() * 100;

            $items[] = $product;
        }

        return $items;
    }

    /**
     * Remember a payment context id created for the given quote in the checkout session
     */
    private function storePaymentContextId(string $paymentContextId, int $quoteId): void
    {
        $storedContexts = $this->checkoutSession->getData(self::SESSION_PAYMENT_CONTEXTS_KEY);
        $ids = [];
        if (is_array($storedContexts) && (int)($storedContexts['quote_id'] ?? 0) === $quoteId) {
            $ids = $storedContexts['ids'] ?? [];
        }

        $ids[] = $paymentContextId;
        $ids = array_slice(array_values(array_unique($ids)), -self::MAX_STORED_PAYMENT_CONTEXTS);

        $this->checkoutSession->setData(
            self::SESSION_PAYMENT_CONTEXTS_KEY,
            [
                'quote_id' => $quoteId,
                'ids' => $ids,
            ]
        );
    }

    private function getQuote(): CartInterface
    {
        return $this->checkoutSession->getQuote();
    }

    public function setShippingFeesAsItem(bool $value): self
    {
        $this->setShippingFeesAsItem = $value;

        return $this;
    }

    public function setForceAuthorizeMode(bool $value): self
    {
        $this->forceAuthorize = $value;

        return $this;
    }

    public function collectDiscountAmountOnItemUnitPrice(bool $value): self
    {
        $this->collectDiscountAmountOnItemUnitPrice = $value;

        return $this;
    }

    public function setPaymentType(string $paymentType): self
    {
        $this->paymentType = $paymentType;

        return $this;
    }

    private function getPaymentType(): string
    {
        if (!$this->paymentType) {
            return PaymentType::$regular;
        }

        return $this->paymentType;
    }

    private function getAuthorizeType(): string
    {
        if (!$this->authorizeType) {
            return AuthorizationType::$final;
        }

        return $this->authorizeType;
    }
}
