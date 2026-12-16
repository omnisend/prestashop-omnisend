<?php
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
if (!defined('_PS_VERSION_')) {
    exit;
}

class PrOmnisendCronModuleFrontController extends ModuleFrontController
{
    /**
     * Seconds after the call starts in which the catalogue check may start a new page. It keeps a call
     * inside a proxy timeout (Cloudflare closes after 100 s); the next call carries on from there.
     */
    public const RECONCILE_TIME = 50;

    /** @var PrOmnisend */
    public $module;

    public function postProcess()
    {
        $this->checkSecret();
        $startedAt = time();
        $this->processProducts();
        $this->reconcileProducts($startedAt + self::RECONCILE_TIME);
        exit('Done');
    }

    /**
     * @return int the shop this cron run belongs to, taken from the URL it was called on
     */
    protected function getIdShop()
    {
        return (int) $this->context->shop->id;
    }

    protected function processProducts()
    {
        $idShop = $this->getIdShop();

        $cart = new Cart();
        $cart->id_shop = $idShop;
        $cart->id_currency = (int) Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop);
        $cart->id_lang = (int) Configuration::get('PS_LANG_DEFAULT', null, null, $idShop);
        Context::getContext()->cart = $cart;

        $last_job_time = $this->getLastJobTime();
        $this->updateLastJobTime();

        // Only the products of the shop this URL belongs to; the cron has to be called once per shop.
        $products_sql = (new DbQuery())
            ->select('ps.id_product')
            ->from('product_shop', 'ps')
            ->where('ps.id_shop = ' . $idShop)
            ->where('(ps.date_upd >= "' . pSQL($last_job_time) . '" OR ps.date_add >= "' . pSQL($last_job_time) . '")');
        $products = Db::getInstance()->executeS($products_sql);
        $product_ids = array_column($products, 'id_product');
        $omnisend = Module::getInstanceByName('promnisend');
        foreach ($product_ids as $id) {
            $product = new Product($id);
            if (!Validate::isLoadedObject($product)) {
                continue;
            }
            $params = ['product' => $product];
            if ($omnisend instanceof PrOmnisend) {
                $omnisend->hookActionProductSave($params);
            }
        }
    }

    /**
     * Send the products whose payload changed without the product changing - a catalog price rule or a
     * dated specific price started or ended. processProducts() only sees products whose date_upd moved.
     *
     * @param int $deadline unix time after which no new page is started
     */
    protected function reconcileProducts($deadline)
    {
        $sync = new OmnisendSync($this->getIdShop());
        $sync->reconcileProducts($deadline);
    }

    protected function updateLastJobTime()
    {
        Configuration::updateValue(
            PrOmnisend::CONF_LAST_TIMESTAMP,
            date('Y-m-d H:i:s'),
            false,
            null,
            $this->getIdShop()
        );
    }

    protected function getLastJobTime()
    {
        return Configuration::get(PrOmnisend::CONF_LAST_TIMESTAMP, null, null, $this->getIdShop());
    }

    protected function checkSecret()
    {
        $expected_secret = Configuration::get(
            PrOmnisend::CONF_CRON_SECRET,
            null,
            null,
            $this->getIdShop()
        );
        $secret = Tools::getValue('secret');
        $this->assertTrue($expected_secret, 'The update secret is not configured.');
        $this->assertTrue($secret, 'Missing the \'secret\' parameter.');
        $this->assertTrue(
            PrOmnisend::secretMatches($expected_secret, $secret),
            'Invalid \'secret\' parameter.'
        );
    }

    protected function assertTrue($condition, $error)
    {
        if (!$condition) {
            exit($error);
        }
    }
}
