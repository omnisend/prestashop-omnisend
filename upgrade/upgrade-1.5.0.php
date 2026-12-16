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
 * @param $module PrOmnisend
 *
 * @return bool
 *
 * @throws PrestaShopException
 */
function upgrade_module_1_5_0($module)
{
    return $module->registerHook('displayAdminProductsExtra')
        && Db::getInstance()->execute('
            CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'pr_omnisend_product` (
              `id_product` int(11) NOT NULL,
              `disabled`   tinyint(1) NOT NULL,
              PRIMARY KEY(`id_product`)
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;
        ');
}
