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

use Magento\Checkout\Model\Session as CheckoutSession;

/**
 * Compares the amount a Flow payment session was created with to the amount about to be submitted.
 *
 * The shopper confirms the session amount in the payment component (wallet sheets display it), while
 * the submit sends the grand total of the placed order. A difference means the basket changed after
 * the session was created and the session was not recreated, so the payment must not go through.
 */
class FlowSessionAmountGuard
{
    public function __construct(
        private readonly CheckoutSession $checkoutSession
    ) {
    }

    /**
     * Amount (in gateway minor units) recorded for the given Flow session, or null when none was
     * recorded (e.g. a session created before this tracking existed, or evicted from the tracked list).
     */
    public function getSessionAmount(?string $sessionId): ?int
    {
        if (!$sessionId) {
            return null;
        }

        $sessions = $this->checkoutSession->getFlowSessionAmounts() ?? [];
        $amount = $sessions[$sessionId] ?? null;

        return is_int($amount) ? $amount : null;
    }

    /**
     * True when an amount was recorded for the session and differs from $amount.
     *
     * A session without a recorded amount is let through. Amount and currency are recorded together
     * by FlowPrepareService (same request, same eviction), and both PlaceFlowOrder and
     * FlowSubmitOrderGuard refuse a session without a recorded currency, so this only spares the
     * sessions prepared before this tracking was deployed.
     */
    public function hasAmountChanged(?string $sessionId, int $amount): bool
    {
        $sessionAmount = $this->getSessionAmount($sessionId);

        return $sessionAmount !== null && $sessionAmount !== $amount;
    }
}
