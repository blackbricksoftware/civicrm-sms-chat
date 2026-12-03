{* SMS Chat settings form *}
{crmScope extensionKey='sms_chat'}
<div class="crm-block crm-form-block crm-smschat-settings-form-block">

  {if $smschatOverridden and $smschatOverridden|@count}
    <div class="messages status no-popup">
      <p><strong>{ts}Environment-managed settings{/ts}</strong></p>
      <p>{ts 1=$smschatOverridden|@count}%1 field(s) below are set via environment variables (CIVICRM_SMSCHAT_*) or civicrm.settings.php. They are read-only here; changing them requires updating the environment and redeploying.{/ts}</p>
    </div>
  {/if}

  <div class="help">
    <p>{ts 1=$smschatEnvironment|escape}CiviCRM environment: <strong>%1</strong> (Administer › System Settings › Debugging and Error Handling).{/ts}
      {if $smschatLockdownActive}{ts}Lockdown is <strong>active</strong>: SMS Chat only sends to allowed recipients.{/ts}{else}{ts}Lockdown is not in force.{/ts}{if $smschatRecipientsRestricted} {ts}Sending is limited to the allowed recipients.{/ts}{/if}{/if}</p>
    <p>{ts}Sending also requires the <em>send SMS</em> permission and an active SMS provider. Reading a thread requires permission to view the contact, and shows the messages the user's activity access allows.{/ts}</p>
  </div>

  <div class="crm-submit-buttons">
    {include file="CRM/common/formButtons.tpl" location="top"}
  </div>

  {foreach from=$elementNames item=elementName}
    <div class="crm-section crm-section-{$elementName}">
      <div class="label">{$form.$elementName.label}</div>
      <div class="content">
        {$form.$elementName.html}
        {if $smschatDescriptions.$elementName}
          <div class="description">{$smschatDescriptions.$elementName|escape}</div>
        {/if}
      </div>
      <div class="clear"></div>
    </div>
  {/foreach}

  <div class="crm-submit-buttons">
    {include file="CRM/common/formButtons.tpl" location="bottom"}
  </div>
</div>
{/crmScope}
