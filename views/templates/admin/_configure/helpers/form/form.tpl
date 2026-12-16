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

{extends file="helpers/form/form.tpl"}

{block name="input"}
    {if $input.type == 'button_run'}
        <div class="input-group">
            <span class="input-group-btn">
                <a class="btn btn-info" href="{$input.link|escape:'html':'UTF-8'}" type="button">{$input.action_name|escape:'html':'UTF-8'}</a>
            </span>
        </div>
    {/if}
    {$smarty.block.parent}
{/block}

{block name="after"}
    {include file='../../_cron.tpl'}
{/block}
