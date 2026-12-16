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
 * 2.3.8: a sync marks only what Omnisend reports done, and products are resent when their payload changes,
 * which the cron now checks for the whole catalogue (prices from catalog price rules and dated specific
 * prices). The sync table gets payload_hash; rows without one are resent once by the next sync or cron run,
 * which also brings Omnisend's stale prices up to date.
 *
 * A failed version report must not block the upgrade; the version is also sent on the next settings save or
 * "Verify API keys and sync".
 *
 * @param PrOmnisend $module
 *
 * @return bool
 */
function upgrade_module_2_3_8($module)
{
    $table = _DB_PREFIX_ . 'pr_omnisend_sync';
    $exists = Db::getInstance()->executeS('SHOW COLUMNS FROM `' . $table . '` LIKE "payload_hash"');
    if (empty($exists)
        && !Db::getInstance()->execute('ALTER TABLE `' . $table . '` ADD `payload_hash` CHAR(40) NULL DEFAULT NULL')
    ) {
        return false;
    }

    try {
        $module->reportVersionForAllShops();
    } catch (Exception $e) {
        PrestaShopLogger::addLog('promnisend: could not report version 2.3.8 to Omnisend: ' . $e->getMessage(), 2);
    }

    return true;
}
