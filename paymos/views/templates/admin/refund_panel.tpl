{*
 * Paymos Back Office order refunds panel.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 *}
<div class="panel" id="paymos-refund-panel" data-paymos-refund="{$paymos_refund_js_json|escape:'html':'UTF-8'}">
  <h3>{l s='Paymos refunds' mod='paymos'}</h3>
  {if isset($paymos_refund_flash_ok) && $paymos_refund_flash_ok}
    <div class="alert alert-success">
      {l s='Refund requested through Paymos. Status:' mod='paymos'} <code>{$paymos_refund_flash_state|escape:'html':'UTF-8'}</code>
    </div>
  {elseif isset($paymos_refund_flash_error) && $paymos_refund_flash_error}
    <div class="alert alert-danger">
      {l s='The refund request did not complete. Check the refunds listed below before you try again.' mod='paymos'}
    </div>
  {/if}
  <p>
    {l s='Full refund:' mod='paymos'} <code>{$paymos_full_refund_amount|escape:'html':'UTF-8'}</code><br>
    {l s='Overpayment refund:' mod='paymos'} <code>{$paymos_overpayment_refund_amount|escape:'html':'UTF-8'}</code><br>
    {l s='Recipient (sender of the first payment):' mod='paymos'} <code>{$paymos_sender_address|escape:'html':'UTF-8'}</code>
  </p>
  {if isset($paymos_full_ineligible_message) && $paymos_full_ineligible_message}
    <div class="alert alert-info">{$paymos_full_ineligible_message|escape:'html':'UTF-8'}</div>
  {/if}
  {if isset($paymos_preview_unavailable) && $paymos_preview_unavailable}
    <div class="alert alert-warning">{l s='Refunds through Paymos are not available for this order right now. If this happens on every order, reconnect the module with Connect Paymos in its settings.' mod='paymos'}</div>
  {/if}
  {if isset($paymos_refund_history) && $paymos_refund_history|@count > 0}
    <ul>
      {foreach from=$paymos_refund_history item=item}
        <li>
          <code>{$item.summary|escape:'html':'UTF-8'}</code>
          {if $item.observation} <code>{$item.observation|escape:'html':'UTF-8'}</code>{/if}
          {if $item.meta} <code>{$item.meta|escape:'html':'UTF-8'}</code>{/if}
        </li>
      {/foreach}
    </ul>
  {/if}
  <form method="post" action="{$paymos_refund_action_url|escape:'html':'UTF-8'}">
    <input type="hidden" name="paymosRefund" value="1">
    <input type="hidden" name="paymos_order_id" value="{$paymos_order_id|intval}">
    <input type="hidden" name="paymos_refund_token" value="{$paymos_refund_token|escape:'html':'UTF-8'}">
    <input type="hidden" name="paymos_refund_csrf" value="{$paymos_refund_csrf|escape:'html':'UTF-8'}">
    {if isset($paymos_return_to) && $paymos_return_to}
      <input type="hidden" name="paymos_return_to" value="{$paymos_return_to|escape:'html':'UTF-8'}">
    {/if}
    <button type="submit" class="btn btn-primary" name="paymos_refund_mode" value="full"{if $paymos_disable_full} disabled="disabled"{/if}>{l s='Refund in full' mod='paymos'}</button>
    <button type="submit" class="btn btn-default" name="paymos_refund_mode" value="overpayment"{if $paymos_disable_overpayment} disabled="disabled"{/if}>{l s='Refund overpayment' mod='paymos'}</button>
  </form>
</div>
<script>
(function () {
  var root = document.getElementById('paymos-refund-panel');
  if (!root) { return; }
  var p = {};
  try { p = JSON.parse(root.getAttribute('data-paymos-refund') || '{}'); } catch (e) { return; }
  document.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!f || !f.querySelector || !f.querySelector('[name^=cancel_product],[name^=partial_refund]')) { return; }
    Object.keys(p).forEach(function (k) {
      var e = f.querySelector('[name=' + k + ']') || document.createElement('input');
      e.type = 'hidden';
      e.name = k;
      e.value = p[k];
      f.appendChild(e);
    });
  }, true);
})();
</script>
