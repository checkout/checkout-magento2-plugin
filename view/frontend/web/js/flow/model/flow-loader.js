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

/**
 * Shared Flow session loader (singleton).
 *
 * The checkout page renders several Checkout.com Flow payment methods (Card + APMs, Google Pay,
 * Apple Pay) as independent Magento renderers. Without coordination each would call
 * `checkout_com/flow/prepare` and create its own CheckoutWebComponents instance — i.e. multiple
 * payment sessions per page. This module guarantees a SINGLE prepare call + a SINGLE
 * CheckoutWebComponents instance, shared by every method; each method then `create()`s its own
 * components from that shared instance.
 */
define(
    [
        'mage/url',
        'flowjs',
        'CheckoutCom_Magento2/js/common/view/payment/utilities',
        'Magento_Checkout/js/model/full-screen-loader',
        'Magento_Checkout/js/model/quote',
        'Magento_Checkout/js/checkout-data',
        'Magento_Customer/js/model/customer',
        'CheckoutCom_Magento2/js/flow/model/guest-email',
        'ko'
    ],
    function (Url, CheckoutWebComponents, Utilities, FullScreenLoader, Quote, CheckoutData, Customer, GuestEmail, ko) {
        'use strict';

        let loadPromise = null;
        let sharedData = null;
        // Guest email the current session was created with ('' when none was known).
        let sessionGuestEmail = '';
        // Quote totals the current session was created with (see getTotalsKey).
        let sessionTotalsKey = null;
        const reloadSubscribers = [];
        // True from the moment the session stops matching the quote until a new one is ready and
        // every method has rebuilt its components: a payment started meanwhile would be refused.
        const renewing = ko.observable(false);
        // Reload (prepare + components rebuild) in progress, null otherwise.
        let pendingReload = null;

        /**
         * Amount and currency of the quote, as one comparable key.
         *
         * base_grand_total alone misses a pure currency switch (it stays the same amount in base
         * currency), so the quote currency is part of the key.
         *
         * @returns {string|null}
         */
        function getTotalsKey() {
            const totals = Quote.totals();

            if (!totals) {
                return null;
            }

            return `${totals.base_grand_total}|${totals.quote_currency_code}`;
        }

        /**
         * Guest email known client-side.
         *
         * Magento only persists it on the quote at `set-payment-information` / `place-order`. When
         * the payment step renders — i.e. when prepare runs — the quote may therefore carry a
         * billing address with no email, typically when the form was restored from `checkout-data`
         * on a returning shopper. Checkout.com then silently drops every payment method requiring
         * an email, Tamara among them. The session customer cannot be changed afterwards, hence
         * the session being recreated once a validated email shows up (see bottom of this file).
         *
         * @returns {string}
         */
        function getGuestEmail() {
            if (Customer.isLoggedIn()) {
                return '';
            }

            return Quote.guestEmail || CheckoutData.getValidatedEmailValue() || '';
        }

        /**
         * Build the prepare URL, signalling native Apple Pay availability (as the stock flow did)
         * and the guest email when the server does not know it yet.
         * @returns {string}
         */
        function buildPrepareUrl() {
            const baseUrl = Url.build('checkout_com/flow/prepare'),
                separatorUrl = baseUrl.includes('?') ? '&' : '?';
            const isNative = Utilities.browserRendersNativeApplePay() ? '1' : '0';
            const guestEmail = getGuestEmail();

            sessionGuestEmail = guestEmail;
            sessionTotalsKey = getTotalsKey();

            let url = baseUrl + separatorUrl + 'flow_apple_pay_is_native=' + isNative;

            if (guestEmail) {
                url += '&flow_guest_email=' + encodeURIComponent(guestEmail);
            }

            return url;
        }

        /**
         * Perform the single prepare + CheckoutWebComponents init.
         * @returns {Promise<{checkout: Object, data: Object}>}
         */
        function init() {
            loadPromise = (async function () {
                const response = await fetch(buildPrepareUrl(), { method: 'GET' });
                const data = await response.json();

                if (!response.ok) {
                    throw new Error('Flow prepare failed');
                }

                sharedData = data;

                let appearance = data.appearance;

                if (appearance !== '') {
                    try {
                        appearance = JSON.parse(appearance);
                    } catch (e) {
                        Utilities.log(e);
                        appearance = '';
                    }
                }

                const checkout = await CheckoutWebComponents({
                    paymentSession: data.paymentSession,
                    publicKey: data.publicKey,
                    environment: data.environment,
                    appearance: appearance,
                    componentOptions: {
                        flow: { showPayButton: false },
                        card: {
                            displayCardholderName: Number(
                                window.checkoutConfig?.payment?.checkoutcom_magento2?.checkoutcom_card_payment?.display_cardholder_name
                            ) === 0 ? 'hidden' : 'top'
                        }
                    },
                    onError: (component, error) => {
                        const paymentId = error.details?.paymentSessionId;

                        Utilities.log('Flow error with payment method ' + component?.type, error);
                        FullScreenLoader.stopLoader();

                        if (paymentId) {
                            Utilities.redirectFailedPayment(paymentId, null);
                        }
                    }
                });

                return { checkout: checkout, data: data };
            })();

            return loadPromise;
        }

        const FlowLoader = {
            /**
             * Get the shared {checkout, data}. The first caller triggers the single prepare +
             * CheckoutWebComponents init; subsequent callers reuse the same promise.
             * @returns {Promise<{checkout: Object, data: Object}>}
             */
            load: function () {
                if (!loadPromise) {
                    init();
                }

                return loadPromise;
            },

            /**
             * Register a callback re-run whenever the session is reloaded (country / totals change).
             * @param {Function} fn - fn(checkout, data)
             */
            onReload: function (fn) {
                reloadSubscribers.push(fn);
            },

            /**
             * Discard the current session and create a fresh one, then notify all subscribers so
             * every method re-builds its components against the new session.
             * @returns {Promise<{checkout: Object, data: Object}>}
             */
            reload: function () {
                loadPromise = null;
                sharedData = null;
                renewing(true);

                const promise = this.load();

                pendingReload = promise;

                promise.then(function (result) {
                    // A newer reload started meanwhile: only its session must rebuild the components
                    if (promise !== loadPromise) {
                        return null;
                    }

                    const builds = reloadSubscribers.map(function (fn) {
                        try {
                            return fn(result.checkout, result.data);
                        } catch (e) {
                            Utilities.log(e);

                            return null;
                        }
                    });

                    return Promise.allSettled(builds);
                }).catch(function (e) {
                    Utilities.log(e);
                }).finally(function () {
                    if (pendingReload === promise) {
                        pendingReload = null;
                    }

                    // Only the newest reload ends the renewal, and only if the totals did not change
                    // again meanwhile (the totals subscriber then triggers another reload)
                    if (promise === loadPromise && getTotalsKey() === sessionTotalsKey) {
                        renewing(false);
                    }
                });

                return promise;
            },

            /**
             * True while the session is being renewed: the pay buttons must not start a payment.
             * @type {ko.observable<boolean>}
             */
            isRenewing: renewing,

            /**
             * @returns {Object|null} the prepare response data (paymentSession, publicKey, ...)
             */
            getData: function () {
                return sharedData;
            },

            /**
             * @returns {string|null} the shared payment session id
             */
            getSessionId: function () {
                return sharedData?.paymentSession?.id ?? null;
            }
        };

        /**
         * Recreate the session when the guest validates an email it was not created with: the
         * payment step can render before the email is typed (virtual quote, one-page checkouts).
         * Rate limited so typing does not create one session per keystroke, and deferred until any
         * in-flight prepare settles. A failed prepare is left alone, its method stays hidden.
         */
        ko.pureComputed(GuestEmail)
            .extend({ rateLimit: { timeout: 1000, method: 'notifyWhenChangesStop' } })
            .subscribe(function (email) {
                if (!loadPromise || !email || Customer.isLoggedIn() || email === sessionGuestEmail) {
                    return;
                }

                loadPromise.then(function () {
                    if (getGuestEmail() !== sessionGuestEmail) {
                        FlowLoader.reload();
                    }
                }).catch(function () {});
            });

        /**
         * Recreate the session when the quote amount or currency changes (coupon, shipping method,
         * currency switch...), whichever Flow method is selected: the card, the APMs and the wallets
         * all pay with this shared session, and the server refuses a submit whose order total differs
         * from the amount the session was created with. Deferred until any in-flight prepare settles,
         * then compared again, since that prepare may already carry the new totals.
         */
        ko.pureComputed(getTotalsKey)
            .extend({ rateLimit: { timeout: 500, method: 'notifyWhenChangesStop' } })
            .subscribe(function () {
                if (!loadPromise) {
                    return;
                }

                const current = loadPromise;

                current.then(function () {
                    if (getTotalsKey() !== sessionTotalsKey) {
                        FlowLoader.reload();

                        return;
                    }

                    // The totals went back to the session ones (e.g. coupon removed right away)
                    if (current === loadPromise) {
                        renewing(false);
                    }
                }).catch(function () {
                    // A failed prepare leaves its methods hidden: do not keep the buttons blocked
                    if (current === loadPromise) {
                        renewing(false);
                    }
                });
            });

        /**
         * Block the pay buttons as soon as the totals stop matching the session, without waiting
         * for the rate limited reload above. Release them when the totals go back to the session
         * ones before any reload started: the rate limited subscriber is not notified in that
         * case, since its value did not change over the period.
         */
        ko.pureComputed(getTotalsKey).subscribe(function (key) {
            if (!loadPromise) {
                return;
            }

            if (key !== sessionTotalsKey) {
                renewing(true);

                return;
            }

            if (!pendingReload) {
                renewing(false);
            }
        });

        return FlowLoader;
    }
);
