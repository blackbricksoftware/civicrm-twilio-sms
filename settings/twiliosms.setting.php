<?php
declare(strict_types = 1);

use CRM_Twiliosms_ExtensionUtil as E;

/**
 * Every configuration setting here is both UI-editable (Administer › System
 * Settings › Twilio SMS) and env-overridable via the CIVICRM_TWILIOSMS_*
 * variable in `global_name`. When the env var is set, CiviCRM's
 * SettingsBag::getMandatory() returns non-NULL and the settings form renders
 * the field read-only, masking secrets
 * (BlackBrickSoftware\CiviCRMTwilioSms\Subscriber\SettingsFormSubscriber).
 *
 * The two secrets are stored encrypted with CiviCRM's credential key
 * however they are written (the settings page, the Setting API,
 * Civi::settings()->set()): their post_change callback stores a plain-text
 * value again, encrypted.
 *
 * The one exception is twiliosms_suspended_provider_ids at the end: internal
 * state kept by the extension itself, not configuration.
 */
return [
  'twiliosms_account_sid' => [
    'name' => 'twiliosms_account_sid',
    'type' => 'String',
    'default' => '',
    'html_type' => 'text',
    'title' => E::ts('Twilio Account SID'),
    'description' => E::ts('The Account SID (AC…) that the API key belongs to. Used with the API key SID and secret below.'),
    'is_domain' => 1,
    'is_contact' => 0,
    'is_env_loadable' => TRUE,
    'global_name' => 'CIVICRM_TWILIOSMS_ACCOUNT_SID',
  ],
  'twiliosms_api_key_sid' => [
    'name' => 'twiliosms_api_key_sid',
    'type' => 'String',
    'default' => '',
    'html_type' => 'text',
    'title' => E::ts('Twilio API key SID'),
    'description' => E::ts('SID (SK…) of a Twilio API key. A restricted key that may only create messages is enough. When the account SID, API key SID and secret are all set, every Twilio SMS provider on this site sends with them and ignores its own Username/Password.'),
    'is_domain' => 1,
    'is_contact' => 0,
    'is_env_loadable' => TRUE,
    'global_name' => 'CIVICRM_TWILIOSMS_API_KEY_SID',
  ],
  'twiliosms_api_key_secret' => [
    'name' => 'twiliosms_api_key_secret',
    'type' => 'String',
    'default' => '',
    'html_type' => 'password',
    'title' => E::ts('Twilio API key secret'),
    'description' => E::ts('Secret of the API key above. Prefer the CIVICRM_TWILIOSMS_API_KEY_SECRET environment variable to storing it in the database; when stored in the database it is encrypted with CiviCRM\'s credential key (CIVICRM_CRED_KEYS).'),
    'is_domain' => 1,
    'is_contact' => 0,
    'is_env_loadable' => TRUE,
    'global_name' => 'CIVICRM_TWILIOSMS_API_KEY_SECRET',
    'post_change' => ['BlackBrickSoftware\\CiviCRMTwilioSms\\Service\\StoredSecrets::onSecretSettingChange'],
  ],
  'twiliosms_webhook_shared_key' => [
    'name' => 'twiliosms_webhook_shared_key',
    'type' => 'String',
    'default' => '',
    'html_type' => 'password',
    'title' => E::ts('Webhook SharedKey secret'),
    'description' => E::ts('Secret of the Twilio webhook SharedKey that signs the webhooks Twilio sends to this site (through a webhook Setting, applied by a webhook Rule: the DEFAULT Rule, or one that matches the site\'s callback URL). Only requests signed with a SharedKey are accepted: they carry the X-Twilio-Webhooks-Signature-Settings header and are checked against this secret, with HMAC-SHA1 or HMAC-SHA256 as the header says. Separate several secrets with commas to accept each while rotating. When stored in the database it is encrypted with CiviCRM\'s credential key (CIVICRM_CRED_KEYS).'),
    'is_domain' => 1,
    'is_contact' => 0,
    'is_env_loadable' => TRUE,
    'global_name' => 'CIVICRM_TWILIOSMS_WEBHOOK_SHARED_KEY',
    'post_change' => ['BlackBrickSoftware\\CiviCRMTwilioSms\\Service\\StoredSecrets::onSecretSettingChange'],
  ],
  'twiliosms_webhook_base_url' => [
    'name' => 'twiliosms_webhook_base_url',
    'type' => 'String',
    'default' => '',
    'html_type' => 'text',
    'title' => E::ts('Public webhook base URL'),
    'description' => E::ts('Only needed when Twilio reaches CiviCRM through a proxy that rewrites the URL. The URL Twilio posts to, without the query string (for example https://proxy.example.org/sms). Signatures are then also checked against this URL plus the request\'s query string, and delivery-status callbacks are addressed to it. Leave empty when Twilio reaches CiviCRM directly.'),
    'is_domain' => 1,
    'is_contact' => 0,
    'is_env_loadable' => TRUE,
    'global_name' => 'CIVICRM_TWILIOSMS_WEBHOOK_BASE_URL',
  ],
  'twiliosms_status_callbacks' => [
    'name' => 'twiliosms_status_callbacks',
    'type' => 'Boolean',
    'default' => TRUE,
    'html_type' => 'checkbox',
    'title' => E::ts('Track delivery status'),
    'description' => E::ts('Ask Twilio to report each message\'s delivery status back to CiviCRM. Messages Twilio reports as undelivered or failed get their "SMS delivery" activity set to Unreachable with the Twilio error code in the subject.'),
    'is_domain' => 1,
    'is_contact' => 0,
    'is_env_loadable' => TRUE,
    'global_name' => 'CIVICRM_TWILIOSMS_STATUS_CALLBACKS',
  ],
  'twiliosms_allowed_recipients' => [
    'name' => 'twiliosms_allowed_recipients',
    'type' => 'String',
    'default' => '',
    'html_type' => 'text',
    'title' => E::ts('Allowed SMS recipients'),
    'description' => E::ts('Comma-separated E.164 numbers and/or prefixes (for example +15005550006,+1500555). When set, messages to any other number are refused. Always enforced when set; the environment lockdown makes it mandatory outside Production.'),
    'is_domain' => 1,
    'is_contact' => 0,
    'is_env_loadable' => TRUE,
    'global_name' => 'CIVICRM_TWILIOSMS_ALLOWED_RECIPIENTS',
  ],
  'twiliosms_environment_lockdown' => [
    'name' => 'twiliosms_environment_lockdown',
    'type' => 'Boolean',
    'default' => TRUE,
    'html_type' => 'checkbox',
    'title' => E::ts('Lock down sending outside Production'),
    'description' => E::ts('When the CiviCRM environment (Administer › System Settings › Debugging and Error Handling) is not "Production", only numbers on the allowed-recipients list can be texted, and nothing is sent when that list is empty. Protects development and staging copies of production data, including scheduled reminders and other sends from cron.'),
    'is_domain' => 1,
    'is_contact' => 0,
    'is_env_loadable' => TRUE,
    'global_name' => 'CIVICRM_TWILIOSMS_ENVIRONMENT_LOCKDOWN',
  ],
  'twiliosms_test_mode' => [
    'name' => 'twiliosms_test_mode',
    'type' => 'Boolean',
    'default' => FALSE,
    'html_type' => 'checkbox',
    'title' => E::ts('Test mode (record, do not send)'),
    'description' => E::ts('Messages are recorded as "SMS delivery" activities exactly as a real send would be, with a TEST- result instead of a Twilio message SID, but nothing is sent to Twilio.'),
    'is_domain' => 1,
    'is_contact' => 0,
    'is_env_loadable' => TRUE,
    'global_name' => 'CIVICRM_TWILIOSMS_TEST_MODE',
  ],
  // Internal state, not configuration: the provider rows this extension
  // deactivated when it was disabled, so that enabling it again reactivates
  // exactly those rows. No UI, not env-loadable.
  'twiliosms_suspended_provider_ids' => [
    'name' => 'twiliosms_suspended_provider_ids',
    'type' => 'Array',
    'default' => [],
    'html_type' => NULL,
    'title' => E::ts('Twilio SMS providers suspended while the extension was disabled'),
    'is_domain' => 1,
    'is_contact' => 0,
  ],
];
