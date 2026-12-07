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

define([
    'ko',
    'uiComponent',
    'Magento_Customer/js/customer-data',
], function(ko, Component, customerData) {
    'use strict';

    // True once window.checkoutConfig comes from the "cart" section, so later section updates keep refreshing it.
    let isConfigFromSection = false;

    return Component.extend({
        isVisible: ko.observable(false),

        initialize: function() {
            this._super();
            let cartData = customerData.get('cart');
            this._applyCheckoutConfig(cartData());
            this.isVisible(cartData()['summary_count'] > 0
                && cartData()['checkoutcom_apple_pay']
                && cartData()['checkoutcom_apple_pay']['active'] === '1',
            );

            cartData.subscribe((updatedCart) => {
                this._applyCheckoutConfig(updatedCart);

                this.isVisible(updatedCart['summary_count'] > 0
                    && updatedCart['checkoutcom_apple_pay']
                    && updatedCart['checkoutcom_apple_pay']['active'] === '1');
            });
        },

        /**
         * Load the cart dependent checkout config from the private "cart" section.
         * It is not rendered in the HTML of cacheable pages. A full config rendered by the server
         * (cart page, PayPal review page) is never overwritten.
         *
         * @param {Object} cart
         * @return {void}
         */
        _applyCheckoutConfig: function (cart) {
            if (typeof window.checkoutConfig !== 'undefined'
                && (isConfigFromSection || typeof window.checkoutConfig.quoteData === 'undefined')
                && cart
                && cart['checkoutConfigProvider']
            ) {
                window.checkoutConfig = {...cart['checkoutConfigProvider']};
                isConfigFromSection = true;
            }
        },
    });
});
