# Omnisend for PrestaShop

[Omnisend](https://www.omnisend.com/) integration module for PrestaShop that connects your store to the Omnisend marketing automation platform.

## Module features

- Store connection to Omnisend [features](https://www.omnisend.com/features/)
- Contact synchronization (subscribers, unsubscribe sync)
- Customer event tracking (cart, order and other e-commerce events)
- Omnisend tracking snippet injection into the storefront

## Compatibility

- PrestaShop 1.6.0.9 – 9.x
- Module version: 2.3.10

## Installation

1. Copy the module contents into a `promnisend` folder inside your PrestaShop `modules` directory (or install the zipped module via the back office).
2. In the PrestaShop back office, go to **Modules > Module Manager**, find "Omnisend integration" and click **Install**.
3. Open the module configuration page and connect your store with your Omnisend API key.

## Cron

The module exposes a cron endpoint (`controllers/front/cron.php`) used for periodic synchronization tasks. Configure a cron job on your server to call it with the secure token shown in the module configuration page.

## License

Academic Free License 3.0 — see [LICENSE.md](LICENSE.md).
