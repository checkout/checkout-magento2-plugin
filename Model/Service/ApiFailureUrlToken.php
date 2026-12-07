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

use Magento\Framework\Encryption\EncryptorInterface;

/**
 * Sign the payment/fail URL of API orders, which have no checkout session to prove that the caller owns the order.
 * Only the browser Checkout.com redirects after the payment receives the signed URL.
 */
class ApiFailureUrlToken
{
    /**
     * Query parameter carrying the token
     */
    public const PARAM = 'order-token';

    /**
     * Prefix of the signed value, so that the token cannot be reused by another signature of the module
     */
    private const SIGNED_PREFIX = 'checkoutcom_api_failure_url|';

    public function __construct(
        private readonly EncryptorInterface $encryptor
    ) {
    }

    /**
     * Add the token of the order to the failure URL
     *
     * @param string $url
     * @param string $reference Order increment id
     *
     * @return string
     */
    public function addToUrl(string $url, string $reference): string
    {
        if ($reference === '') {
            return $url;
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url . $separator . self::PARAM . '=' . $this->getToken($reference);
    }

    /**
     * True when the token is the one of the order
     *
     * @param string $reference Order increment id
     * @param string $token
     *
     * @return bool
     */
    public function isValid(string $reference, string $token): bool
    {
        if ($reference === '' || $token === '') {
            return false;
        }

        return hash_equals($this->getToken($reference), $token);
    }

    /**
     * Compute the token of the order: HMAC-SHA256 with the current Magento encryption key (crypt/key)
     *
     * @param string $reference
     *
     * @return string
     */
    private function getToken(string $reference): string
    {
        return $this->encryptor->hash(self::SIGNED_PREFIX . $reference);
    }
}
