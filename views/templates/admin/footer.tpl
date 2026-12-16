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

{literal}
    <script>
        const omnisendSyncEndpoint="{/literal}{html_entity_decode($omnisend_sync_endpoint|escape:'html':'UTF-8')}{literal}";
        window.onload = syncContacts();
    </script>
{/literal}