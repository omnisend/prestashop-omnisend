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

function OmnisendProduct(data) {
    this.productId = data.productID;
    this.currency = data.currency;
    this.variants = data.variants;
    this.images = data.images;
    this.title = data.title;
    this.description = data.description;
    this.vendor = data.vendor;
    this.tags = data.tags;
}

OmnisendProduct.prototype.onSelectedVariant = function (idProductAttribute) {
    var variant = this.variants[idProductAttribute];

    if (!variant) {
        console.error(`Missing data for product variant id: ${idProductAttribute}`);
        return;
    }

    if (!window.omnisend) {
        console.error(`Omnisend API is not initialized.`);
        return;
    }

    // The variant's imageID is a key into this.images, and it is not always in there: a
    // variant with no image of its own is sent as an empty id. Reading .url off the missing
    // entry threw before the event below was ever pushed, so no $productViewed reached
    // Omnisend for those products.
    var image = this.images[variant.imageID];

    var productData = {
        $productID: this.productId,
        $variantID: String(idProductAttribute),
        $currency: this.currency,
        $tags: this.tags,
        $price: variant.price,
        $oldPrice: variant.oldPrice,
        $title: this.title,
        $description: this.description,
        $imageUrl: image ? image.url : '',
        $productUrl: variant.productUrl,
        $vendor: this.vendor,
    };

    window.omnisend = window.omnisend || [];
    omnisend.push(["track", "$productViewed", productData]);
};