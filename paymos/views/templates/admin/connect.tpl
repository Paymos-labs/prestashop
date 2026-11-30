{*
 * Paymos Back Office device-connect panel.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 *}
<div class="panel" id="paymos-connect-panel" data-paymos-config="{$paymos_connect_json|escape:'html':'UTF-8'}">
  <h3>{l s='Connect Paymos' mod='paymos'}</h3>
  <p>{l s='Connects this exact shop URL to the project currently selected in Paymos.' mod='paymos'}</p>
  {if isset($paymos_multishop_warning) && $paymos_multishop_warning}
    <div class="alert alert-warning">{$paymos_multishop_warning|escape:'html':'UTF-8'}</div>
  {/if}
  {if isset($paymos_can_configure) && $paymos_can_configure}
    <button type="button" class="btn btn-primary" id="paymos-connect-button"{if isset($paymos_multishop_warning) && $paymos_multishop_warning} disabled="disabled"{/if}>{l s='Connect Paymos' mod='paymos'}</button>
  {/if}
  <p id="paymos-connect-status" aria-live="polite"></p>
</div>
{if isset($paymos_can_configure) && $paymos_can_configure}
<script>
(function () {
  var root = document.getElementById('paymos-connect-panel');
  var b = document.getElementById('paymos-connect-button');
  var s = document.getElementById('paymos-connect-status');
  if (!root || !b || !s) { return; }
  var cfg = {};
  try { cfg = JSON.parse(root.getAttribute('data-paymos-config') || '{}'); } catch (e) { return; }
  var c = cfg.labels || {};
  function readJson(r) {
    return r.text().then(function (text) {
      var data = null;
      try { data = JSON.parse(text); } catch (e) {}
      if (!r.ok) {
        throw new Error((data && data.error) ? data.error : (c.connect_failed || 'Connection failed.'));
      }
      if (!data || typeof data !== 'object') {
        throw new Error(c.connect_failed || 'Connection failed.');
      }
      return data;
    });
  }
  b.addEventListener('click', function () {
    b.disabled = true;
    s.textContent = c.connect_starting || '';
    var t = window.open('', '_blank');
    if (t) { try { t.opener = null; } catch (e) {} }
    var d = new URLSearchParams({ paymos_return_url: location.href, paymos_csrf: cfg.csrf || '' });
    fetch(cfg.start_url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: d.toString()
    }).then(readJson).then(function (j) {
      if (j.error) { throw new Error(j.error); }
      if (t && !t.closed) {
        t.location = j.verification_url;
        s.textContent = (c.connect_waiting || '') + j.user_code;
      } else {
        s.textContent = '';
        var a = document.createElement('a');
        a.href = j.verification_url;
        a.target = '_blank';
        a.rel = 'noopener noreferrer';
        a.textContent = c.connect_open || '';
        s.appendChild(document.createTextNode(c.connect_blocked || ''));
        s.appendChild(a);
        s.appendChild(document.createTextNode((c.connect_code || '') + j.user_code));
      }
      var i = Math.max(1, Number(j.interval || 5)) * 1000;
      setTimeout(function p() {
        var pd = new URLSearchParams({ paymos_csrf: cfg.csrf || '' });
        fetch(cfg.poll_url, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: pd.toString()
        }).then(readJson).then(function (x) {
          if (x.error) { throw new Error(x.error); }
          if (x.status === 'connected') { location.reload(); return; }
          setTimeout(p, x.status === 'slow_down' ? i + 5000 : i);
        }).catch(function (e) {
          s.textContent = e.message;
          b.disabled = false;
        });
      }, i);
    }).catch(function (e) {
      if (t && !t.closed) { t.close(); }
      s.textContent = e.message;
      b.disabled = false;
    });
  });
})();
</script>
{/if}
