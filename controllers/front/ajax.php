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

include_once dirname(__FILE__) . '/../../classes/OmnisendSyncEntity.php';
include_once dirname(__FILE__) . '/../../classes/OmnisendSync.php';

class PrOmnisendAjaxModuleFrontController extends ModuleFrontController
{
    /** @var PrOmnisend */
    public $module;

    /** @var OmnisendTools */
    protected $omnisendApi;

    /** @var OmnisendSync */
    protected $omnisendSync;

    public function __construct()
    {
        parent::__construct();
        $this->omnisendApi = new OmnisendTools();
        $this->omnisendSync = new OmnisendSync((int) Context::getContext()->shop->id);
    }

    /**
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function postProcess()
    {
        parent::postProcess();

        // Check for valid security key. Each shop has its own; earlier versions compared against
        // shop 1, so the back office of every other shop was rejected.
        $key = Configuration::get(
            PrOmnisend::CONF_SYNC_KEY,
            null,
            null,
            (int) $this->context->shop->id
        );
        if (!PrOmnisend::secretMatches($key, Tools::getValue('key'))) {
            http_response_code(403);
            $this->ajaxResult($this->module->l('Invalid security key.'));
        }

        // The back office may live on a different domain than the shop front.
        header('Access-Control-Allow-Origin: *');

        $path = Tools::getValue('endpoint');
        $result = null;

        switch ($path) {
            case OmnisendSyncEntity::CONTACT:
                $result = $this->handleContacts();
                break;
            case OmnisendSyncEntity::SUBSCRIBER:
                $result = $this->handleSubscribers();
                break;
            case OmnisendSyncEntity::PRODUCT:
                $result = $this->handleProducts();
                break;
            case OmnisendSyncEntity::ORDER:
                $result = $this->handleOrders();
                break;
            case OmnisendSyncEntity::CATEGORY:
                $result = $this->handleCategories();
                break;
            case 'finished':
                $result = $this->handleFinish();
                break;
        }

        if (null != $result) {
            $this->ajaxResult($result);
        } else {
            exit;
        }
    }

    protected function ajaxResult($value)
    {
        $this->ajaxDie($value);
    }

    protected function ajaxDie($value = null, $controller = null, $method = null)
    {
        $this->ajaxRender($value, $controller, $method);
        exit;
    }

    protected function ajaxRender($value = null, $controller = null, $method = null)
    {
        if ($controller === null) {
            $controller = get_class($this);
        }

        if ($method === null) {
            $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
            $method = $bt[1]['function'];
        }

        /* @deprecated deprecated since 1.6.1.1 */
        Hook::exec('actionAjaxDieBefore', ['controller' => $controller, 'method' => $method, 'value' => $value]);

        /*
         * @deprecated deprecated since 1.6.1.1
         * use 'actionAjaxDie'.$controller.$method.'Before' instead
         */
        Hook::exec('actionBeforeAjaxDie' . $controller . $method, ['value' => $value]);
        Hook::exec('actionAjaxDie' . $controller . $method . 'Before', ['value' => $value]);
        header('Cache-Control: no-store, no-cache, must-revalidate, post-check=0, pre-check=0');

        echo $value;
    }

    /**
     * @return string
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    protected function handleContacts()
    {
        $result = $this->omnisendSync->syncContacts();

        return json_encode($result);
    }

    /**
     * @return string
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    protected function handleSubscribers()
    {
        $result = $this->omnisendSync->syncSubscribers();

        return json_encode($result);
    }

    /**
     * @return string
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    protected function handleProducts()
    {
        $result = $this->omnisendSync->syncProducts();

        return json_encode($result);
    }

    /**
     * @return string
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    protected function handleOrders()
    {
        $result = $this->omnisendSync->syncOrders();

        return json_encode($result);
    }

    /**
     * @return string
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    protected function handleCategories()
    {
        $result = $this->omnisendSync->syncCategories();

        return json_encode($result);
    }

    /**
     * @return string
     */
    protected function handleFinish()
    {
        $this->module->setSyncing(false);

        return 'ok';
    }
}
