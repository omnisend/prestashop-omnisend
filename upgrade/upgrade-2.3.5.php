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
 * The unsubscribe sync moved to the module/promnisend/unsubscribed front controller; the old
 * standalone script is removed so it cannot be called any more.
 *
 * @param PrOmnisend $module
 *
 * @return bool
 */
function upgrade_module_2_3_5($module)
{
    $oldScript = _PS_MODULE_DIR_ . $module->name . '/unsubscribed.php';

    if (is_file($oldScript)) {
        @unlink($oldScript);
    }

    return true;
}
