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
 * Cron entry point of the unsubscribe sync, for the shop the URL belongs to:
 * module/promnisend/unsubscribed?secret=<the shop's cron secret>
 */
class PrOmnisendUnsubscribedModuleFrontController extends ModuleFrontController
{
    /** @var PrOmnisend */
    public $module;

    public function postProcess()
    {
        $idShop = (int) $this->context->shop->id;

        if (!PrOmnisend::secretMatches(PrOmnisend::getCronSecret($idShop), Tools::getValue('secret'))) {
            header('HTTP/1.1 403 Forbidden');
            exit('Forbidden');
        }

        // It pages through every unsubscribed contact of the account
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        $totals = (new PrOmnisendUnsubscribeSync([$idShop]))->run();

        header('Content-Type: text/plain; charset=utf-8');
        echo 'Omnisend -> PrestaShop unsubscribe sync' . PHP_EOL;
        echo '--------------------------------------' . PHP_EOL;
        echo 'Shop:                 ' . $idShop . PHP_EOL;
        echo 'Contacts read:        ' . (int) $totals['contacts'] . PHP_EOL;
        echo 'Addresses processed:  ' . (int) $totals['emails'] . PHP_EOL;
        echo 'Customers changed:    ' . (int) $totals['customers'] . PHP_EOL;
        echo 'Subscriptions closed: ' . (int) $totals['subscriptions'] . PHP_EOL;
        exit;
    }
}
