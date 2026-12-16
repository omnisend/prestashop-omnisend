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
 * 2.3.7: newsletter sign-ups of existing customers who are not logged in reach Omnisend, an unsubscription no
 * longer re-subscribes a logged-in customer, and a guest sign-up is pushed once instead of twice. Nothing to
 * migrate (actionNewsletterRegistrationAfter is registered since 2.2.0); only the new version is reported.
 *
 * A failed call must not block the upgrade; the version is also sent on the next settings save or
 * "Verify API keys and sync".
 *
 * @param PrOmnisend $module
 *
 * @return bool
 */
function upgrade_module_2_3_7($module)
{
    try {
        $module->reportVersionForAllShops();
    } catch (Exception $e) {
        PrestaShopLogger::addLog('promnisend: could not report version 2.3.7 to Omnisend: ' . $e->getMessage(), 2);
    }

    return true;
}
