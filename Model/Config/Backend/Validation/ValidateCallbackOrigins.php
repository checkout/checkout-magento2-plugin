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

namespace CheckoutCom\Magento2\Model\Config\Backend\Validation;

use CheckoutCom\Magento2\Model\Service\CallbackUrlValidator;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Each allowed callback origin must be an absolute http(s) origin such as https://www.example.com,
 * without user info, path, query or fragment, so that the list cannot widen more than intended.
 * An http origin is refused when CallbackUrlValidator would ignore it at runtime (store served over https)
 */
class ValidateCallbackOrigins extends Value
{
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly StoreManagerInterface $storeManager,
        private readonly CallbackUrlValidator $callbackUrlValidator,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * Reject the save when an entry is not a bare http(s) origin, and normalize the list
     *
     * @return Value
     * @throws LocalizedException
     */
    public function beforeSave(): Value
    {
        $entries = array_filter(array_map('trim', preg_split('/[\s,]+/', (string)$this->getValue()) ?: []));

        foreach ($entries as $entry) {
            if (!$this->isOrigin($entry)) {
                throw new LocalizedException(
                    __('"%1" is not a valid origin. Use the form https://www.example.com, one per line.', $entry)
                );
            }

            if (str_starts_with(strtolower($entry), 'http://') && !$this->isHttpAllowed()) {
                throw new LocalizedException(
                    __('"%1" uses http. Only https origins are used while the store is served over https.', $entry)
                );
            }
        }

        $this->setValue(implode("\n", $entries));

        return parent::beforeSave();
    }

    /**
     * True when http origins are used at runtime for the scope being saved: for a website, when one of its
     * store views is served over http; for the default scope, which applies to every website that does not
     * override the value, when at least one website is
     *
     * @return bool
     * @throws LocalizedException
     */
    private function isHttpAllowed(): bool
    {
        if ($this->getScope() === ScopeInterface::SCOPE_WEBSITES) {
            return $this->callbackUrlValidator->isHttpAllowed($this->storeManager->getWebsite($this->getScopeId()));
        }

        foreach ($this->storeManager->getWebsites() as $website) {
            if ($this->callbackUrlValidator->isHttpAllowed($website)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the entry is scheme://host[:port] with an optional trailing slash
     *
     * @param string $entry
     *
     * @return bool
     */
    private function isOrigin(string $entry): bool
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the origin checks rely on the native parser output
        $parts = parse_url($entry);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }

        if (isset($parts['path']) && $parts['path'] !== '/') {
            return false;
        }

        return in_array(strtolower($parts['scheme']), ['https', 'http'], true);
    }
}
