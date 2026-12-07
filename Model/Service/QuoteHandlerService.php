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

use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Helper\Logger;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status as ProductStatus;
use Magento\Checkout\Model\Session;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Directory\Model\CurrencyFactory;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Stdlib\Cookie\FailureToSendException;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\AddressInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Class QuoteHandlerService
 */
class QuoteHandlerService
{
    /**
     * Configurable product type code, kept as a string so that the module does not depend on
     * Magento_ConfigurableProduct
     */
    private const CONFIGURABLE_TYPE_CODE = 'configurable';

    private Session $checkoutSession;
    private CustomerSession $customerSession;
    private CookieManagerInterface $cookieManager;
    private QuoteFactory $quoteFactory;
    private CartRepositoryInterface $cartRepository;
    private StoreManagerInterface $storeManager;
    private ProductRepositoryInterface $productRepository;
    private Config $config;
    private ShopperHandlerService $shopperHandler;
    private Logger $logger;
    private DataObjectFactory $dataObjectFactory;
    private CurrencyFactory $currencyFactory;

    public function __construct(
        Session $checkoutSession,
        CustomerSession $customerSession,
        CookieManagerInterface $cookieManager,
        QuoteFactory $quoteFactory,
        CartRepositoryInterface $cartRepository,
        StoreManagerInterface $storeManager,
        ProductRepositoryInterface $productRepository,
        Config $config,
        ShopperHandlerService $shopperHandler,
        Logger $logger,
        DataObjectFactory $dataObjectFactory,
        CurrencyFactory $currencyFactory
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->customerSession = $customerSession;
        $this->cookieManager = $cookieManager;
        $this->quoteFactory = $quoteFactory;
        $this->cartRepository = $cartRepository;
        $this->storeManager = $storeManager;
        $this->productRepository = $productRepository;
        $this->config = $config;
        $this->shopperHandler = $shopperHandler;
        $this->logger = $logger;
        $this->dataObjectFactory = $dataObjectFactory;
        $this->currencyFactory = $currencyFactory;
    }

    /**
     * Create a new quote
     *
     * @param string|null $currency
     * @param mixed|null $customer
     *
     * @return CartInterface
     * @throws NoSuchEntityException|LocalizedException
     */
    public function createQuote(?string $currency = null, $customer = null): CartInterface
    {
        // Create the quote instance
        $quote = $this->quoteFactory->create();
        $quote->setStore($this->storeManager->getStore());

        // Set the currency
        if ($currency) {
            $quote->setCurrency($currency);
        } else {
            $quote->setCurrency();
        }

        // Set the quote customer
        if ($customer) {
            $quote->assignCustomer($customer);
        } else {
            $quote->assignCustomer($this->shopperHandler->getCustomerData());
        }

        return $quote;
    }

    /**
     * Get the order increment id from a quote
     *
     * @param CartInterface $quote
     *
     * @return string|null
     */
    public function getReference(CartInterface $quote): ?string
    {
        $this->cartRepository->save($quote->reserveOrderId());

        return $quote->getReservedOrderId();
    }

    /**
     * Prepares a quote for order placement
     *
     * @param string $methodId
     * @param CartInterface|null $quote
     * @param bool $alignCurrency Collect the totals in the quote currency (API orders, no checkout session)
     *
     * @return Quote|null
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function prepareQuote(string $methodId, ?CartInterface $quote = null, bool $alignCurrency = false): ?Quote
    {
        // Find quote and perform tasks
        $quote = $quote ?: $this->getQuote();
        if ($this->isQuote($quote)) {
            // Prepare the inventory
            $quote->setInventoryProcessed(false);

            // Totals are converted with the store current currency: it must be the quote currency,
            // which is not the case for an API call made without the checkout session
            if ($alignCurrency) {
                $this->alignStoreCurrencyWithQuote($quote);
            }

            // Collect totals
            $quote->collectTotals();

            // Check for guest user quote
            if (!$this->customerSession->isLoggedIn() && $quote->getCustomerId() == null) {
                $quote = $this->prepareGuestQuote($quote);
            }

            // Set the payment information
            $payment = $quote->getPayment();
            $payment->setMethod($methodId);

            return $quote;
        }

        return null;
    }

    /**
     * Use the quote currency as the store current currency for the totals collection and the order placement
     *
     * The quote currency code and rate are only updated when the quote is saved, which happens after the order
     * is placed: without this, the order keeps the quote currency code with totals in another currency.
     *
     * @param Quote $quote
     *
     * @return void
     * @throws LocalizedException The quote currency can no longer be used on the store
     * @throws NoSuchEntityException
     */
    private function alignStoreCurrencyWithQuote(Quote $quote): void
    {
        $quoteCurrencyCode = (string)$quote->getQuoteCurrencyCode();
        if ($quoteCurrencyCode === '') {
            return;
        }

        $store = $quote->getStore();
        if ($store->getCurrentCurrency()->getCode() === $quoteCurrencyCode) {
            return;
        }

        if (!in_array($quoteCurrencyCode, $store->getAvailableCurrencyCodes(true), true)
            || !$store->getBaseCurrency()->getRate($quoteCurrencyCode)
        ) {
            $this->logger->write(
                sprintf(
                    'Quote %s rejected: its currency %s is no longer available on store %s',
                    (string)$quote->getId(),
                    $quoteCurrencyCode,
                    (string)$store->getCode()
                )
            );

            throw new LocalizedException(
                __('The cart currency %1 is no longer available. Please review your cart.', $quoteCurrencyCode)
            );
        }

        $store->setData('current_currency', $this->currencyFactory->create()->load($quoteCurrencyCode));
    }

    /**
     * Find a quote
     *
     * @param mixed[] $fields
     *
     * @return CartInterface
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getQuote(array $fields = []): CartInterface
    {
        if (!empty($fields)) {
            // Get the quote factory
            $quoteFactory = $this->quoteFactory->create()->getCollection();

            // Add search filters
            foreach ($fields as $key => $value) {
                $quoteFactory->addFieldToFilter(
                    $key,
                    $value
                );
            }

            // Return the first result found
            $quote = $quoteFactory->setPageSize(1)->getLastItem();
        } else {
            // Try to find the quote in session
            $quote = $this->checkoutSession->getQuote();
        }

        return $quote;
    }

    /**
     * Checks if a quote exists and is valid
     *
     * @param mixed $quote
     *
     * @return bool
     */
    public function isQuote($quote): bool
    {
        return $quote instanceof Quote && $quote->getId() > 0;
    }

    /**
     * Sets the email for guest users
     *
     * @param CartInterface $quote
     * @param string|null $email
     *
     * @return CartInterface
     * @throws InputException
     * @throws FailureToSendException
     */
    public function prepareGuestQuote(CartInterface $quote, ?string $email = null): CartInterface
    {
        // Retrieve the user email
        $guestEmail = ($email) ? $email : $this->findEmail($quote);

        // Set the quote as guest
        $quote->setCustomerId(null)->setCustomerEmail($guestEmail)->setCustomerIsGuest(true)->setCustomerGroupId(
            GroupInterface::NOT_LOGGED_IN_ID
        );

        // Delete the cookie
        $this->cookieManager->deleteCookie(
            $this->config->getValue('email_cookie_name')
        );

        return $quote;
    }

    /**
     * Find a customer email
     *
     * @param CartInterface $quote
     *
     * @return string|null
     */
    public function findEmail(CartInterface $quote): ?string
    {
        // Get an array of possible values
        $emails = [
            $quote->getCustomerEmail(),
            $quote->getBillingAddress()->getEmail(),
            $this->cookieManager->getCookie(
                $this->config->getValue('email_cookie_name')
            ),
        ];

        // Return the first available value
        foreach ($emails as $email) {
            if ($email && !empty($email)) {
                return $email;
            }
        }

        return null;
    }

    /**
     * Gets the billing address.
     *
     * @return AddressInterface|null
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getBillingAddress(): ?AddressInterface
    {
        return $this->getQuote()->getBillingAddress();
    }

    /**
     * Gets an array of quote parameters
     *
     * @return mixed[]
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getQuoteData(): array
    {
        $data = [
            'value' => $this->getQuoteValue(),
            'currency' => $this->getQuoteCurrency(),
        ];

        $this->logger->additional($data, 'quote');

        return $data;
    }

    /**
     * Gets a quote value
     *
     * @return float
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getQuoteValue(): float
    {
        return $this->getQuote()->collectTotals()->getGrandTotal();
    }

    /**
     * Gets a quote currency
     *
     * @param CartInterface|null $quote
     *
     * @return string
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getQuoteCurrency(?CartInterface $quote = null): string
    {
        $quote = ($quote) ? $quote : $this->getQuote();
        $quoteCurrencyCode = $quote->getQuoteCurrencyCode();
        $storeCurrencyCode = $this->storeManager->getStore()->getCurrentCurrency()->getCode();

        return ($quoteCurrencyCode) ?: $storeCurrencyCode;
    }

    /**
     * Convert a quote amount to integer value for the gateway request
     *
     * @param float $amount
     * @param CartInterface $quote
     *
     * @return float|int|mixed
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function amountToGateway(float $amount, CartInterface $quote)
    {
        return $this->amountToGatewayForCurrency($amount, $this->getQuoteCurrency($quote));
    }

    /**
     * Convert an amount to integer value for the gateway request, using the currency sent to the gateway
     *
     * @param float $amount
     * @param string $currency
     *
     * @return float|int
     */
    public function amountToGatewayForCurrency(float $amount, string $currency)
    {
        // Get the x1 currency calculation mapping
        $currenciesX1 = explode(
            ',',
            $this->config->getValue('currencies_x1') ?? ''
        );

        // Get the x1000 currency calculation mapping
        $currenciesX1000 = explode(
            ',',
            $this->config->getValue('currencies_x1000') ?? ''
        );

        // Prepare the amount
        if (in_array($currency, $currenciesX1)) {
            return $amount;
        } elseif (in_array($currency, $currenciesX1000)) {
            return $amount * 1000;
        } else {
            return $amount * 100;
        }
    }

    /**
     * Saves the quote. This is needed
     *
     * @return void
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function saveQuote(): void
    {
        $this->cartRepository->save($this->getQuote());
    }

    /**
     * Add product items to a quote
     *
     * @param CartInterface $quote
     * @param mixed[] $data
     *
     * @return mixed
     * @throws NoSuchEntityException
     * @throws LocalizedException
     */
    public function addItems(CartInterface $quote, array $data)
    {
        $items = $this->buildProductData($data);
        $store = $this->storeManager->getStore();
        foreach ($items as $item) {
            if (isset($item['product_id']) && (int)$item['product_id'] > 0) {
                // Load the product in the current store scope
                $product = $this->productRepository->getById((int)$item['product_id'], false, (int)$store->getId());

                // The product must be assigned to the current website and enabled for the current store
                if (!$this->isAvailableInStore($product, $store)) {
                    throw $this->createProductNotFoundException();
                }

                // Only a configurable product has variations: other types ignore the selected options,
                // and their type instance has no getProductByAttributes() method
                $hasSelectedVariation = $product->getTypeId() === self::CONFIGURABLE_TYPE_CODE
                    && !empty($item['super_attribute']);

                // Magento resolves the selected variation without checking its website or status
                if ($hasSelectedVariation) {
                    $variation = $product->getTypeInstance()->getProductByAttributes(
                        $item['super_attribute'],
                        $product
                    );
                    // An unknown combination returns null: addProduct() below then returns an error
                    // message, converted into an exception, so the case needs no check here
                    if ($variation !== null) {
                        // Reload the variation in the current store scope so that its status is the store value
                        $variation = $this->productRepository->getById(
                            (int)$variation->getId(),
                            false,
                            (int)$store->getId()
                        );
                        if (!$this->isAvailableInStore($variation, $store)) {
                            throw $this->createProductNotFoundException();
                        }
                    }
                }

                // Get the quantity
                $quantity = isset($item['qty']) && (int)$item['qty'] > 0 ? $item['qty'] : 1;

                // Add the item, with the selected options for a configurable product
                if ($hasSelectedVariation) {
                    $buyRequest = $this->dataObjectFactory->create()->setData([
                        'product' => (int)$item['product_id'],
                        'qty' => $quantity,
                        'super_attribute' => $item['super_attribute'],
                    ]);
                    $result = $quote->addProduct($product, $buyRequest);
                } else {
                    $result = $quote->addProduct($product, $quantity);
                }

                // The quote returns an error message instead of throwing when the product cannot be added
                if (is_string($result)) {
                    throw new LocalizedException(__($result));
                }
            }
        }

        return $quote;
    }

    /**
     * Check that a product is assigned to the store website and enabled
     *
     * @param Product $product
     * @param StoreInterface $store
     *
     * @return bool
     */
    private function isAvailableInStore(Product $product, StoreInterface $store): bool
    {
        $websiteIds = array_map('intval', $product->getWebsiteIds());

        return in_array((int)$store->getWebsiteId(), $websiteIds, true)
            && (int)$product->getStatus() === ProductStatus::STATUS_ENABLED;
    }

    /**
     * Create the exception thrown when a requested product cannot be sold in the current store
     *
     * @return NoSuchEntityException
     */
    private function createProductNotFoundException(): NoSuchEntityException
    {
        return new NoSuchEntityException(
            __('The product that was requested doesn\'t exist. Verify the product and try again.')
        );
    }

    /**
     * Creates a formatted array with the purchased product data.
     *
     * @param mixed[] $data
     *
     * @return mixed[]
     */
    public function buildProductData(array $data): array
    {
        // Prepare the base array
        $output = [
            'product_id' => $data['product'],
            'qty' => $data['qty'],
        ];

        // Add product variations
        if (isset($data['super_attribute']) && !empty($data['super_attribute'])) {
            $output['super_attribute'] = $data['super_attribute'];
        }

        return [$output];
    }

    /**
     * Gets quote data for a payment request
     *
     * @param CartInterface $quote
     *
     * @return mixed[]
     */
    public function getQuoteRequestData(CartInterface $quote): array
    {
        $data = [
            'quote_id' => $quote->getId(),
            'store_id' => $quote->getStoreId(),
            'customer_email' => $quote->getCustomerEmail(),
        ];

        $this->logger->additional($data, 'quote');

        return $data;
    }

    /**
     *  Prepares the quote filters
     *
     * @param mixed $paymentDetails
     * @param string $reservedIncrementId
     *
     * @return mixed[]
     */
    public function prepareQuoteFilters($paymentDetails, string $reservedIncrementId): array
    {
        // Prepare the filters array
        $filters = ['increment_id' => $reservedIncrementId];

        // Retrieve the quote metadata
        $quoteData = isset($paymentDetails->metadata['quoteData']) && !empty($paymentDetails->metadata['quoteData']) ? json_decode(
            $paymentDetails->metadata['quoteData'],
            true
        ) : [];

        return array_merge($filters, $quoteData);
    }
}
