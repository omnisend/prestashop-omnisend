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

abstract class OmnisendKeyPermissions
{
    /** @var bool */
    public $contactsSafe;

    /** @var bool */
    public $campaigns;

    /** @var bool */
    public $lists;

    /** @var bool */
    public $contacts;

    /** @var bool */
    public $orders;

    /** @var bool */
    public $products;

    /** @var bool */
    public $carts;

    /** @var bool */
    public $customEvents;

    /** @var bool */
    public $segments;
}
