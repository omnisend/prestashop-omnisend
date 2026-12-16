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

class OmnisendSyncEntity
{
    public const CONTACT = 'contacts';
    public const SUBSCRIBER = 'subscribers';
    public const PRODUCT = 'products';
    public const ORDER = 'orders';
    public const CART = 'carts';
    public const CATEGORY = 'categories';

    public const VALUES = [self::CONTACT, self::ORDER, self::SUBSCRIBER, self::PRODUCT, self::CART, self::CATEGORY];
}
