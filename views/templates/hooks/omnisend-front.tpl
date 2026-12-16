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
<script type="text/javascript">
    window.omnisend = window.omnisend || [];
    omnisend.push(["accountID", "{/literal}{$omnisend_account_id|escape:'html':'UTF-8'}{literal}"]);
    omnisend.push(["track", "$pageViewed"]);
    !function () {
        var e = document.createElement("script");
        e.type = "text/javascript", e.async = !0, e.src = "https://omnisnippet1.com/inshop/launcher-v2.js";
        var t = document.getElementsByTagName("script")[0];
        t.parentNode.insertBefore(e, t)
    }();
</script>
{/literal}