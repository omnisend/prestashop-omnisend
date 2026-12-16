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

CREATE TABLE IF NOT EXISTS `PREFIX_pr_omnisend_sync` (
  `id_shop` int (11) NOT NULL,
  `id_lang` int (11) NOT NULL,
  `type`       varchar(100) NOT NULL,
  `value`      varchar(100) NOT NULL,
  `identifier` varchar(255) NOT NULL,
  `send_date` DATETIME NOT NULL,
  `payload_hash` CHAR(40) NULL DEFAULT NULL,
  PRIMARY KEY(`id_shop`, `id_lang`, `type`, `identifier`)
) ENGINE=MYSQL_ENGINE DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `PREFIX_pr_omnisend_key` (
  `id_shop`     int(11) NOT NULL,
  `id_lang`     int(11) NOT NULL,
  `api_key`     TEXT NOT NULL,
  `status_code` int(5) NOT NULL,
  PRIMARY KEY(`id_shop`, `id_lang`)
) ENGINE=MYSQL_ENGINE DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `PREFIX_pr_omnisend_product` (
  `id_product` int(11) NOT NULL,
  `disabled`   tinyint(1) NOT NULL,
  PRIMARY KEY(`id_product`)
) ENGINE=MYSQL_ENGINE DEFAULT CHARSET=utf8;