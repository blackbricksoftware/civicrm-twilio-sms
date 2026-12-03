<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\WebhookVerifier;
use CRM_Twiliosms_ExtensionUtil as E;

/**
 * The System Status messages (Administer › Administration Console › System
 * Status) of this extension:
 *  - always: provider rows whose Username is an Account SID, secrets stored
 *    in plain text, and environment variables this version no longer reads;
 *  - when a Twilio SMS provider is active: whether each active row can send
 *    (credentials, a single sender), whether webhooks can be verified, and
 *    whether sending is restricted.
 */
class SystemStatus {

  public function __construct(
    private readonly Config $config,
    private readonly ProviderRows $rows,
    private readonly CredentialResolver $credentials,
    private readonly WebhookVerifier $verifier,
    private readonly StoredSecrets $secrets,
  ) {}

  /**
   * @param string $settingsUrl the Twilio SMS settings page
   *
   * @return StatusMessage[]
   */
  public function messages(string $settingsUrl): array {
    $allRows = $this->rows->all();
    $messages = $this->storageMessages($allRows, $settingsUrl);

    $rows = array_filter($allRows, fn(ProviderRow $row): bool => $row->isActive);
    if ($rows === []) {
      return $messages;
    }
    $siteCredentials = $this->config->siteCredentialsComplete();

    // Advice that applies to several rows is one message listing them.
    $unusedCredentials = [];
    $severalNumbers = [];
    foreach ($rows as $id => $row) {
      // Titles are entered by admins: they go in the HTML body, escaped, and
      // never in the message's title, which core shows as plain text.
      $title = $this->escape($row->title);
      $provider = E::ts('Provider "%1":', [1 => $title]) . ' ';
      // Rows with an Account SID as Username are listed by storageMessages().
      if (!CredentialResolver::hasAccountSidUsername($row)) {
        try {
          $this->credentials->resolve($row);
        }
        catch (ConfigurationException $e) {
          $messages[] = new StatusMessage("twiliosms_credentials_{$id}", StatusMessage::ERROR,
            E::ts('Twilio SMS provider (id %1) cannot send', [1 => $id]),
            $provider . $this->escape($e->getMessage()));
        }
      }
      // A row with a Messaging Service does not use From.
      if ($row->messagingServiceSid() === '') {
        if ($row->hasSeveralFromNumbers()) {
          $severalNumbers[] = $title;
        }
        elseif ($row->from() === NULL) {
          $messages[] = new StatusMessage("twiliosms_sender_{$id}", StatusMessage::ERROR,
            E::ts('Twilio SMS provider (id %1) has no sender', [1 => $id]),
            $provider . E::ts('Add <code>From=+15005550006</code> (the sending number) or <code>MessagingServiceSid=MG…</code> to the provider\'s API Parameters.'));
        }
      }
      if ($siteCredentials && CredentialResolver::isSid($row->username, 'SK')) {
        $unusedCredentials[] = $title;
      }
    }

    if ($severalNumbers !== []) {
      $messages[] = new StatusMessage('twiliosms_several_from', StatusMessage::ERROR,
        E::ts('Twilio SMS providers list several From numbers'),
        E::ts('The From API parameter of these providers lists several numbers, so they refuse to send: %1. A provider sends from one number: create one Twilio SMS provider per number, each with <code>From=</code> followed by that number, or send through a Messaging Service (<code>MessagingServiceSid=MG…</code>).', [1 => $this->titleList($severalNumbers)]));
    }
    if ($unusedCredentials !== []) {
      $messages[] = new StatusMessage('twiliosms_ignored_credentials', StatusMessage::WARNING,
        E::ts('Twilio SMS providers have unused credentials'),
        E::ts('This site sends with its own Twilio API key, so the Username and Password stored on these providers are not used. Replace them with a placeholder such as "-" so they are not kept in the database: %1.', [1 => $this->titleList($unusedCredentials)]));
    }

    if (!$this->verifier->hasSecrets()) {
      $messages[] = new StatusMessage('twiliosms_webhook_secret', StatusMessage::ERROR,
        E::ts('Incoming SMS are being rejected'),
        E::ts('No webhook SharedKey secret is configured, so Twilio\'s requests (incoming messages and delivery status) cannot be verified and are refused. Only requests signed with a webhook SharedKey are accepted. With Twilio\'s Webhooks API, create a SharedKey and set %1 to its secret (or enter it on the <a href="%2">Twilio SMS settings</a> page), then create a Setting that signs with the key and a Rule that applies the Setting to this site\'s callback URL: an exact-match Rule for that URL, or the DEFAULT Rule, which covers every webhook of the account. An environment variable that is set but empty counts as set and hides the value on the settings page: give it a value or remove it.', [1 => Config::ENV['twiliosms_webhook_shared_key'], 2 => $settingsUrl]));
    }
    else {
      try {
        $this->config->webhookSharedKeys();
      }
      catch (ConfigurationException $e) {
        $messages[] = new StatusMessage('twiliosms_webhook_secret', StatusMessage::ERROR,
          E::ts('Incoming SMS are being rejected'),
          $this->escape($e->getMessage()) . ' ' . E::ts('Until then Twilio\'s requests (incoming messages and delivery status) cannot be verified and are refused.'));
      }
    }

    if ($this->config->webhookBaseUrlHasQuery()) {
      $messages[] = new StatusMessage('twiliosms_webhook_base_url', StatusMessage::WARNING,
        E::ts('Twilio SMS webhook base URL has a query string'),
        E::ts('The public webhook base URL (%1) should stop before the "?"; the query string is ignored.', [1 => Config::ENV['twiliosms_webhook_base_url']]));
    }

    if ($this->config->testMode()) {
      $messages[] = new StatusMessage('twiliosms_test_mode', StatusMessage::WARNING,
        E::ts('Twilio SMS test mode is on'),
        E::ts('Messages are recorded but not sent to Twilio.'));
    }
    elseif ($this->config->lockdownActive()) {
      $allowed = $this->config->allowedRecipients();
      $messages[] = new StatusMessage('twiliosms_lockdown', StatusMessage::NOTICE,
        E::ts('Twilio SMS sending is restricted'),
        $allowed === []
          ? E::ts('This is the "%1" environment and no allowed recipients are configured, so no SMS is sent.', [1 => $this->escape($this->config->environment())])
          : E::ts('This is the "%1" environment, so SMS is only sent to the allowed recipients.', [1 => $this->escape($this->config->environment())]));
    }

    return $messages;
  }

  /**
   * Messages about what is stored, for active and inactive rows alike.
   *
   * @param ProviderRow[] $rows
   *
   * @return StatusMessage[]
   */
  private function storageMessages(array $rows, string $settingsUrl): array {
    $messages = [];

    if ($this->config->envIsSet(Config::RETIRED_ENV)) {
      $messages[] = new StatusMessage('twiliosms_retired_env', StatusMessage::WARNING,
        E::ts('%1 is no longer used', [1 => Config::RETIRED_ENV]),
        E::ts('Twilio\'s webhook requests are verified only with a webhook SharedKey (%1), so the %2 environment variable is ignored. It can be removed from the environment.', [1 => Config::ENV['twiliosms_webhook_shared_key'], 2 => Config::RETIRED_ENV]));
    }

    $accountSidRows = [];
    foreach ($rows as $row) {
      if (CredentialResolver::hasAccountSidUsername($row)) {
        $accountSidRows[] = $this->escape($row->title);
      }
    }
    if ($accountSidRows !== []) {
      $messages[] = new StatusMessage('twiliosms_account_sid_username', StatusMessage::ERROR,
        E::ts('Twilio SMS providers have an Account SID as Username'),
        E::ts('These providers have an Account SID (AC…) as their Username, so their Password is the account\'s auth token: %1. This provider signs in to Twilio only with an API key, and refuses to send for them. Create an API key in Twilio (a restricted key that may only create messages is enough) and enter its SID (SK…) as the Username and its secret as the Password, with <code>AccountSid=AC…</code> in the API Parameters. If %2, %3 and %4 are set for the whole site, enter a placeholder such as "-" in both instead.', [
          1 => $this->titleList($accountSidRows),
          2 => Config::ENV['twiliosms_account_sid'],
          3 => Config::ENV['twiliosms_api_key_sid'],
          4 => Config::ENV['twiliosms_api_key_secret'],
        ]));
    }

    $plaintext = $this->secrets->plaintext();
    $items = [];
    foreach ($plaintext['settings'] as $key) {
      $items[] = E::ts('the %1 setting', [1 => $key]);
    }
    foreach ($plaintext['providers'] as $row) {
      $items[] = E::ts('the Password of provider "%1"', [1 => $this->escape($row->title)]);
    }
    if ($items !== []) {
      $advice = $this->secrets->canEncrypt()
        ? E::ts('Run <code>cv api4 System.rotateKey tag=CRED</code> to encrypt them with the site\'s credential key. Or save each again: a provider\'s Password by saving its edit form; a setting by typing it again on the <a href="%1">Twilio SMS settings</a> page, which never fills in secret fields, so saving it with the field blank keeps the stored value as it is. A value stored underneath one the environment supplies can be cleared there instead.', [1 => $settingsUrl])
        : E::ts('This site has no credential key (CIVICRM_CRED_KEYS), so they cannot be encrypted. Configure one, then run <code>cv api4 System.rotateKey tag=CRED</code> to encrypt them.');
      $messages[] = new StatusMessage('twiliosms_plaintext_secrets', StatusMessage::NOTICE,
        E::ts('Twilio SMS secrets are stored unencrypted'),
        E::ts('These secrets are stored in the database in plain text: %1.', [1 => implode(', ', $items)]) . ' ' . $advice);
    }

    return $messages;
  }

  /**
   * @param string[] $titles already HTML-escaped
   */
  private function titleList(array $titles): string {
    return implode(', ', array_map(fn(string $title): string => '"' . $title . '"', $titles));
  }

  private function escape(string $text): string {
    return htmlspecialchars($text, ENT_QUOTES);
  }

}
