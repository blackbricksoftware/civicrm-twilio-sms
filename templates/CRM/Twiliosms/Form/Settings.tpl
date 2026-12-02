{* Twilio SMS settings form *}
<div class="crm-block crm-form-block crm-twiliosms-settings-form-block">

  {if $twiliosmsOverridden and $twiliosmsOverridden|@count}
    <div class="messages status no-popup">
      <p><strong>{ts}Environment-managed settings{/ts}</strong></p>
      <p>{ts 1=$twiliosmsOverridden|@count}%1 field(s) below are set via environment variables (CIVICRM_TWILIOSMS_*) or civicrm.settings.php. They are read-only here; changing them requires updating the environment. Secret values are never shown.{/ts}</p>
    </div>
  {/if}

  <div class="help">
    <p>{ts 1=$twiliosmsProvidersUrl 2=$twiliosmsProviderName}Add each Twilio number (or Messaging Service) as an SMS provider under <a href="%1">SMS Providers</a>, choosing "Twilio SMS" (%2) as its name. Its API Parameters take <code>From=+15005550006</code> or <code>MessagingServiceSid=MG…</code>.{/ts}</p>
    <p>{ts}Incoming message webhook, to set on each number in Twilio ("A message comes in", HTTP POST):{/ts}<br/><code>{$twiliosmsInboundUrl|escape}</code></p>
    {if $twiliosmsStatusUrl}
      <p>{ts}Delivery status is reported to the following URL, which is sent with each message:{/ts}<br/><code>{$twiliosmsStatusUrl|escape}</code></p>
    {/if}
    <p>{ts 1=$twiliosmsEnvironment|escape}CiviCRM environment: <strong>%1</strong>.{/ts}
      {if $twiliosmsLockdownActive}{ts}Lockdown is <strong>in force</strong>: SMS is only sent to allowed recipients.{/ts}{else}{ts}Lockdown is not in force.{/ts}{/if}</p>
  </div>

  <div class="crm-submit-buttons">
    {include file="CRM/common/formButtons.tpl" location="top"}
  </div>

  {foreach from=$elementNames item=elementName}
    <div class="crm-section crm-section-{$elementName}">
      <div class="label">{$form.$elementName.label}</div>
      <div class="content">
        {$form.$elementName.html}
        {if $twiliosmsClear.$elementName}
          {assign var=clearName value=$twiliosmsClear.$elementName}
          <br/>{$form.$clearName.html} {$form.$clearName.label}
        {/if}
        {if $twiliosmsDescriptions.$elementName}
          <div class="description">{$twiliosmsDescriptions.$elementName|escape}</div>
        {/if}
      </div>
      <div class="clear"></div>
    </div>
  {/foreach}

  <div class="crm-submit-buttons">
    {include file="CRM/common/formButtons.tpl" location="bottom"}
  </div>
</div>
