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

use CheckoutCom\Magento2\Provider\GeneralSettings;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;

/**
 * Check that a success / failure URL supplied by an API caller stays on the store domains
 * or on an origin allowed in the configuration (headless front), so that the payment
 * return controllers can never be used as an open redirect
 */
class CallbackUrlValidator
{
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly GeneralSettings $generalSettings
    ) {
    }

    /**
     * True when the URL is absolute and its scheme, host and port match a base URL
     * of one of the store views of the current website, or one of the allowed origins
     * configured for that website
     *
     * @param mixed $url
     *
     * @return bool
     */
    public function isAllowed(mixed $url): bool
    {
        if (!is_string($url) || $url === '' || preg_match('/[\s\\\\\x00-\x1F\x7F]/', $url)) {
            return false;
        }

        $origin = $this->getOrigin($url);
        if ($origin === null) {
            return false;
        }

        try {
            $allowedOrigins = $this->getAllowedOrigins();
        } catch (LocalizedException $e) {
            return false;
        }

        return in_array($origin, $allowedOrigins, true);
    }

    /**
     * True when the secure base URL of a store view of the website is itself http (development setup).
     * Only then are http origins accepted, so a plain http callback can never be used after a payment
     * on a store served over https
     *
     * @param WebsiteInterface $website
     *
     * @return bool
     */
    public function isHttpAllowed(WebsiteInterface $website): bool
    {
        foreach ($this->getStores($website) as $store) {
            $secureOrigin = $this->getOrigin((string)$store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true));
            if ($secureOrigin !== null && str_starts_with($secureOrigin, 'http://')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Origins (scheme://host:port) of the secure and unsecure base URLs of the current website,
     * plus the extra origins configured for it, keeping only https origins unless http is allowed
     *
     * @return string[]
     * @throws LocalizedException
     */
    private function getAllowedOrigins(): array
    {
        $candidateOrigins = [];
        $website = $this->storeManager->getWebsite();

        foreach ($this->getStores($website) as $store) {
            foreach ([true, false] as $isSecure) {
                $origin = $this->getOrigin((string)$store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $isSecure));
                if ($origin !== null) {
                    $candidateOrigins[] = $origin;
                }
            }
        }

        foreach ($this->generalSettings->getAllowedCallbackOrigins((string)$website->getCode()) as $configuredOrigin) {
            $origin = $this->getOrigin($configuredOrigin);
            if ($origin !== null) {
                $candidateOrigins[] = $origin;
            }
        }

        $isHttpAllowed = $this->isHttpAllowed($website);
        $allowedOrigins = [];
        foreach ($candidateOrigins as $origin) {
            if ($isHttpAllowed || str_starts_with($origin, 'https://')) {
                $allowedOrigins[] = $origin;
            }
        }

        return array_unique($allowedOrigins);
    }

    /**
     * Store views of the website
     *
     * @param WebsiteInterface $website
     *
     * @return Store[]
     */
    private function getStores(WebsiteInterface $website): array
    {
        if (!$website instanceof Website) {
            return [];
        }

        return array_filter(
            $website->getStores(),
            static fn ($store): bool => $store instanceof Store
        );
    }

    /**
     * Normalized origin of an absolute http(s) URL, null when the URL is not one
     *
     * @param string $url
     *
     * @return string|null
     */
    private function getOrigin(string $url): ?string
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the origin checks rely on the native parser output
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && $scheme !== 'http') {
            return null;
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
    }
}
