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
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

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
     * Origins (scheme://host:port) of the secure and unsecure base URLs of the current website,
     * plus the extra origins configured for it.
     *
     * Only https origins are accepted, unless the secure base URL of a store view is itself http
     * (development setup): in that case http origins are accepted too, so a plain http callback
     * can never be used after a payment on a store served over https.
     *
     * @return string[]
     * @throws LocalizedException
     */
    private function getAllowedOrigins(): array
    {
        $candidateOrigins = [];
        $isHttpAllowed = false;
        $website = $this->storeManager->getWebsite();
        /** @var StoreInterface[] $stores */
        $stores = $website->getStores();

        foreach ($stores as $store) {
            if (!$store instanceof Store) {
                continue;
            }

            $secureOrigin = $this->getOrigin((string)$store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true));
            if ($secureOrigin !== null) {
                $candidateOrigins[] = $secureOrigin;
                $isHttpAllowed = $isHttpAllowed || str_starts_with($secureOrigin, 'http://');
            }

            $unsecureOrigin = $this->getOrigin((string)$store->getBaseUrl(UrlInterface::URL_TYPE_LINK, false));
            if ($unsecureOrigin !== null) {
                $candidateOrigins[] = $unsecureOrigin;
            }
        }

        foreach ($this->generalSettings->getAllowedCallbackOrigins((string)$website->getCode()) as $configuredOrigin) {
            $origin = $this->getOrigin($configuredOrigin);
            if ($origin !== null) {
                $candidateOrigins[] = $origin;
            }
        }

        $allowedOrigins = [];
        foreach ($candidateOrigins as $origin) {
            if ($isHttpAllowed || str_starts_with($origin, 'https://')) {
                $allowedOrigins[] = $origin;
            }
        }

        return array_unique($allowedOrigins);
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
