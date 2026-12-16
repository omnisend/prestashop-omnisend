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

require_once dirname(__FILE__) . '/classes/OmnisendKey.php';
require_once dirname(__FILE__) . '/classes/OmnisendSyncEntity.php';
require_once dirname(__FILE__) . '/classes/OmnisendSync.php';
require_once dirname(__FILE__) . '/classes/OmnisendTools.php';
require_once dirname(__FILE__) . '/classes/OmnisendKeyStatus.php';
require_once dirname(__FILE__) . '/classes/OmnisendKeyPermissions.php';
require_once dirname(__FILE__) . '/classes/OmnisendUnsubscribeSync.php';

class PrOmnisend extends Module
{
    /**
     * The configuration key for API keys. Only used for form handling.
     * Configuration value is expected to be an array (<id_lang>: int => <api_key>: string).
     */
    public const CONF_API_KEY = 'PR_OMNISEND_API_KEY';

    /**
     * The configuration key for API URL.
     * Configuration value is expected to be a string.
     */
    public const CONF_API_URL = 'PR_OMNISEND_API_URL';

    /**
     * Tells the system that data synchronization is being performed.
     */
    public const CONF_SYNCING = 'PR_OMNISEND_SYNCING';

    /**
     * Configuration property for the verification security key.
     */
    public const CONF_SYNC_KEY = 'PR_OMNISEND_SYNC_KEY';

    /**
     * Configuration property to keep track of how key configuration is handled.
     * TRUE when each language should have a key, FALSE when each language should be handled with the same key.
     */
    public const CONF_KEY_LANG_AWARE = 'PR_OMNISEND_KEY_LANG_AWARE';

    /**
     * Configuration property for enabling sync to new products.
     */
    public const CONF_PRODUCT_SYNC_DEFAULT = 'PR_OMNISEND_PRODUCT_SYNC_DEFAULT';

    /**
     * Configuration property for disabling sync to non subscribed customers.
     */
    public const CONF_CUSTOMER_SYNC_DEFAULT = 'PR_OMNISEND_CUSTOMER_SYNC_DEFAULT';

    /**
     * Configuration property for the tag applied to contacts created on registration.
     */
    public const CONF_TAG_REGISTRATION = 'PR_OMNISEND_TAG_REGISTRATION';

    /**
     * Configuration property for the tag applied to newsletter subscribers.
     */
    public const CONF_TAG_NEWSLETTER = 'PR_OMNISEND_NEWSLETTER';

    /**
     * Configuration property for cron secret.
     */
    public const CONF_CRON_SECRET = 'PR_OMNISEND_CRON_SECRET';

    /**
     * Configuration property for cron secret.
     */
    public const CONF_LAST_TIMESTAMP = 'PR_OMNISEND_LAST_TIMESTAMP';

    /**
     * CRON ACTIONS.
     */
    public const CRON_UNHOOK_PRODUCT_ACTION = 'unhook_products';
    public const CRON_HOOK_PRODUCT_ACTION = 'hook_products';

    /**
     * The Omnisend API wrapper.
     *
     * @var OmnisendTools
     */
    protected $omnisendApi;

    protected $omnisendSync;

    /**
     * @var bool helper variable to check if Customer update enabled newsletters
     */
    protected $checkNewsletterEnabled = false;

    public function __construct()
    {
        $this->name = 'promnisend';
        $this->tab = 'advertising_marketing';
        $this->version = '2.3.10';
        $this->author = 'Omnisend';
        $this->need_instance = 0;
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Omnisend integration');
        $this->description = $this->l('Omnisend e-commerce solution for PrestaShop');
        $this->confirmUninstall = $this->l('Are you sure you want to uninstall?');
        $this->ps_versions_compliancy = ['min' => '1.6.0.9', 'max' => '9.9.9'];
        $this->module_key = 'f9b5ac14df30147772e0ca42f55e4ba8';

        $this->omnisendApi = new OmnisendTools();
        $this->omnisendSync = new OmnisendSync();
    }

    /**
     * Installs the module.
     *
     * @return bool true if successfully installed, false otherwise
     *
     * @throws PrestaShopException on failure
     */
    public function install()
    {
        $this->installConfiguration();

        return $this->installDb()
            && parent::install()
            && $this->addTab('AdminOmnisendConfiguration', 'CONFIGURE', 'Omnisend', true, 'trending_up')
            && $this->registerHook([
                'displayHeader',
                'actionObjectCustomerAddAfter',
                'actionObjectCustomerUpdateBefore',
                'actionObjectCustomerUpdateAfter',
                'actionProductSave',
                'actionProductDelete',
                'actionValidateOrder',
                'actionOrderStatusPostUpdate',
                'actionOrderEdited',
                'actionAuthentication',
                'actionFrontControllerSetMedia',
                'displayBackOfficeHeader',
                'displayBackOfficeFooter',
                'actionCartSave',
                'actionCategoryAdd',
                'actionCategoryDelete',
                'actionCategoryUpdate',
                'actionCustomerLogoutAfter',
                'displayAdminProductsExtra',
                'actionObjectProductAddAfter',
                'actionNewsletterRegistrationAfter',
            ]);
    }

    /**
     * Write the default configuration.
     *
     * Global rows act as the fallback for shops created after installation; every shop that already
     * exists also gets its own row, so that saving the module settings in one shop context can never
     * change what another shop reads. Per-shop secrets are generated lazily by getSyncKey() and
     * getCronSecret(), which also covers shops added later.
     *
     * @return bool
     *
     * @throws PrestaShopException
     */
    protected function installConfiguration()
    {
        $defaults = [
            self::CONF_SYNCING => false,
            self::CONF_API_URL => 'https://api.omnisend.com/v3/',
            self::CONF_PRODUCT_SYNC_DEFAULT => true,
            self::CONF_CUSTOMER_SYNC_DEFAULT => false,
            self::CONF_TAG_REGISTRATION => '',
            self::CONF_TAG_NEWSLETTER => '',
            self::CONF_KEY_LANG_AWARE => false,
        ];

        foreach ($defaults as $name => $value) {
            Configuration::updateGlobalValue($name, $value);
        }

        Configuration::updateGlobalValue(self::CONF_LAST_TIMESTAMP, date('Y-m-d H:i:s'));

        foreach (self::getAllShopIds() as $idShop) {
            foreach ($defaults as $name => $value) {
                Configuration::updateValue($name, $value, false, null, $idShop);
            }

            Configuration::updateValue(self::CONF_LAST_TIMESTAMP, date('Y-m-d H:i:s'), false, null, $idShop);

            // Force generation of the per-shop secrets.
            self::getSyncKey($idShop);
            self::getCronSecret($idShop);
        }

        return true;
    }

    /**
     * Every shop ID known to the installation, including inactive shops.
     *
     * @return int[]
     */
    public static function getAllShopIds()
    {
        if (!Shop::isFeatureActive()) {
            return [(int) Configuration::get('PS_SHOP_DEFAULT')];
        }

        return array_map('intval', Shop::getShops(false, null, true));
    }

    /**
     * The synchronization key of a single shop, generated and persisted on first use.
     *
     * @param int|null $idShop
     *
     * @return string
     *
     * @throws PrestaShopException
     */
    public static function getSyncKey($idShop = null)
    {
        return self::getOwnSecret(self::CONF_SYNC_KEY, $idShop, Tools::passwdGen(32));
    }

    /**
     * The cron secret of a single shop, generated and persisted on first use.
     *
     * @param int|null $idShop
     *
     * @return string
     *
     * @throws PrestaShopException
     */
    public static function getCronSecret($idShop = null)
    {
        $idShop = (int) ($idShop ?: Context::getContext()->shop->id);

        return self::getOwnSecret(self::CONF_CRON_SECRET, $idShop, self::buildSecretKey($idShop));
    }

    /**
     * Read a secret that has to belong to one single shop, materialising it on first use.
     *
     * A value inherited from the shop group or the global row is adopted as the shop's own, so that
     * URLs already handed out keep working; a shop that inherits nothing gets a fresh secret.
     *
     * @param string $name
     * @param int|null $idShop
     * @param string $fallback used only when the shop inherits no value at all
     *
     * @return string
     *
     * @throws PrestaShopException
     */
    protected static function getOwnSecret($name, $idShop, $fallback)
    {
        $idShop = (int) ($idShop ?: Context::getContext()->shop->id);

        // get() also initialises the configuration cache that hasKey() reads, so it must come first:
        // hasKey() on a cold cache reports false and would hand out a new secret every time.
        $inherited = Configuration::get($name, null, null, $idShop);

        if (Configuration::hasKey($name, null, null, $idShop)) {
            return (string) $inherited;
        }

        $value = $inherited ?: $fallback;
        Configuration::updateValue($name, $value, false, null, $idShop);

        return (string) $value;
    }

    /**
     * Compare two secrets without leaking their contents through timing.
     *
     * @param string $expected
     * @param string $provided
     *
     * @return bool
     */
    public static function secretMatches($expected, $provided)
    {
        $expected = (string) $expected;
        $provided = (string) $provided;

        if ('' === $expected) {
            return false;
        }

        if (function_exists('hash_equals')) {
            return hash_equals($expected, $provided);
        }

        // PHP < 5.6 fallback: constant-time comparison over a fixed-length digest.
        return md5($expected) === md5($provided) && Tools::strlen($expected) === Tools::strlen($provided);
    }

    protected function installDb()
    {
        if (!file_exists(dirname(__FILE__) . '/install.sql')) {
            return false;
        } elseif (!$sql = Tools::file_get_contents(dirname(__FILE__) . '/install.sql')) {
            return false;
        }

        $sql = str_replace('PREFIX_', _DB_PREFIX_, $sql);
        $sql = str_replace('MYSQL_ENGINE', _MYSQL_ENGINE_, $sql);
        $sql = preg_split("/;\s*[\r\n]+/", $sql);

        foreach ($sql as $query) {
            if (Tools::strlen($query) <= 3) {
                continue;
            }
            if (!Db::getInstance()->Execute(trim($query))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Uninstalls the module.
     *
     * @return bool true if successfully uninstalled, false otherwise
     */
    public function uninstall()
    {
        return $this->uninstallDb()
            && $this->uninstallConfiguration()
            && $this->removeTab('AdminOmnisendConfiguration')
            && parent::uninstall();
    }

    protected function uninstallDb()
    {
        $tableNames = [
            OmnisendDb::KEY_TABLE,
            OmnisendDb::SYNC_STATUS_TABLE,
            'pr_omnisend_product',
        ];
        foreach ($tableNames as $tableName) {
            Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . bqSQL($tableName) . '`');
        }

        return true;
    }

    /**
     * Remove every configuration row owned by this module, in all shop contexts.
     *
     * @return bool
     */
    protected function uninstallConfiguration()
    {
        $names = [
            self::CONF_API_URL,
            self::CONF_SYNCING,
            self::CONF_SYNC_KEY,
            self::CONF_KEY_LANG_AWARE,
            self::CONF_PRODUCT_SYNC_DEFAULT,
            self::CONF_CUSTOMER_SYNC_DEFAULT,
            self::CONF_TAG_REGISTRATION,
            self::CONF_TAG_NEWSLETTER,
            self::CONF_CRON_SECRET,
            self::CONF_LAST_TIMESTAMP,
            OmnisendSync::CONF_SYNC_PAGE,
            OmnisendSync::CONF_RECONCILE_CURSOR,
        ];

        $result = true;
        foreach ($names as $name) {
            $result = Configuration::deleteByName($name) && $result;
        }

        return $result;
    }

    /**
     * When syncing data with Omnisend, we want to run a script on the browser.
     */
    public function hookDisplayBackOfficeFooter()
    {
        $idShop = (int) $this->context->shop->id;

        if (Tools::getValue('configure') == $this->name && $this->isSyncing($idShop)) {
            $key = self::getSyncKey($idShop);
            $baseUrl = $this->context->link->getBaseLink($idShop, true);
            $ajaxLink = $baseUrl . 'module/promnisend/ajax?ajax=1&key=' . urlencode($key);
            $this->context->smarty->assign('omnisend_sync_endpoint', $ajaxLink);
            $tpl_path = $this->local_path . 'views/templates/admin/footer.tpl';

            return $this->context->smarty->fetch($tpl_path);
        }
    }

    /**
     * @param int|null $idShop
     *
     * @return bool
     */
    public function isSyncing($idShop = null)
    {
        $idShop = (int) ($idShop ?: $this->context->shop->id);

        return (bool) Configuration::get(self::CONF_SYNCING, null, null, $idShop);
    }

    /**
     * Adds Omnisend product picker script to the product page.
     */
    public function hookActionFrontControllerSetMedia($params)
    {
        // Only on product page
        if ('product' === $this->context->controller->php_self) {
            if (method_exists($this->context->controller, 'registerJavascript')) {
                $this->context->controller->registerJavascript(
                    'omnisend-commons',
                    'modules/' . $this->name . '/views/js/commons.js',
                    ['priority' => 1000, 'attribute' => 'async']
                );
                $this->context->controller->registerJavascript(
                    'omnisend-picker',
                    'modules/' . $this->name . '/views/js/picker-17.js',
                    ['priority' => 1000, 'attribute' => 'async']
                );
            } else {
                $this->context->controller->addJS('modules/' . $this->name . '/views/js/commons.js');
                $this->context->controller->addJS('modules/' . $this->name . '/views/js/picker-16.js');
            }
        }

        if (method_exists($this->context->controller, 'registerJavascript')) {
            $this->context->controller->registerJavascript(
                'omnisend-events',
                'modules/' . $this->name . '/views/js/events.js',
                ['priority' => 1000, 'attribute' => 'async']
            );
        } else {
            $this->context->controller->addJS('modules/' . $this->name . '/views/js/events.js');
        }
    }

    /**
     * When a customer is created, send their data to Omnisend.
     *
     * @throws PrestaShopDatabaseException
     */
    public function hookActionObjectCustomerAddAfter($params)
    {
        $entity = OmnisendSyncEntity::CONTACT;

        /** @var Customer|null $customer */
        $customer = isset($params['object']) ? $params['object'] : null;

        if (!Validate::isLoadedObject($customer)) {
            return;
        }

        $dontSyncNonSubscribed = $this->shouldCustomerSyncByDefault((int) $customer->id_shop);
        $contactArray = $this->omnisendApi->formatContactArray($customer);
        if ($dontSyncNonSubscribed && 'nonSubscribed' == $contactArray['status']) {
            return;
        }

        // If the user opted-in to receive newsletters, send welcome message.
        if ($customer->newsletter) {
            $contactArray['sendWelcomeEmail'] = true;
        }

        $data = json_encode($contactArray);
        $apiKey = OmnisendKey::getApiKey($customer->id_lang, $customer->id_shop);

        if (!$apiKey) {
            return;
        }

        $result = json_decode($this->omnisendApi->callApi($apiKey->key, 'POST', $entity, $data));
        OmnisendDb::persistSync($entity, $customer->id, !$result->isError, $customer->id_lang, $customer->id_shop);
    }

    /**
     * Adds a script to the back-office.
     */
    public function hookDisplayBackOfficeHeader()
    {
        if (method_exists($this->context->controller, 'registerJavascript')) {
            $this->context->controller->registerJavascript(
                'omnisend-ajax',
                _PS_ROOT_DIR_ . 'modules/' . $this->name . '/views/js/initial.js',
                [
                    'priority' => 1000,
                    'attribute' => 'async',
                ]
            );
        } else {
            $this->context->controller->addJS(_PS_ROOT_DIR_ . 'modules/' . $this->name . '/views/js/initial.js');
        }
    }

    /**
     * Before customer object gets updated, check if newsletters are disabled.
     *
     * @throws PrestaShopDatabaseException
     */
    public function hookActionObjectCustomerUpdateBefore($params)
    {
        /** @var Customer $customer */
        $customer = $params['object'];
        if ($customer->newsletter) {
            $this->checkNewsletterEnabled = true;
        }
    }

    /**
     * When a customer is updated, send their data to Omnisend.
     *
     * @throws PrestaShopDatabaseException
     */
    public function hookActionObjectCustomerUpdateAfter($params)
    {
        // The newsletter form is handled by hookActionNewsletterRegistrationAfter, do not push twice.
        if (Tools::isSubmit('submitNewsletter')) {
            return;
        }

        $entity = OmnisendSyncEntity::CONTACT;

        /** @var Customer|null $customer */
        $customer = isset($params['object']) ? $params['object'] : null;

        if (!Validate::isLoadedObject($customer)) {
            return;
        }

        $dontSyncNonSubscribed = $this->shouldCustomerSyncByDefault((int) $customer->id_shop);
        $contactArray = $this->omnisendApi->formatContactArray($customer);
        if ($dontSyncNonSubscribed && 'nonSubscribed' == $contactArray['status']) {
            return;
        }

        // If the user opted-in to receive newsletters, send welcome message.
        if ($this->checkNewsletterEnabled && $customer->newsletter) {
            $contactArray['sendWelcomeEmail'] = true;
        }

        $data = json_encode($contactArray);
        $apiKey = OmnisendKey::getApiKey($customer->id_lang, $customer->id_shop);

        if (!$apiKey) {
            return;
        }

        $result = json_decode($this->omnisendApi->callApi($apiKey->key, 'POST', $entity, $data));
        OmnisendDb::persistSync($entity, $customer->id, !$result->isError, $customer->id_lang, $customer->id_shop);
    }

    /**
     * When a customer logs in, save their Omnisend contact ID to the browser cookies.
     */
    public function hookActionAuthentication($params)
    {
        $customer = isset($params['customer']) ? $params['customer'] : null;

        // The hook does not always carry a loaded customer, but the cart that comes with it still
        // knows who just logged in. Resolve that first: earlier versions gave up before reaching
        // the fallback whenever the subscription check was switched on.
        if (!Validate::isLoadedObject($customer) && !empty($params['cart']->id_customer)) {
            $customer = new Customer((int) $params['cart']->id_customer);
        }

        if (!Validate::isLoadedObject($customer) || null === $customer->email) {
            return;
        }

        if ($this->shouldCustomerSyncByDefault((int) $customer->id_shop)
            && 'nonSubscribed' === $this->omnisendApi->formatContactArray($customer)['status']
        ) {
            return;
        }

        $apiKey = OmnisendKey::getApiKey($customer->id_lang, $customer->id_shop);

        if (!$apiKey) {
            return;
        }

        $path = 'contacts?email=' . urlencode($customer->email);
        $result = json_decode($this->omnisendApi->callApi($apiKey->key, 'GET', $path));

        if (isset($result->response->contacts[0])) {
            $contactId = $result->response->contacts[0]->contactID;
            $this->omnisendApi->setContactCookie($contactId);
        }
    }

    /**
     * When a customer logs out, remove the Omnisend cookie.
     */
    public function hookActionCustomerLogoutAfter($params)
    {
        $this->omnisendApi->resetCookies();
    }

    public function hookDisplayHeader($params)
    {
        $this->omnisendApi->setCookies();
        $this->omnisendApi->restoreCart();

        if ('product' === $this->context->controller->php_self) {
            $id_product = Tools::getValue('id_product');
            if ($id_product) {
                $product = new Product($id_product);
                if (Validate::isLoadedObject($product)) {
                    $data = $this->omnisendApi->formatProductArray($product, true);
                    Media::addJsDef(['omnisendProductData' => $data]);
                }
            }
        }

        Media::addJsDef([
            'omnisend_ajax' => $this->context->link->getModuleLink('promnisend', 'events'),
        ]);

        $accountId = OmnisendKey::getAccountId(false, (int) $this->context->shop->id);
        if ($accountId) {
            $this->context->smarty->assign('omnisend_account_id', $accountId);
            $tpl_path = $this->local_path . 'views/templates/hooks/omnisend-front.tpl';

            return $this->context->smarty->fetch($tpl_path);
        }
    }

    public function hookActionNewsletterRegistrationAfter($params)
    {
        // ps_emailsubscription fires this hook for unsubscriptions too (action "1"); only a subscription
        // (action "0", or no action from callers that do not pass one) may reach Omnisend as subscribed.
        if (isset($params['action']) && (string) $params['action'] !== '0') {
            return;
        }

        $email = !empty($params['email']) ? $params['email'] : Tools::getValue('email');

        if (!$email && Validate::isLoadedObject($this->context->customer)) {
            $email = $this->context->customer->email;
        }

        if (!Validate::isEmail($email)) {
            return;
        }

        // A logged-in customer subscribing with their own address is a customer update, not a guest
        // subscription: flag the account and push the contact with its name.
        if (Validate::isLoadedObject($this->context->customer) && (int) $this->context->customer->id) {
            $customer = new Customer((int) $this->context->customer->id);

            if (Validate::isLoadedObject($customer)
                && Tools::strtolower($customer->email) === Tools::strtolower($email)
            ) {
                $customer->newsletter = true;
                $customer->newsletter_date_add = date('Y-m-d H:i:s');
                $customer->update();

                $this->syncNewsletterEmailToOmnisend(
                    $customer->email,
                    (int) $customer->id_lang,
                    (int) $customer->id_shop,
                    $customer
                );

                return;
            }
        }

        if (!empty($params['error'])) {
            return;
        }

        $idShop = (int) $this->context->shop->id;

        // Only a confirmed subscriber is pushed, so a shop using newsletter verification does not send
        // unconfirmed addresses to Omnisend.
        $subscriber = $this->getConfirmedNewsletterSubscriber($email, $idShop);

        if (!$subscriber) {
            return;
        }

        $this->syncNewsletterEmailToOmnisend(
            $email,
            $subscriber['id_lang'] ?: (int) $this->context->language->id,
            $idShop,
            $subscriber['customer']
        );
    }

    /**
     * Find the confirmed newsletter subscriber behind an email address in a shop.
     *
     * ps_emailsubscription keeps two kinds of subscribers: guests (an emailsubscription row, active = 1 once
     * confirmed) and existing customers (customer.newsletter = 1, set with a raw UPDATE, so there is no
     * emailsubscription row and no customer object hook). The second kind is what a customer who is not
     * logged in gets when they subscribe with their account address in the footer form.
     *
     * @param string $email
     * @param int $idShop
     *
     * @return array|null ['id_lang' => int (0 = current language), 'customer' => Customer|null], null if there is
     *                    no confirmed subscriber
     */
    protected function getConfirmedNewsletterSubscriber($email, $idShop)
    {
        // emailsubscription.id_lang only exists since ps_emailsubscription 2.6, so a guest takes the current language.
        $isGuestSubscriber = (bool) Db::getInstance()->getValue(
            (new DbQuery())
                ->select('active')
                ->from('emailsubscription')
                ->where('email = "' . pSQL($email) . '"')
                ->where('id_shop = ' . (int) $idShop)
                ->where('active = 1')
        );

        if ($isGuestSubscriber) {
            return ['id_lang' => 0, 'customer' => null];
        }

        // ps_emailsubscription subscribes every customer row with this address (guest accounts included),
        // so only deleted customers are left out; the newest account gives the name and language.
        $idCustomer = (int) Db::getInstance()->getValue(
            (new DbQuery())
                ->select('id_customer')
                ->from('customer')
                ->where('email = "' . pSQL($email) . '"')
                ->where('id_shop = ' . (int) $idShop)
                ->where('newsletter = 1')
                ->where('deleted = 0')
                ->orderBy('id_customer DESC')
        );

        if (!$idCustomer) {
            return null;
        }

        $customer = new Customer($idCustomer);

        if (!Validate::isLoadedObject($customer)) {
            return null;
        }

        return ['id_lang' => (int) $customer->id_lang, 'customer' => $customer];
    }

    /**
     * Push a newsletter subscriber to Omnisend, updating the contact when it already exists.
     *
     * @param string $email
     * @param int $idLang
     * @param int|null $idShop
     * @param Customer|null $customer
     *
     * @return bool
     *
     * @throws PrestaShopDatabaseException
     */
    protected function syncNewsletterEmailToOmnisend($email, $idLang, $idShop = null, ?Customer $customer = null)
    {
        if (!Validate::isEmail($email)) {
            return false;
        }

        $idShop = (int) ($idShop ?: $this->context->shop->id);
        $apiKey = OmnisendKey::getApiKey((int) $idLang, $idShop);

        if (!$apiKey) {
            return false;
        }

        $payload = [
            'email' => $email,
            'statusDate' => (new DateTime())->format('c'),
            'status' => 'subscribed',
            'sendWelcomeEmail' => true,
            'tags' => array_filter([Configuration::get(self::CONF_TAG_NEWSLETTER, null, null, $idShop)]),
        ];

        if ($customer && Validate::isLoadedObject($customer)) {
            $payload['firstName'] = $customer->firstname;
            $payload['lastName'] = $customer->lastname;
        }

        $getResponse = json_decode($this->omnisendApi->callApi(
            $apiKey->key,
            'GET',
            'contacts?email=' . urlencode($email)
        ));

        $contactId = isset($getResponse->response->contacts[0]->contactID)
            ? $getResponse->response->contacts[0]->contactID
            : null;

        if ($contactId) {
            $apiResponse = $this->omnisendApi->callApi(
                $apiKey->key,
                'PATCH',
                OmnisendSyncEntity::CONTACT . '/' . $contactId,
                json_encode($payload)
            );
        } else {
            $apiResponse = $this->omnisendApi->callApi(
                $apiKey->key,
                'POST',
                OmnisendSyncEntity::CONTACT,
                json_encode($payload)
            );
        }

        $result = json_decode($apiResponse);
        $success = isset($result->isError) ? !$result->isError : false;

        OmnisendDb::persistSync(
            OmnisendSyncEntity::SUBSCRIBER,
            $email,
            $success,
            (int) $idLang,
            $idShop
        );

        return $success;
    }

    /**
     * When a cart is saved, send its data to Omnisend.
     *
     * @throws PrestaShopDatabaseException
     */
    public function hookActionCartSave($params)
    {
        if (!Validate::isLoadedObject($this->context->currency)) {
            return;
        }

        $dontSyncNonSubscribed = $this->shouldCustomerSyncByDefault(
            isset($params['cart']->id_shop) ? (int) $params['cart']->id_shop : null
        );
        $customer = null;

        if (
            isset($params['cart'], $params['cart']->id_customer)
            && (int) $params['cart']->id_customer > 0
        ) {
            $customer = new Customer((int) $params['cart']->id_customer);
        }

        if ($dontSyncNonSubscribed) {
            if (!Validate::isLoadedObject($customer)) {
                return;
            }
            if ('nonSubscribed' === $this->omnisendApi->formatContactArray($customer)['status']) {
                return;
            }
        }

        if (isset($params['cart']->id) && !is_null(Context::getContext()->cart)) {
            /** @var Cart $cart */
            $cart = $params['cart'];

            // Hook::exec injects 'cookie' from the context, so it is absent when the hook runs
            // outside a request - a console script or a cron entry point.
            $cookie = isset($params['cookie']) && is_object($params['cookie'])
                ? $params['cookie']
                : (is_object($this->context->cookie) ? $this->context->cookie : null);

            if (null === $cookie) {
                return;
            }

            // Not the mirrored cookie: on the request the visitor becomes identifiable, the
            // mirror is only written later, in displayHeader.
            $contactId = $this->omnisendApi->resolveContactId();
            $cookieEmail = isset($cookie->email) ? $cookie->email : null;

            if ($cookieEmail || null !== $contactId) {
                $cartEmail = $cookieEmail ?: null;
                $entity = OmnisendSyncEntity::CART;
                $apiKey = OmnisendKey::getApiKey($cart->id_lang, $cart->id_shop);

                if (!$apiKey) {
                    return;
                }

                if (!empty($cart->getProducts())) {
                    $data = json_encode($this->omnisendApi->formatCartArray($cartEmail, $cart));

                    $api_response = $this->omnisendApi->callApi(
                        $apiKey->key,
                        'PUT',
                        $entity . '/' . $params['cart']->id,
                        $data
                    );
                    $result = json_decode($api_response);

                    if ($result->code < 500 && $result->code >= 400) {
                        $api_response = $this->omnisendApi->callApi($apiKey->key, 'POST', $entity, $data);
                        $result = json_decode($api_response);
                    }

                    OmnisendDb::persistSync($entity, $cart->id, !$result->isError, $cart->id_lang, $cart->id_shop);
                } else {
                    OmnisendDb::deleteSync($entity, $cart->id, $cart->id_lang, $cart->id_shop);
                    $this->omnisendApi->callApi($apiKey->key, 'DELETE', $entity . '/' . $cart->id);
                }
            }
        }
    }

    /**
     * When an order is validated, send its data to Omnisend.
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function hookActionValidateOrder($params)
    {
        /** @var Order $order */
        $order = $params['order'];
        $customer = new Customer((int) $order->id_customer);

        // Nothing below works without the customer: the API key is picked by their language and
        // shop, and the payload carries their language. Earlier versions tested this only after
        // both had already been read, and only when the subscription check was switched on.
        if (!Validate::isLoadedObject($customer)) {
            return;
        }
        $apiKey = OmnisendKey::getApiKey($customer->id_lang, $customer->id_shop);

        if (!$apiKey) {
            return;
        }

        if ($this->shouldCustomerSyncByDefault((int) $customer->id_shop)
            && 'nonSubscribed' === $this->omnisendApi->formatContactArray($customer)['status']
        ) {
            return;
        }

        // An order placed by an employee in the back office carries the employee's cookies, not the buyer's
        $api_response = $this->omnisendApi->formatOrderArray(
            $order->getFields(),
            false,
            false,
            $customer->id_lang,
            !defined('_PS_ADMIN_DIR_')
        );
        $data = json_encode($api_response);

        $entity = OmnisendSyncEntity::ORDER;
        $result = json_decode($this->omnisendApi->callApi($apiKey->key, 'POST', $entity, $data));
        OmnisendDb::persistSync($entity, $order->id, !$result->isError, $customer->id_lang, $customer->id_shop);
    }

    /**
     * When order details are edited, update Omnisend about it.
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function hookActionOrderEdited($params)
    {
        /** @var Order $order */
        $order = $params['order'];
        $customer = new Customer((int) $order->id_customer);

        // Nothing below works without the customer: the API key is picked by their language and
        // shop, and the payload carries their language. Earlier versions tested this only after
        // both had already been read, and only when the subscription check was switched on.
        if (!Validate::isLoadedObject($customer)) {
            return;
        }
        $apiKey = OmnisendKey::getApiKey($customer->id_lang, $customer->id_shop);

        if (!$apiKey) {
            return;
        }

        if ($this->shouldCustomerSyncByDefault((int) $customer->id_shop)
            && 'nonSubscribed' === $this->omnisendApi->formatContactArray($customer)['status']
        ) {
            return;
        }

        $api_response = $this->omnisendApi->formatOrderArray(
            $order->getFields(),
            false,
            true,
            $customer->id_lang
        );
        $data = json_encode($api_response);

        $entity = OmnisendSyncEntity::ORDER;
        $result = json_decode($this->omnisendApi->callApi($apiKey->key, 'PUT', $entity . '/' . $order->id, $data));
        OmnisendDb::persistSync($entity, $order->id, !$result->isError, $customer->id_lang, $customer->id_shop);
    }

    /**
     * When a product is saved, send its data to Omnisend.
     *
     * @throws PrestaShopDatabaseException
     */
    public function hookActionProductSave($params)
    {
        /** @var Product|null $product */
        $product = isset($params['product']) ? $params['product'] : null;

        if (isset($params['id_product'])) {
            $product = new Product($params['id_product']);
        }

        if (!Validate::isLoadedObject($product)) {
            return;
        }

        if (Tools::isSubmit('omnisend_disabled')) {
            $this->updateProductSettings($product->id, [
                'disabled' => (int) Tools::getValue('omnisend_disabled'),
            ]);
        }

        $product_settings = $this->getProductSettings($product->id);
        if (!empty($product_settings) && $product_settings['disabled']) {
            return;
        }

        $entity = OmnisendSyncEntity::PRODUCT;

        $sql = (new DbQuery())
            ->select('id_shop')
            ->from('product_shop')
            ->where('id_product=' . (int) $product->id)
            // A product deactivated in one shop must not reach that shop's account, and above all
            // not as available. OmnisendSync::getProducts() has always filtered this way; the hook
            // did not, so a product disabled in one shop kept arriving in its account as in stock.
            ->where('active = 1')
        ;
        $shops = Db::getInstance()->executeS($sql);

        foreach ($shops as $shop) {
            $shopId = (int) $shop['id_shop'];

            foreach (Language::getLanguages(true, $shopId) as $lang) {
                $langId = (int) $lang['id_lang'];
                if (!PrOmnisend::isMultikey($shopId) && $langId != PrOmnisend::getDefaultLanguage($shopId)) {
                    continue;
                }

                if ($this->hasImages($langId, $product->id)) {
                    $apiKey = OmnisendKey::getApiKey($langId, $shopId);

                    if (!$apiKey) {
                        continue;
                    }

                    $payload = self::runInShopContext(
                        $shopId,
                        function () use ($product, $langId, $shopId) {
                            return $this->omnisendApi->formatProductArray($product, false, $langId, $shopId);
                        }
                    );
                    $data = json_encode($payload);

                    $api_response = $this->omnisendApi->callApi(
                        $apiKey->key,
                        'PUT',
                        $entity . '/' . $product->id,
                        $data
                    );
                    $result = json_decode($api_response);

                    if ($result->code < 500 && $result->code >= 400) {
                        $api_response = $this->omnisendApi->callApi($apiKey->key, 'POST', $entity, $data);
                        $result = json_decode($api_response);
                    }

                    // With the payload's hash the cron's catalog check knows this one needs no resend
                    OmnisendDb::persistSync(
                        $entity,
                        $product->id,
                        !$result->isError,
                        $langId,
                        $shopId,
                        $result->isError ? null : [$product->id => OmnisendTools::payloadHash($payload)]
                    );
                }
            }
        }
    }

    public function updateProductSettings($id_product, $settings)
    {
        if ($this->getProductSettings($id_product)) {
            $where = 'id_product=' . (int) $id_product;

            return Db::getInstance()->update('pr_omnisend_product', $settings, $where);
        }
        $default = static::getDefaultProductSettings();
        $settings = array_merge($default, $settings);
        $settings['id_product'] = (int) $id_product;

        return Db::getInstance()->insert('pr_omnisend_product', $settings);
    }

    public function getProductSettings($id_product)
    {
        $query = (new DbQuery())
            ->select('*')
            ->from('pr_omnisend_product')
            ->where('id_product=' . (int) $id_product);

        return Db::getInstance()->getRow($query) ?: null;
    }

    public static function getDefaultProductSettings()
    {
        return [
            'disabled' => !static::shouldSyncByDefault(),
        ];
    }

    /**
     * @param int|null $idShop
     *
     * @return bool
     */
    public static function shouldSyncByDefault($idShop = null)
    {
        $idShop = (int) ($idShop ?: Context::getContext()->shop->id);

        return (bool) Configuration::get(self::CONF_PRODUCT_SYNC_DEFAULT, null, null, $idShop);
    }

    /**
     * @param int|null $idShop
     *
     * @return bool
     */
    public static function shouldCustomerSyncByDefault($idShop = null)
    {
        $idShop = (int) ($idShop ?: Context::getContext()->shop->id);

        return (bool) Configuration::get(self::CONF_CUSTOMER_SYNC_DEFAULT, null, null, $idShop);
    }

    /**
     * Back-ported from PS 1.6.1.23.
     *
     * @return bool
     */
    public function hasImages($id_lang, $id_product, $id_product_attribute = null)
    {
        $attribute_filter = (
            $id_product_attribute ?
            ' AND ai.`id_product_attribute` = ' . (int) $id_product_attribute :
            ''
        );
        $sql = 'SELECT 1
                        FROM `' . _DB_PREFIX_ . 'image` i
                        LEFT JOIN `' . _DB_PREFIX_ . 'image_lang` il ON (i.`id_image` = il.`id_image`)';

        if ($id_product_attribute) {
            $sql .= ' LEFT JOIN `' . _DB_PREFIX_ . 'product_attribute_image` ai ON (i.`id_image` = ai.`id_image`)';
        }

        $sql .= ' WHERE i.`id_product` = ' . (int) $id_product .
            ' AND il.`id_lang` = ' . (int) $id_lang .
            $attribute_filter
        ;

        return (bool) Db::getInstance()->getValue($sql);
    }

    /**
     * When a product is deleted, notify Omnisend about it.
     *
     * @throws PrestaShopDatabaseException
     */
    public function hookActionProductDelete($params)
    {
        $entity = OmnisendSyncEntity::PRODUCT;

        /** @var Product|null $product */
        $product = isset($params['product']) ? $params['product'] : null;

        if (!Validate::isLoadedObject($product)) {
            return;
        }

        $sql = (new DbQuery())
            ->select('id_shop')
            ->from('product_shop')
            ->where('id_product=' . (int) $product->id)
        ;
        $shops = Db::getInstance()->executeS($sql);
        if (empty($shops)) {
            $shops = [['id_shop' => $this->context->shop->id]];
        }

        foreach ($shops as $shop) {
            $shopId = (int) $shop['id_shop'];

            foreach (Language::getLanguages(true, $shopId) as $lang) {
                $langId = (int) $lang['id_lang'];
                $apiKey = OmnisendKey::getApiKey($langId, $shopId);

                if (!$apiKey) {
                    continue;
                }

                $api_response = $this->omnisendApi->callApi(
                    $apiKey->key,
                    'DELETE',
                    $entity . '/' . $product->id
                );
                $result = json_decode($api_response);

                if (204 == $result->code) {
                    OmnisendDb::deleteSync($entity, $product->id, $langId, $shopId);
                }
            }
        }
    }

    /**
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function hookActionCategoryUpdate($params)
    {
        $this->hookActionCategoryAdd($params);
    }

    /**
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function hookActionCategoryAdd($params)
    {
        /** @var Category $cat */
        $cat = $params['category'];

        foreach ($this->getCategoryCombinations($cat->id) as $entry) {
            $lang = $entry['id_lang'];
            $shop = $entry['id_shop'];

            $category = new Category($cat->id, $lang, $shop);
            $apiKey = OmnisendKey::getApiKey($lang, $shop);

            if (!$apiKey || !Validate::isLoadedObject($category)) {
                continue;
            }

            $data = json_encode($this->omnisendApi->formatCategoryArray($category));

            $api_response = $this->omnisendApi->callApi(
                $apiKey->key,
                'PUT',
                OmnisendSyncEntity::CATEGORY . '/' . $category->id,
                $data
            );
            $result = json_decode($api_response);

            if ($result->code < 500 && $result->code >= 400) {
                $result = json_decode($this->omnisendApi->callApi(
                    $apiKey->key,
                    'POST',
                    OmnisendSyncEntity::CATEGORY,
                    $data
                ));
            }

            OmnisendDb::persistSync(
                OmnisendSyncEntity::CATEGORY,
                $category->id,
                !$result->isError,
                $lang,
                $shop
            );
        }
    }

    private function getCategoryCombinations($id, $inverse = false)
    {
        $sql = (new DbQuery())
            ->select('id_shop')
            ->from('category_shop')
            ->where('id_category=' . (int) $id);

        $result = Db::getInstance()->executeS($sql);
        $shops = [];
        foreach ($result as $shop) {
            $shops[] = $shop['id_shop'];
        }

        if ($inverse) {
            $shops = array_diff(Shop::getShops(true, null, true), $shops);
        }

        $result = [];
        foreach ($shops as $shop) {
            $shop = (int) $shop;
            $languages = self::isMultikey($shop)
                ? $this->omnisendApi->getActiveLanguageIds($shop)
                : [self::getDefaultLanguage($shop)];

            foreach ($languages as $lang) {
                $result[] = ['id_lang' => (int) $lang, 'id_shop' => $shop];
            }
        }

        return $result;
    }

    /**
     * @param int|null $idShop
     *
     * @return bool
     */
    public static function isMultikey($idShop = null)
    {
        $idShop = (int) ($idShop ?: Context::getContext()->shop->id);

        return (bool) Configuration::get(self::CONF_KEY_LANG_AWARE, null, null, $idShop);
    }

    public function hookActionCategoryDelete($params)
    {
        $cat = $params['category'];

        foreach ($this->getCategoryCombinations($cat->id, true) as $entry) {
            $lang = $entry['id_lang'];
            $shop = $entry['id_shop'];

            $apiKey = OmnisendKey::getApiKey($lang, $shop);

            if (!$apiKey) {
                continue;
            }

            $api_response = $this->omnisendApi->callApi(
                $apiKey->key,
                'DELETE',
                OmnisendSyncEntity::CATEGORY . '/' . $cat->id
            );
            $result = json_decode($api_response);

            if (204 == $result->code) {
                OmnisendDb::deleteSync(OmnisendSyncEntity::CATEGORY, $cat->id, $lang, $shop);
            }
        }
    }

    public function hookActionObjectProductAddAfter($params)
    {
        if (empty($params['object'])
            || !Validate::isLoadedObject($params['object'])
            || !($params['object'] instanceof Product)
        ) {
            return;
        }

        $product = $params['object'];
        $this->updateProductSettings($product->id, self::getDefaultProductSettings());
    }

    /**
     * When an order status changes, notify Omnisend about it.
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function hookActionOrderStatusPostUpdate($params)
    {
        $order = new Order((int) $params['id_order']);
        $customer = new Customer((int) $order->id_customer);

        // A status can change long after the customer has been removed, and the API key is picked
        // by the customer's language and shop.
        if (!Validate::isLoadedObject($order) || !Validate::isLoadedObject($customer)) {
            return;
        }

        $apiKey = OmnisendKey::getApiKey($customer->id_lang, $customer->id_shop);

        if (!$apiKey) {
            return;
        }

        // The same rule as for creating the order: a contact kept out of Omnisend has no order there
        // to update. Earlier versions patched these orders anyway and got a 404 for every status change.
        if ($this->shouldCustomerSyncByDefault((int) $customer->id_shop)
            && 'nonSubscribed' === $this->omnisendApi->formatContactArray($customer)['status']
        ) {
            return;
        }

        $entity = OmnisendSyncEntity::ORDER;

        // Only an order Omnisend already has can be patched; any other is created with its current status.
        $result = OmnisendDb::isSynced($entity, $order->id, $customer->id_shop)
            ? $this->patchOrderStatus($apiKey->key, $order, $customer)
            : $this->createOrder($apiKey->key, $order, $customer);
        $success = is_object($result) && !$result->isError;

        OmnisendDb::persistSync($entity, $order->id, $success, $customer->id_lang, $customer->id_shop);
    }

    /**
     * Send the order's current status to Omnisend.
     *
     * @param string $apiKey
     * @param Order $order
     * @param Customer $customer
     *
     * @return object the decoded API result
     */
    protected function patchOrderStatus($apiKey, Order $order, Customer $customer)
    {
        $data = json_encode($this->omnisendApi->formatOrderArray(
            $order->getFields(),
            false,
            true,
            $customer->id_lang
        ));

        return json_decode($this->omnisendApi->callApi(
            $apiKey,
            'PATCH',
            OmnisendSyncEntity::ORDER . '/' . $order->id,
            $data
        ));
    }

    /**
     * Create an order Omnisend does not know about yet, falling back to a status update when it
     * turns out to exist after all (sent by an earlier version, or the sync table was emptied).
     *
     * @param string $apiKey
     * @param Order $order
     * @param Customer $customer
     *
     * @return object the decoded API result
     */
    protected function createOrder($apiKey, Order $order, Customer $customer)
    {
        $data = json_encode($this->omnisendApi->formatOrderArray(
            $order->getFields(),
            false,
            false,
            $customer->id_lang,
            !defined('_PS_ADMIN_DIR_')
        ));

        $result = json_decode($this->omnisendApi->callApi($apiKey, 'POST', OmnisendSyncEntity::ORDER, $data));

        if (is_object($result) && $result->isError
            && (409 == $result->code || false !== strpos(OmnisendTools::responseError($result), 'already exists'))
        ) {
            return $this->patchOrderStatus($apiKey, $order, $customer);
        }

        return $result;
    }

    /**
     * Get the configuration screen contents.
     *
     * @return string HTML code for configuration content
     *
     * @throws PrestaShopDatabaseException
     */
    public function getContent()
    {
        // Refuse the "all shops" and "shop group" contexts before anything is written, otherwise the
        // submit handlers below would still have applied their changes.
        if (Shop::isFeatureActive() && Shop::CONTEXT_SHOP != Shop::getContext()) {
            return $this->displayError($this->l('This module can only be configured in a shop context.'));
        }

        $output = '';
        $idShop = (int) $this->context->shop->id;

        if (Tools::isSubmit('lang_aware')) {
            Configuration::updateValue(
                self::CONF_KEY_LANG_AWARE,
                Tools::getValue('lang_aware'),
                false,
                null,
                $idShop
            );
        } elseif (Tools::isSubmit('stopverify')) {
            $this->setSyncing(false);
        } elseif (Tools::isSubmit('hook_action')) {
            $this->setProductHook();
        } elseif (Tools::isSubmit('verify')) {
            $keys = self::isMultikey($idShop)
                ? OmnisendKey::getApiKeys($idShop)
                : array_filter([self::getDefaultLanguage($idShop) => OmnisendKey::getApiKey(null, $idShop)]);

            if (0 == count($keys)) {
                $output .= $this->displayError($this->l('Can not synchronize: No API keys defined.'));
            } elseif (!$this->verifyKeys($keys)) {
                $msg = $this->l('There are configuration errors, can not synchronize data until they are resolved.');
                $output .= $this->renderKeyStatus($keys)
                    . $this->displayError($msg);
            } else {
                $output .= $this->displayConfirmation($this->l('Synchronizing now....'));
                $this->setSyncing(true);
            }
        } elseif (Tools::isSubmit('submitPrOmnisendModule')) {
            $output .= $this->postProcess();
        }

        return $output . $this->renderHeaderBlock() . $this->renderForm();
    }

    /**
     * @param bool $status
     * @param int|null $idShop
     */
    public function setSyncing($status, $idShop = null)
    {
        $idShop = (int) ($idShop ?: $this->context->shop->id);

        Configuration::updateValue(self::CONF_SYNCING, $status, false, null, $idShop);
    }

    /**
     * The language this shop's single API key and single-key synchronization run under.
     *
     * A shop that has no PS_LANG_DEFAULT row of its own inherits the global one, which is not
     * necessarily among the languages that shop actually serves. Left alone, such a shop matches no
     * language at all and stops synchronizing without saying so, so its first enabled language is
     * used instead.
     *
     * @param int|null $idShop
     *
     * @return int
     */
    public static function getDefaultLanguage($idShop = null)
    {
        $idShop = (int) ($idShop ?: Context::getContext()->shop->id);
        $idLang = (int) Configuration::get('PS_LANG_DEFAULT', null, null, $idShop);

        $enabled = array_map('intval', Language::getLanguages(true, $idShop, true));

        if ($enabled && !in_array($idLang, $enabled, true)) {
            sort($enabled);
            $idLang = (int) $enabled[0];
        }

        return $idLang;
    }

    /**
     * Build a payload for one shop with the context moved to that shop, then move it back.
     *
     * A shop id passed to formatProductArray() only reaches the product and image links. The price
     * does not take one: Product::getPriceStatic() reads the shop from Context::getContext()->shop,
     * and that shop is what SpecificPrice, the currency and the default country's VAT resolve
     * against - so a payload built for shop B while the context sits on shop A carries shop A's
     * prices. One hook call pushes a product to every shop that sells it, and the cron calls the
     * hook, so without moving the context each secondary shop's account was filled with the
     * calling shop's prices.
     *
     * @param int $idShop
     * @param callable $callback
     *
     * @return mixed whatever $callback returns
     */
    public static function runInShopContext($idShop, callable $callback)
    {
        $idShop = (int) $idShop;
        $context = Context::getContext();

        $previous = [
            'type' => Shop::getContext(),
            'idShop' => Shop::getContextShopID(),
            'idShopGroup' => Shop::getContextShopGroupID(),
            'shop' => $context->shop,
            'language' => $context->language,
            'currency' => $context->currency,
            'link' => $context->link,
        ];

        try {
            Shop::setContext(Shop::CONTEXT_SHOP, $idShop);
            $context->shop = new Shop($idShop);
            $context->language = new Language(self::getDefaultLanguage($idShop));

            $idCurrency = (int) Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop);
            if ($idCurrency) {
                $context->currency = new Currency($idCurrency);
            }

            // The main domain is resolved once per request and cached, so without dropping it the
            // links would keep the previous shop's domain.
            ShopUrl::resetMainDomainCache();
            $context->link = new Link();

            return $callback();
        } finally {
            self::restoreShopContext($previous);
        }
    }

    /**
     * @param array<string, mixed> $previous snapshot taken by runInShopContext()
     */
    protected static function restoreShopContext(array $previous)
    {
        $context = Context::getContext();

        if (Shop::CONTEXT_SHOP == $previous['type'] && $previous['idShop']) {
            Shop::setContext(Shop::CONTEXT_SHOP, $previous['idShop']);
        } elseif (Shop::CONTEXT_GROUP == $previous['type'] && $previous['idShopGroup']) {
            Shop::setContext(Shop::CONTEXT_GROUP, $previous['idShopGroup']);
        } else {
            Shop::setContext(Shop::CONTEXT_ALL);
        }

        $context->shop = $previous['shop'];
        $context->language = $previous['language'];
        $context->currency = $previous['currency'];
        ShopUrl::resetMainDomainCache();
        $context->link = $previous['link'];
    }

    /**
     * @param $keys OmnisendKey[] The keys to verify
     *
     * @return bool true if all keys were verified successfully
     */
    public function verifyKeys($keys)
    {
        $keyStatus = [];
        $error = false;

        foreach ($keys as $langId => $key) {
            if (is_null($key)) {
                continue;
            }
            $apiKey = $key->key;
            $status = $this->checkOmnisendKeyStatus($apiKey, $langId);

            $error |= $status->isError()
                || OmnisendKeyStatus::UNVERIFIED == $status->getStatusCode();

            $key->setStatus($status);
            $keyStatus[$apiKey] = $status;
        }

        return !$error;
    }

    /**
     * @param $key string
     * @param $idLang integer
     *
     * @return OmnisendKeyStatus
     */
    protected function checkOmnisendKeyStatus($key, $idLang)
    {
        if (empty($key)) {
            return new OmnisendKeyStatus(OmnisendKeyStatus::INVALID);
        }

        // Posting a GET request to check whether the brand is already registered
        $getRequest = json_decode($this->omnisendApi->callApi($key, 'GET', 'accounts'));
        $response = OmnisendTools::responseOf($getRequest);

        if ($response && is_object($getRequest) && 200 == $getRequest->code) {
            if (empty($response->verified)) {
                // Api key is valid, but unverified, try to verify it
                return $this->tryToVerifyKey($key, $idLang);
            }

            // Omnisend reads the module version only from a POST; without this it keeps showing the
            // version the key was first verified with, whatever has been installed since.
            $this->reportVersion($key, $idLang);

            // API key is already verified, everything is in order
            return new OmnisendKeyStatus(
                OmnisendKeyStatus::VERIFIED,
                false,
                isset($response->apiKeyPermissions) ? $response->apiKeyPermissions : false
            );
        }

        // Unexpected response, failed to check
        return new OmnisendKeyStatus(OmnisendKeyStatus::FAILED_TO_CHECK, $this->apiErrorMessage($getRequest));
    }

    /**
     * Turn an API envelope into something the shop owner can act on.
     *
     * Preference order: what Omnisend itself said, then the transport error, then the bare HTTP
     * code. Without this the configuration page reported an empty reason whenever the call never
     * got an answer, which is exactly the case an owner needs named.
     *
     * @param mixed $result the value json_decode() produced from a callApi() return
     *
     * @return string
     */
    protected function apiErrorMessage($result)
    {
        $error = OmnisendTools::responseError($result);
        if ('' !== $error) {
            return $error;
        }

        if (is_object($result) && !empty($result->error)) {
            return (string) $result->error;
        }

        if (is_object($result) && !empty($result->code)) {
            return sprintf($this->l('The Omnisend API answered with HTTP %s.'), (int) $result->code);
        }

        return $this->l('The Omnisend API could not be reached.');
    }

    /**
     * Tell Omnisend which module version this account runs.
     *
     * Omnisend stores the version only from POST accounts (connect) or POST accounts/{accountID}
     * (update); the GET that checks a verified key leaves it untouched.
     *
     * @param string $key the API key
     * @param int $idLang the language the key belongs to
     *
     * @return bool whether Omnisend accepted it
     */
    public function reportVersion($key, $idLang)
    {
        $accountId = OmnisendKey::accountIdOf($key);

        if (!$accountId || !is_object($this->context->link)) {
            return false;
        }

        $data = json_encode([
            'website' => $this->context->link->getPageLink('index', null, (int) $idLang),
            'platform' => 'prestashop',
            'version' => $this->version,
        ]);

        $result = json_decode($this->omnisendApi->callApi($key, 'POST', 'accounts/' . $accountId, $data));

        return is_object($result) && !$result->isError;
    }

    /**
     * Report the module version for every key of every shop, each with its own shop's address.
     *
     * Meant for upgrade scripts: an upgrade changes the version without anyone saving the settings.
     */
    public function reportVersionForAllShops()
    {
        foreach (self::getAllShopIds() as $idShop) {
            self::runInShopContext($idShop, function () use ($idShop) {
                foreach (OmnisendKey::getApiKeys($idShop) as $idLang => $key) {
                    $this->reportVersion($key->key, $idLang);
                }
            });
        }
    }

    /**
     * Verify an Omnisend key.
     *
     * @Deprecated The verification API is not documented and it doesn't seem to work in some cases.
     *
     * @param $key string The key to verify
     * @param $idLang integer The language for this key
     *
     * @return OmnisendKeyStatus
     */
    public function tryToVerifyKey($key, $idLang)
    {
        if (empty($key)) {
            return new OmnisendKeyStatus(OmnisendKeyStatus::INVALID, 'The key can not be empty.');
        }

        $data = json_encode([
            'website' => $this->context->link->getPageLink('index', null, (int) $idLang),
            'platform' => 'prestashop',
            'version' => $this->version,
        ]);

        $postRequest = json_decode($this->omnisendApi->callApi($key, 'POST', 'accounts', $data));
        $response = OmnisendTools::responseOf($postRequest);

        if ($response && is_object($postRequest) && 200 == $postRequest->code) {
            if (empty($response->verified)) {
                $error = OmnisendTools::responseError($postRequest);

                // The key is already verified
                if (false !== strpos($error, 'Account is verified.')) {
                    return new OmnisendKeyStatus(OmnisendKeyStatus::VERIFIED);
                }

                // Could not verify API key
                return new OmnisendKeyStatus(OmnisendKeyStatus::UNVERIFIED, '' === $error ? false : $error);
            }

            // API key is verified, everything is in order
            return new OmnisendKeyStatus(OmnisendKeyStatus::VERIFIED);
        }

        // Unexpected response, failed to check
        return new OmnisendKeyStatus(OmnisendKeyStatus::FAILED_TO_CHECK, $this->apiErrorMessage($postRequest));
    }

    public function renderKeyStatus($keys)
    {
        $output = '';
        foreach ($keys as $lang => $key) {
            $output .= $this->keyMessage($lang, $key->status);
        }

        return $output;
    }

    /**
     * Format a message about key status.
     *
     * @param $langId int The language ID for the key
     * @param $status OmnisendKeyStatus The key status
     *
     * @return string the formatted message
     */
    public function keyMessage($langId, $status)
    {
        if ($langId) {
            $langIso = Tools::strtoupper(Language::getIsoById($langId));
            if ($status->isError()) {
                $template = $this->l('Failed to save API key for %s - %s');
                $error = sprintf($template, $langIso, $status->getMessage());

                return $this->displayError($error);
            } elseif ($status->isWarning()) {
                $template = $this->l('Saved the API key for %s, but %s');
                $error = sprintf($template, $langIso, $status->getMessage());

                return $this->displayWarning($error);
            }
            $template = $this->l('Saved API key for %s - %s');
            $error = sprintf($template, $langIso, $status->getMessage());

            return $this->displayConfirmation($error);
        }
        if ($status->isError()) {
            $error = sprintf($this->l('Failed to save API key - %s'), $status->getMessage());

            return $this->displayError($error);
        } elseif ($status->isWarning()) {
            $error = sprintf($this->l('Saved the API key, but %s'), $status->getMessage());

            return $this->displayWarning($error);
        }
        $error = sprintf($this->l('Saved API key - %s'), $status->getMessage());

        return $this->displayConfirmation($error);
    }

    /**
     * Process user input. Does nothing if not in the shop context.
     *
     * @throws PrestaShopDatabaseException
     */
    protected function postProcess()
    {
        // Don't process changes if we are not in a shop context.
        if (Shop::isFeatureActive() && Shop::CONTEXT_SHOP != Shop::getContext()) {
            return '';
        }

        $idShop = (int) $this->context->shop->id;
        $formValues = $this->getConfigFormValues(true);

        // Settings belong to the shop being configured. Writing them for every shop, as earlier
        // versions did, silently overwrote the other shops' values on every save.
        $shopSettings = [
            self::CONF_API_URL,
            self::CONF_PRODUCT_SYNC_DEFAULT,
            self::CONF_CUSTOMER_SYNC_DEFAULT,
            self::CONF_TAG_REGISTRATION,
            self::CONF_TAG_NEWSLETTER,
        ];

        foreach ($shopSettings as $name) {
            Configuration::updateValue($name, $formValues[$name], false, null, $idShop);
        }

        foreach ($formValues as $key => $value) {
            if (0 === strpos($key, self::CONF_API_KEY) && empty($value)) {
                return $this->displayError($this->l('API keys can not be empty.'));
            }
        }

        if ($this->isMultikey($idShop)) {
            return $this->saveMultipleKeys($formValues);
        }

        return $this->saveSingleKey($formValues);
    }

    /**
     * Get the current values for the form.
     *
     * @param $fromPost boolean Will load values from POST, if available
     *
     * @return array form values
     *
     * @throws PrestaShopDatabaseException
     */
    protected function getConfigFormValues($fromPost = false)
    {
        $idShop = (int) $this->context->shop->id;

        $values = [
            self::CONF_PRODUCT_SYNC_DEFAULT => Tools::isSubmit(self::CONF_PRODUCT_SYNC_DEFAULT)
                ? Tools::getValue(self::CONF_PRODUCT_SYNC_DEFAULT)
                : self::shouldSyncByDefault($idShop),
            self::CONF_KEY_LANG_AWARE => self::isMultikey($idShop),
            self::CONF_API_URL => Tools::isSubmit(self::CONF_API_URL)
                ? Tools::getValue(self::CONF_API_URL)
                : Configuration::get(self::CONF_API_URL, null, null, $idShop),
            self::CONF_CUSTOMER_SYNC_DEFAULT => Tools::isSubmit(self::CONF_CUSTOMER_SYNC_DEFAULT)
                ? Tools::getValue(self::CONF_CUSTOMER_SYNC_DEFAULT)
                : self::shouldCustomerSyncByDefault($idShop),
            self::CONF_TAG_REGISTRATION => Tools::isSubmit(self::CONF_TAG_REGISTRATION)
                ? Tools::getValue(self::CONF_TAG_REGISTRATION)
                : Configuration::get(self::CONF_TAG_REGISTRATION, null, null, $idShop),
            self::CONF_TAG_NEWSLETTER => Tools::isSubmit(self::CONF_TAG_NEWSLETTER)
                ? Tools::getValue(self::CONF_TAG_NEWSLETTER)
                : Configuration::get(self::CONF_TAG_NEWSLETTER, null, null, $idShop),
        ];

        if (self::isMultikey($idShop)) {
            // $values[self::CONF_API_KEY] = [];
            $knownKeys = OmnisendKey::getApiKeys($idShop);
            $languages = Language::getLanguages(true, $idShop);

            // Iterate over languages to populate form fields
            foreach ($languages as $language) {
                $idLang = $language['id_lang'];
                $keyField = self::CONF_API_KEY . '_' . $idLang;

                // Populate from POST if submitted, fallback to configuration otherwise
                $values[$keyField] = $fromPost && Tools::isSubmit($keyField)
                    ? Tools::getValue($keyField)
                    : (isset($knownKeys[$idLang]) ? $knownKeys[$idLang]->key : '');
            }
        } else {
            $currentKey = OmnisendKey::getApiKey(null, $idShop);
            $key = $currentKey ? $currentKey->key : '';
            $values[self::CONF_API_KEY] = Tools::getValue(self::CONF_API_KEY) ?: $key;
        }

        return $values;
    }

    /**
     * @param $formValues array
     *
     * @return string
     *
     * @throws PrestaShopDatabaseException
     */
    public function saveMultipleKeys($formValues)
    {
        // Load in current and provided API keys.
        $idShop = (int) $this->context->shop->id;
        $currentApiKeys = OmnisendKey::getApiKeys($idShop);
        $providedApiKeys = [];
        foreach (Language::getLanguages(true, $idShop) as $lang) {
            $providedApiKeys[$lang['id_lang']] = $formValues[self::CONF_API_KEY . '_' . $lang['id_lang']];
        }

        // Loop over languages and save all API key
        $output = '';
        foreach (Language::getLanguages(true, $idShop) as $lang) {
            $langId = $lang['id_lang'];
            $key = $providedApiKeys[$langId];
            $key = new OmnisendKey(
                $langId,
                $this->context->shop->id,
                $key,
                new OmnisendKeyStatus(OmnisendKeyStatus::UNKNOWN)
            );
            $key->save();
        }

        // Check the status of keys and output the results
        // Checking has to happen after saving keys, because Omnisend will try to visit the website to check if it
        $checkedKeys = $this->checkOmnisendApiKeys($providedApiKeys, $currentApiKeys);

        foreach (Language::getLanguages(true, $idShop) as $lang) {
            $langId = $lang['id_lang'];
            $keyStatus = $checkedKeys[$langId]->status;
            $output .= $this->keyMessage($langId, $keyStatus);
            $key = $providedApiKeys[$langId];

            $key = new OmnisendKey($langId, $this->context->shop->id, $key, $keyStatus);
            $key->save();
        }

        return $output;
    }

    /**
     * @param $newKeys string[]
     * @param $oldKeys OmnisendKey[]
     *
     * @return OmnisendKey[]
     */
    protected function checkOmnisendApiKeys($newKeys, $oldKeys)
    {
        /**
         * @var OmnisendKeyStatus[]
         */
        $keys = $oldKeys;

        // Load in new keys as invalid (unless already valid)
        foreach ($newKeys as $idLang => $key) {
            if (!isset($keys[$idLang]) || $keys[$idLang]->key !== $key) {
                $keys[$idLang] = new OmnisendKey(
                    $idLang,
                    $this->context->shop->id,
                    $key,
                    new OmnisendKeyStatus(OmnisendKeyStatus::UNKNOWN)
                );
            }
        }

        // Check unknown keys' statuses
        foreach ($keys as $idLang => $key) {
            if ($key->status->isError() || $key->status->isWarning()) {
                $key->setStatus($this->checkOmnisendKeyStatus($key->key, $idLang));
            }
        }

        return $keys;
    }

    public function saveSingleKey($formValues)
    {
        $idShop = (int) $this->context->shop->id;
        $keyValue = $formValues[self::CONF_API_KEY];
        $key = new OmnisendKey(
            self::getDefaultLanguage($idShop),
            $idShop,
            $keyValue,
            new OmnisendKeyStatus(OmnisendKeyStatus::UNKNOWN)
        );
        $key->save();
        $status = $this->checkOmnisendKeyStatus($keyValue, self::getDefaultLanguage($idShop));

        return $this->keyMessage(null, $status);
    }

    protected function renderHeaderBlock()
    {
        $this->context->smarty->assign([
            'image' => _MODULE_DIR_ . $this->name . '/logo.png',
            'href' => 'https://www.omnisend.com/',
            'title' => 'Omnisend',
            'lang_aware_field' => self::CONF_KEY_LANG_AWARE,
        ]);

        return $this->context->smarty->fetch($this->local_path . 'views/templates/admin/headerBlock.tpl');
    }

    /**
     * Render the configuration form.
     *
     * @return string the HTML code of the form
     */
    protected function renderForm()
    {
        $helper = new HelperForm();

        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = $this->context->language->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);

        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitPrOmnisendModule';

        $helper->currentIndex = strtok($_SERVER['REQUEST_URI'], '?')
            . '?controller=AdminModules'
            . '&configure=' . $this->name
            . '&tab_module=' . $this->tab
            . '&module_name=' . $this->name;

        /*
        This would be more correct:

        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            .'&configure='.$this->name
            .'&tab_module='.$this->tab
            .'&module_name='.$this->name;

        However, there is a bug in PrestaShop. Note thatL
        1) Shop context is saved in cookies and cookies are stores per-domain.
        2) getAdminLink may generate a link with the domain of the currently selected shop.
        3) Changing back-office context does not change the browser URL.

        It is possible to have a situation where the "shop1.com"
        back-office has the shop2 context, and "shop2.com" has the shop1 context.
        Assume a user is in shop1.com/admin and they have just switched to the shop2 context
        intending to configure the module.
        When they try to save changes, `getAdminLink` generates a URL with "shop2.com" domain,
        because that's the domain of the selected shop.
        The used is then redirected to shop2.com/admin,
        where the context is shop1 and thus the changes are applied to shop1

        Using "strtok($_SERVER["REQUEST_URI"],'?')" preserves the domain, so this can not happen.
        */

        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->tpl_vars = [
            'fields_value' => $this->getConfigFormValues(),
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        ];

        $idShop = (int) $this->context->shop->id;
        $baseUrl = $this->context->link->getBaseLink($idShop, true);
        $product_omnisend_url = $baseUrl . 'module/promnisend/cron?secret=' . urlencode(self::getCronSecret($idShop));

        $this->context->smarty->assign([
            'unhook_products_update' => $this->context->link->getAdminLink('AdminModules', true)
                . '&configure=' . $this->name
                . '&tab_module=' . $this->tab
                . '&module_name=' . $this->name
                . '&hook_action=' . self::CRON_UNHOOK_PRODUCT_ACTION,
            'hook_products_update' => $this->context->link->getAdminLink('AdminModules', true)
                . '&configure=' . $this->name
                . '&tab_module=' . $this->tab
                . '&module_name=' . $this->name
                . '&hook_action=' . self::CRON_HOOK_PRODUCT_ACTION,
            'product_omnisend_url' => $product_omnisend_url,
            'unsubscribed_omnisend_url' => $this->context->link->getModuleLink(
                $this->name,
                'unsubscribed',
                ['secret' => self::getCronSecret($idShop)],
                true,
                null,
                $idShop
            ),
        ]);

        return $helper->generateForm([$this->getConfigForm()]);
    }

    /**
     * Create the structure of your form.
     *
     * @return array the form structure array
     */
    protected function getConfigForm()
    {
        $fields = [];

        $hint = $this->l('If enabled, you can set different API keys for different languages in your store.');
        $fields[] = [
            'type' => 'switch',
            'name' => self::CONF_KEY_LANG_AWARE,
            'label' => $this->l('Multilanguage'),
            'hint' => $hint,
            'values' => [
                [
                    'id' => 'active_on',
                    'value' => 1,
                    'label' => $this->l('Enabled'),
                ],
                [
                    'id' => 'active_off',
                    'value' => 0,
                    'label' => $this->l('Disabled'),
                ],
            ],
        ];

        $idShop = (int) $this->context->shop->id;

        if ($this->isMultikey($idShop)) {
            foreach (Language::getLanguages(true, $idShop) as $lang) {
                $label = sprintf(
                    $this->l('API key for %s'),
                    Tools::strtoupper(Language::getIsoById($lang['id_lang']))
                );

                $fields[] = [
                    'type' => 'text',
                    'name' => self::CONF_API_KEY . '_' . $lang['id_lang'],
                    'label' => $label,
                    'desc' => $this->l('May have different values for every shop.'),
                ];
            }
        } else {
            $fields[] = [
                'type' => 'text',
                'name' => self::CONF_API_KEY,
                'label' => $this->l('API key'),
                'desc' => $this->l('May have different values for every shop.'),
            ];
        }

        $fields[] = [
            'type' => 'text',
            'name' => self::CONF_API_URL,
            'label' => $this->l('API URL'),
            'desc' => $this->l('May have different values for every shop.'),
        ];

        if (!$this->isSyncing($idShop)) {
            $fields[] = [
                'type' => 'button_run',
                'name' => 'button_verify_and_sync',
                'label' => $this->l('Sync data'),
                'action_name' => $this->l('Verify API keys and sync'),
                'link' => $this->context->link->getAdminLink('AdminModules', true)
                    . '&configure=' . $this->name
                    . '&tab_module=' . $this->tab
                    . '&module_name=' . $this->name
                    . '&verify',
            ];
        } else {
            $fields[] = [
                'type' => 'button_run',
                'name' => 'button_verify_and_sync',
                'label' => $this->l('Sync data'),
                'action_name' => $this->l('Stop synchronization'),
                'link' => $this->context->link->getAdminLink('AdminModules', true)
                    . '&configure=' . $this->name
                    . '&tab_module=' . $this->tab
                    . '&module_name=' . $this->name
                    . '&stopverify',
            ];
        }

        $fields[] = [
            'type' => 'switch',
            'name' => self::CONF_PRODUCT_SYNC_DEFAULT,
            'label' => $this->l('Enable sync for new products'),
            'hint' => $this->l('Should new products be synced by default?'),
            'values' => [
                [
                    'id' => 'product_sync_on',
                    'value' => 1,
                    'label' => $this->l('Enabled'),
                ],
                [
                    'id' => 'product_sync_off',
                    'value' => 0,
                    'label' => $this->l('Disabled'),
                ],
            ],
        ];

        $fields[] = [
            'type' => 'switch',
            'name' => self::CONF_CUSTOMER_SYNC_DEFAULT,
            'label' => $this->l('Disable sync for nonSubscribed contacts'),
            'hint' => $this->l('NonSubscribed customers will not be sent and updated in Omnisend'),
            'values' => [
                [
                    'id' => 'customer_sync_on',
                    'value' => 1,
                    'label' => $this->l('Enabled'),
                ],
                [
                    'id' => 'customer_sync_off',
                    'value' => 0,
                    'label' => $this->l('Disabled'),
                ],
            ],
        ];

        $fields[] = [
            'type' => 'text',
            'name' => self::CONF_TAG_REGISTRATION,
            'label' => $this->l('Tag for registration'),
            'desc' => $this->l('May have different values for every shop.'),
        ];

        $fields[] = [
            'type' => 'text',
            'name' => self::CONF_TAG_NEWSLETTER,
            'label' => $this->l('Tag for newsletter'),
            'desc' => $this->l('May have different values for every shop.'),
        ];

        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('Settings'),
                    'icon' => 'icon-cogs',
                ],
                'input' => $fields,
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ];
    }

    public function hookDisplayAdminProductsExtra($params)
    {
        $id_product = Tools::getValue('id_product');

        if (!empty($params['id_product'])) {
            $id_product = (int) $params['id_product'];
        }

        if ($id_product) {
            $product_settings = $this->getProductSettings($id_product);
        } else {
            $product_settings = static::getDefaultProductSettings();
        }

        $this->context->smarty->assign('omnisend_product', $product_settings);

        return $this->display($this->_path, 'views/templates/admin/product.tpl');
    }

    /**
     * @param int|null $idShop
     *
     * @return string
     */
    public function generateSecretKey($idShop = null)
    {
        return self::buildSecretKey($idShop);
    }

    /**
     * Build a secret that is unique per shop, even when two shops share a name.
     *
     * @param int|null $idShop
     *
     * @return string
     */
    public static function buildSecretKey($idShop = null)
    {
        $idShop = (int) ($idShop ?: Context::getContext()->shop->id);

        $values = [
            Configuration::get('PS_SHOP_NAME', null, null, $idShop),
            $idShop,
            date('Y-m-d H:i:s'),
            Tools::passwdGen(16),
        ];

        return md5(_COOKIE_KEY_ . implode(', ', $values));
    }

    public function addTab($class_name, $parent_class_name, $tab_name, $active = 0, $icon = '')
    {
        $tab = new Tab();
        $tab->active = $active;
        $tab->class_name = $class_name;
        $tab->id_parent = (int) Tab::getIdFromClassName($parent_class_name);
        $tab->module = $this->name;
        $tab->icon = $icon;
        $tab->name = [];

        /** @var Language $lang */
        foreach (Language::getLanguages(true) as $lang) {
            $tab->name[$lang['id_lang']] = $this->l($tab_name, false, $lang['locale']);
        }

        if (!$tab->add()) {
            return false;
        }

        return $tab;
    }

    public function removeTab($className)
    {
        $id_tab = (int) Tab::getIdFromClassName($className);
        $tab = new Tab($id_tab);

        return Validate::isLoadedObject($tab) ? $tab->delete() : true;
    }

    protected function setProductHook()
    {
        $action = Tools::getValue('hook_action');
        $result = true;
        switch ($action) {
            case self::CRON_HOOK_PRODUCT_ACTION:
                $result = $this->registerHook('actionProductSave');
                break;
            case self::CRON_UNHOOK_PRODUCT_ACTION:
                $result = $this->unregisterHook('actionProductSave');
                break;
        }

        return $result;
    }
}
