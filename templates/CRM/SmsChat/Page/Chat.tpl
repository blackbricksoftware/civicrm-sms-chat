{* The tab body: an <sms-chat> custom element, defined by dist/smschat.js. Its
   inner content shows only until the element is defined. If that has not
   happened after ten seconds (the script did not load), the loading text is
   replaced by a failure message. *}
{crmScope extensionKey='sms_chat'}
{if $smschatBundleMissing}
  <div class="messages status no-popup">{ts}The SMS Chat interface (dist/smschat.js) is missing from this installation. Reinstall the extension.{/ts}</div>
{else}
  <sms-chat contact-id="{$smschatContactId}">
    <div class="crm-loading-element" data-smschat-loading>{ts}Loading SMS Chat…{/ts}</div>
    <div class="messages status no-popup" data-smschat-failed style="display: none;">{ts}SMS Chat failed to load; reload the page.{/ts}</div>
  </sms-chat>
  {literal}
  <script type="text/javascript">
    setTimeout(function () {
      if (window.customElements && window.customElements.get('sms-chat')) {
        return;
      }
      document.querySelectorAll('sms-chat').forEach(function (el) {
        var loading = el.querySelector('[data-smschat-loading]');
        var failed = el.querySelector('[data-smschat-failed]');
        if (loading) {
          loading.parentNode.removeChild(loading);
        }
        if (failed) {
          failed.style.display = '';
        }
      });
    }, 10000);
  </script>
  {/literal}
{/if}
{/crmScope}
