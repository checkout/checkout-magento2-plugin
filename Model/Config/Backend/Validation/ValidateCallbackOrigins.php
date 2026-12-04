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

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

/**
 * Each allowed callback origin must be an absolute http(s) origin such as https://www.example.com,
 * without user info, path, query or fragment, so that the list cannot widen more than intended
 */
class ValidateCallbackOrigins extends Value
{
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
        }

        $this->setValue(implode("\n", $entries));

        return parent::beforeSave();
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
