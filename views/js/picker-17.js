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
    const omnisendProduct = new OmnisendProduct(omnisendProductData);
    setInitialPickerData();

    $(document).on('change', '.product-variants [data-product-attribute]', function (event) {
        onPickerChange(event);
    });

    function setInitialPickerData() {
        var query = $('#add-to-cart-or-refresh').serialize() + '&ajax=1&action=productrefresh';
        var actionURL = $('#add-to-cart-or-refresh').attr('action');
        setPickerData(query, actionURL);
    }

    function onPickerChange(event) {
        var query = $(event.target.form).serialize() + '&ajax=1&action=productrefresh';
        var actionURL = $(event.target.form).attr('action');
        setPickerData(query, actionURL);
    }

    function setPickerData(query, actionURL) {
        $.post(actionURL, query, null, 'json').then(function (resp) {
            var productUrl = resp.productUrl;
            $.post(productUrl, {ajax: '1', action: 'refresh'}, null, 'json').then(function (resp) {
                var idProductAttribute = resp.id_product_attribute;
                omnisendProduct.onSelectedVariant(idProductAttribute)
            });
        });
    }
});

