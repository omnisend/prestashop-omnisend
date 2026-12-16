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

/**
 * Make the existing configuration match what 2.3.0 expects.
 *
 * Until now install() wrote the settings globally and the synchronization key against shop 1 only,
 * while the module read them through PrestaShop's shop inheritance. 2.3.0 reads and writes every
 * setting per shop, so each shop needs a row of its own before that switch is safe - otherwise a
 * shop that used to inherit a value would suddenly read nothing.
 *
 * Nothing here changes the value any shop currently resolves to: rows are filled from the value the
 * shop already inherits. Secrets are only generated for shops that inherit none, so cron URLs that
 * are already in use keep working. Rotating the synchronization key is a deliberate act and is not
 * done here.
 *
 * @param $module PrOmnisend
 *
 * @return bool
 *
 * @throws PrestaShopException
 */
function upgrade_module_2_3_0($module)
{
    $result = renameLegacyOmnisendConfiguration();
    $result = backfillPerShopOmnisendConfiguration($module) && $result;

    return (bool) $result;
}

/**
 * Give the three unprefixed keys the module's own PR_OMNISEND_ prefix.
 *
 * The rows are renamed in place, so per-shop rows, values and dates are preserved. Re-running is a
 * no-op because the old names no longer match anything.
 *
 * @return bool
 */
function renameLegacyOmnisendConfiguration()
{
    $renames = [
        'CONF_KEY_LANG_AWARE' => PrOmnisend::CONF_KEY_LANG_AWARE,
        'OMNI_PRODUCT_SYNC_LAST_TIMESTAMP' => PrOmnisend::CONF_LAST_TIMESTAMP,
        'OMNISEND_SYNC_PAGE' => OmnisendSync::CONF_SYNC_PAGE,
    ];

    $result = true;
    foreach ($renames as $old => $new) {
        $result = Db::getInstance()->execute(
            'UPDATE `' . _DB_PREFIX_ . 'configuration`
             SET `name` = "' . pSQL($new) . '"
             WHERE `name` = "' . pSQL($old) . '"'
        ) && $result;
    }

    // The rows were changed behind Configuration's back, drop its cache.
    Configuration::loadConfiguration();

    return $result;
}

/**
 * Materialise one configuration row per shop, using the value the shop already resolves to.
 *
 * @param $module PrOmnisend
 *
 * @return bool
 *
 * @throws PrestaShopException
 */
function backfillPerShopOmnisendConfiguration($module)
{
    $settings = [
        PrOmnisend::CONF_API_URL => 'https://api.omnisend.com/v3/',
        PrOmnisend::CONF_PRODUCT_SYNC_DEFAULT => true,
        PrOmnisend::CONF_CUSTOMER_SYNC_DEFAULT => false,
        PrOmnisend::CONF_TAG_REGISTRATION => '',
        PrOmnisend::CONF_TAG_NEWSLETTER => '',
        PrOmnisend::CONF_KEY_LANG_AWARE => false,
        PrOmnisend::CONF_SYNCING => false,
    ];

    foreach ($settings as $name => $default) {
        if (!Configuration::hasKey($name)) {
            Configuration::updateGlobalValue($name, $default);
        }
    }

    foreach (PrOmnisend::getAllShopIds() as $idShop) {
        foreach ($settings as $name => $default) {
            if (Configuration::hasKey($name, null, null, $idShop)) {
                continue;
            }

            $inherited = Configuration::get($name, null, null, $idShop);
            Configuration::updateValue(
                $name,
                false === $inherited ? $default : $inherited,
                false,
                null,
                $idShop
            );
        }

        if (!Configuration::hasKey(PrOmnisend::CONF_LAST_TIMESTAMP, null, null, $idShop)) {
            $inherited = Configuration::get(PrOmnisend::CONF_LAST_TIMESTAMP, null, null, $idShop);
            Configuration::updateValue(
                PrOmnisend::CONF_LAST_TIMESTAMP,
                $inherited ?: date('Y-m-d H:i:s'),
                false,
                null,
                $idShop
            );
        }

        // Adopts an inherited secret when there is one, generates one when there is not.
        PrOmnisend::getSyncKey($idShop);
        PrOmnisend::getCronSecret($idShop);
    }

    return true;
}
