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

<div id="product-omnisend-configuration" class="panel product-tab">
    <h3>{l s='Omnisend configuration' mod='promnisend'}</h3>

    <div class="form-group">
        <label class="control-label col-md-3" for="omnisend_active">
            <span class="label-tooltip" data-toggle="tooltip"
                  data-original-title="{l s='Synchronize this product with Omnisend.' mod='promnisend'}">
                {l s='Sync product' mod='promnisend'}
            </span>
        </label>

        <div class="col-md-2">
            <span class="switch prestashop-switch fixed-width-lg">
                <input type="radio" id="omnisend_active_on" name="omnisend_disabled"
                       value="0"{if empty($omnisend_product) || !$omnisend_product.disabled} checked="checked"{/if}>
                <label for="omnisend_active_on" class="radioCheck">
                    {l s='Yes' mod='promnisend'}
                </label>

                <input type="radio" id="omnisend_active_off" name="omnisend_disabled"
                       value="1"{if !empty($omnisend_product) && $omnisend_product.disabled} checked="checked"{/if}>
                <label for="omnisend_active_off" class="radioCheck">
                    {l s='No' mod='promnisend'}
                </label>
                <a class="slide-button btn"></a>
            </span>
        </div>
    </div>

    {if version_compare(constant('_PS_VERSION_'), '1.7', '<')}
        <div class="panel-footer">
            <a href="{$link->getAdminLink('AdminProducts')|escape:'html':'UTF-8'}{if isset($smarty.request.page) && $smarty.request.page > 1}&amp;submitFilterproduct={$smarty.request.page|intval}{/if}"
               class="btn btn-default"><i class="process-icon-cancel"></i> {l s='Cancel' mod='promnisend'}</a>
            <button type="submit" name="submitAddproduct" class="btn btn-default pull-right"><i
                        class="process-icon-save"></i> {l s='Save' mod='promnisend'}</button>
            <button type="submit" name="submitAddproductAndStay" class="btn btn-default pull-right"><i
                        class="process-icon-save"></i> {l s='Save and stay' mod='promnisend'}</button>
        </div>
    {/if}
</div>