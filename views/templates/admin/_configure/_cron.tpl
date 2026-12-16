{**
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
 *}
<div class="panel " id="configuration_fieldset_api">
    <div class="panel-heading">
        <i class="icon-info"></i> {l s='CRON setup' mod='promnisend'}
    </div>

    <div class="info">
        <b>{l s='Set up a CRON job that calls the URL below every hour.' mod='promnisend'}</b>
        <br>
        {l s='A product saved in the back office or by an import reaches Omnisend through PrestaShop hooks, but a price that changes because a catalog price rule or a dated specific price starts or ends saves no product. The CRON job checks the whole catalogue in steps of about a minute and sends every product whose price, stock or other data differs from what Omnisend has. Without it, Omnisend keeps showing old prices in campaigns.' mod='promnisend'}
        <br>
        {l s='If a product import from a third party system takes unusually long, you can also unhook the module from product updates and leave them to the CRON job:' mod='promnisend'}
        <br>
        <ol style="padding-left: 20px;">
            <li>
                {l s='Press the button below to unhook omnisend module from product hooks. This prevents direct data sending to Omnisend on every product update action.' mod='promnisend'}
                <br>
                <a class="btn btn-primary" href="{$unhook_products_update|escape:'htmlall':'UTF-8'}">{l s='Unhook product update' mod='promnisend'}</a>
            </li>
        </ol>
        {l s='CRON URL, to be called every hour:' mod='promnisend'}
        <br>
        <code>{$product_omnisend_url|escape:'htmlall':'UTF-8'}</code>
        <br>
        <br>
        {l s='If you want to use update via hooks and have unhooked your module please remove Omnisend cronjob and register hooks by clicking this button' mod='promnisend'}
        <br>
        <a class="btn btn-primary" href="{$hook_products_update|escape:'htmlall':'UTF-8'}">{l s='Hook product update' mod='promnisend'}</a>
        <br>
        <br>
        <b>{l s='Unsubscribed contacts' mod='promnisend'}</b>
        <br>
        {l s='Run this URL once a day so that contacts who unsubscribed in Omnisend are also unsubscribed from the newsletter in PrestaShop:' mod='promnisend'}
        <br>
        <code>{$unsubscribed_omnisend_url|escape:'htmlall':'UTF-8'}</code>
    </div>
</div>
