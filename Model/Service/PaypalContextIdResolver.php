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

use CheckoutCom\Magento2\Controller\Paypal\Review;
use Magento\Framework\App\RequestInterface;

/**
 * Read the PayPal payment context id from the request and keep it only when its format is valid
 */
class PaypalContextIdResolver
{
    /**
     * Allowed format of a Checkout.com payment context id
     */
    public const PAYMENT_CONTEXT_ID_PATTERN = '/^pct_[a-z0-9]{20,64}$/D';

    public function __construct(
        private readonly RequestInterface $request
    ) {
    }

    /**
     * Valid payment context id of the current request, or an empty string
     *
     * @return string
     */
    public function resolve(): string
    {
        $paymentContextId = (string)$this->request->getParam(Review::PAYMENT_CONTEXT_ID_PARAMETER);

        return preg_match(self::PAYMENT_CONTEXT_ID_PATTERN, $paymentContextId) ? $paymentContextId : '';
    }
}
