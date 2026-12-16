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
 * @return bool
 *
 * @throws PrestaShopException
 */
function upgrade_module_1_3_1()
{
    return Db::getInstance()->execute('
        ALTER TABLE `' . _DB_PREFIX_ . 'pr_omnisend_sync` ADD `send_date` DATETIME NOT NULL AFTER `identifier`;
    ');
}
