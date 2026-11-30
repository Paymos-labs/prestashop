{*
 * Paymos Back Office order refund lookup form (module settings page).
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 *}
<div class="panel">
  <form method="get" action="{$paymos_lookup_url|escape:'html':'UTF-8'}">
    <input type="hidden" name="controller" value="AdminModules">
    <input type="hidden" name="configure" value="paymos">
    <input type="hidden" name="token" value="{$paymos_modules_token|escape:'html':'UTF-8'}">
    <label>{l s='Order ID' mod='paymos'} <input type="number" name="paymos_order_id" min="1" required="required"></label>
    <button type="submit" class="btn btn-default">{l s='Show refunds' mod='paymos'}</button>
  </form>
</div>
