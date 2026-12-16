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

<div class="alert alert-warning" style="display:none;" id="warning"></div>
<div class="alert alert-success" style="display:none;" id="success"></div>
<div class="alert alert-danger" style="display:none;" id="error"></div>

<div class="panel " id="configuration_fieldset_author_information">

    <div class="panel-heading">
        <i class="icon-info"></i> {l s='Information' mod='promnisend'}
    </div>

    <div class="row">

        <div class="col-md-1">
            <a target="_blank" href="{$href|escape:'html':'UTF-8'}" title="{$title|escape:'html':'UTF-8'}">
                <img class="center-block" style="height: 120px;padding:8px;margin-right: 10px;" title="{$title|escape:'html':'UTF-8'}"
                     alt="{$title|escape:'html':'UTF-8'}" src="{$image|escape:'html':'UTF-8'}">
            </a>
        </div>

        <div class="col-md-11">
            <div class="bootstrap">
                <div class="alert alert-info">
                    <button type="button" class="close" data-dismiss="alert">×</button>
                    <ul id="infos_block" class="list-unstyled">
                        <li>{l s='New to Omnisend?' mod='promnisend'} <a target="_blank" href="https://app.omnisend.com/registrationv2/"><strong>{l s='Sign up here' mod='promnisend'}</strong></a>.</li>
                        <li>{l s='Check out our help guide for detailed steps on' mod='promnisend'} <a target="_blank" href="https://support.omnisend.com/en/articles/9929175-omnisend-for-prestashop/"><strong>{l s='integrating Prestashop with Omnisend' mod='promnisend'}</strong></a>.</li>
                    </ul>
                </div>
            </div>

            <div class="bootstrap">
                <div class="alert alert-warning">
                    <button type="button" class="close" data-dismiss="alert">×</button>
                    <ul class="list-unstyled">
                        <li>{l s='Fill in your account details below and press' mod='promnisend'}
                            "<strong>{l s='Save' mod='promnisend'}</strong>".
                        </li>
                        <li>{l s='Click' mod='promnisend'} <strong>{l s='"Verify API keys and sync"' mod='promnisend'}</strong> {l s='to synchronize your shop data (contacts, orders, products, carts) with Omnisend.' mod='promnisend'}</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>

    <div class="clearfix"></div>
</div>

<form id="lang_aware_switch" method="POST" data-field="{$lang_aware_field|escape:'html':'UTF-8'}">
    <input id="lang_aware_switch_input" type="hidden" name="lang_aware" value="0">
</form>

{literal}
    <script defer>
        $(document).ready(function () {
            var fieldName = $('#lang_aware_switch').data('field');
            $('input:radio[name="' + fieldName + '"]').on('change', function () {
                var active = $('input[name="' + fieldName + '"]:checked').val();
                $('#lang_aware_switch_input').val(active);
                $('#lang_aware_switch').submit();
            });
        });
    </script>
{/literal}
