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
    var omnisendAttributeId;

    if (omnisendProduct.variants.length === 1) {
        omnisendProduct.onSelectedVariant(0);
    }

    $(document).on('change', '#idCombination'.value, function () {
        var attributeId = $('#idCombination').val();
        if (omnisendAttributeId !== attributeId) {
            omnisendAttributeId = attributeId;
            omnisendProduct.onSelectedVariant(omnisendAttributeId);
        }
    });
});