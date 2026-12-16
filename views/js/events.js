/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License version 3.0
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 *
 * @author    PrestaRock
 * @copyright 2008-2026 PrestaRock
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 */
$(document).ready(function () {
    if($('body#product').length) {
        sendViewedProduct();
    }

    $('#checkout input[name="email"]').on('focusout', function () {
        sendCheckoutStarted();
    });

    $('#order input[name="email"]').on('focusout', function () {
        sendCheckoutStarted();
    });

    // ----------------- Methods -----------------
    function sendViewedProduct() {
        let id_product;

        id_product = $('input#product_page_product_id').val();

        if (!id_product)
        {
            return;
        }

        getProductInfo(id_product, function (data) {
            if (typeof data['properties'] == 'undefined') {
                return;
            }

            let data_array = {
                origin: "api",
                eventVersion: "v4",
                "eventTime": new Date().toISOString().split('.')[0] + 'Z',
                properties: data['properties'],
            };

            sendToOmnisend('viewed product', data_array);
        });
    }

    function sendCheckoutStarted() {
        let email;

        // The first email input in #checkout is the login form's, which is empty for a guest
        // filling in the customer form below it - and .val() on a set returns the first
        // element only, so the event was dropped for exactly the visitors it is meant for.
        email = $('#checkout #login-form input[name="email"]').val()
            || $('#checkout #customer-form input[name="email"]').val()
            || $('#checkout input[name="email"]').val();

        if (!email)
        {
            return;
        }

        getCheckoutInfo(email, function (data) {
            if (typeof data['properties'] == 'undefined' || typeof data['contact'] == 'undefined') {
                return;
            }

            let data_array = {
                origin: 'api',
                properties: data['properties'],
                contact: data['contact'],
            };

            sendToOmnisend('started checkout', data_array);
        });
    }

    function getProductInfo(id_product, callback) {

        if (!id_product.length)
        {
            return false;
        }

        let parameters = {
            'id_product': id_product
        };

        execAjax('viewedProduct', parameters, callback);
    }

    function getCheckoutInfo(email, callback) {

        if (!email.length)
        {
            return false;
        }

        let parameters = {
            'email': email
        };

        execAjax('startedCheckout', parameters, callback);
    }

    function execAjax(action, parameters, callback) {

        let default_parameters = {
            'ajax': 1,
            'action': action
        };

        $.ajax({
            'type': 'POST',
            'url': omnisend_ajax,
            'dataType': 'json',
            'data': jQuery.extend(default_parameters, parameters),
            'success': function(jsonData) {
                if (jsonData === null)
                {
                    return;
                }

                if (!jsonData['errors'])
                {
                    if (typeof(callback) === 'function')
                    {
                        callback(jsonData);
                    }
                }
                else
                {
                    return false;
                }
            },
            'error': function() {
                return false;
            }
        });
    }

    let omnisend_request;
    let omnisend_request_attempt = 0;
    function sendToOmnisend(action, data_array) {
        omnisend_request_attempt++;

        clearTimeout(omnisend_request);
        if (typeof(omnisend) !== 'object')
        {
            if (omnisend_request_attempt < 20) {
                // Wrapped in a function: passing the call itself ran it immediately and handed
                // setTimeout its return value, so the 20 attempts were spent in one go
                // instead of over 20 seconds, and the retry never actually waited.
                omnisend_request = setTimeout(function () {
                    sendToOmnisend(action, data_array);
                }, 1000);
            }
            else {
                omnisend_request_attempt = 0;
            }
            return;
        }

        omnisend_request_attempt = 0;
        if (typeof(data_array) !== "undefined")
        {
            omnisend.push(['track', action, data_array]);
        }
        else
        {
            omnisend.push(['track', action]);
        }
    }
});