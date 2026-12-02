<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Subscriber;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\Config;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ConfigurationException;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\CredentialResolver;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRows;
use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\WebhookVerifier;
use Civi\Core\Event\GenericHookEvent;
use CRM_Twiliosms_ExtensionUtil as E;
use Psr\Log\LogLevel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * System status checks (Administer › Administration Console › System Status)
 * for active Twilio SMS provider rows: credentials, senders, the webhook auth
 * token, and whether sending is restricted.
 */
class SystemCheckSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly Config $config,
    private readonly ProviderRows $rows,
    private readonly CredentialResolver $credentials,
    private readonly WebhookVerifier $verifier,
  ) {}

  public static function getSubscribedEvents(): array {
    return ['hook_civicrm_check' => 'onCheck'];
  }

  public function onCheck(GenericHookEvent $event): void {
    $rows = $this->rows->all(TRUE);
    if ($rows === []) {
      return;
    }
    $messages = [];
    $siteCredentials = $this->config->siteCredentialsComplete();
    $settingsUrl = \CRM_Utils_System::url('civicrm/admin/twiliosms', 'reset=1');

    // Advice that applies to several rows is one message listing them.
    $unusedCredentials = [];
    $tokenStillVerifies = [];
    $authTokenRows = [];
    $webhookTokens = $this->config->webhookAuthTokens();
    foreach ($rows as $id => $row) {
      // Titles are entered by admins: they go in the HTML body, escaped, and
      // never in the check's title, which core shows as plain text.
      $title = htmlspecialchars($row->title, ENT_QUOTES);
      $provider = E::ts('Provider "%1":', [1 => $title]) . ' ';
      try {
        $this->credentials->resolve($row);
      }
      catch (ConfigurationException $e) {
        $messages[] = $this->message("twiliosms_credentials_{$id}", LogLevel::ERROR,
          E::ts('Twilio SMS provider (id %1) cannot send', [1 => $id]),
          $provider . htmlspecialchars($e->getMessage(), ENT_QUOTES));
      }
      if ($row->messagingServiceSid() === '' && $row->fromNumbers() === []) {
        $messages[] = $this->message("twiliosms_sender_{$id}", LogLevel::ERROR,
          E::ts('Twilio SMS provider (id %1) has no sender', [1 => $id]),
          $provider . E::ts('Add <code>From=+15005550006</code> (the sending number) or <code>MessagingServiceSid=MG…</code> to the provider\'s API Parameters.'));
      }
      $accountSidRow = CredentialResolver::isSid($row->username, 'AC');
      if ($siteCredentials && $accountSidRow && $row->password !== '' && !in_array($row->password, $webhookTokens, TRUE)) {
        // Not used to send, but its Password is the auth token that checks
        // Twilio's auth-token signatures (WebhookVerifier::authTokens()).
        $tokenStillVerifies[] = $title;
      }
      elseif ($siteCredentials && ($accountSidRow || CredentialResolver::isSid($row->username, 'SK'))) {
        $unusedCredentials[] = $title;
      }
      elseif (!$siteCredentials && $accountSidRow) {
        $authTokenRows[] = $title;
      }
    }

    if ($unusedCredentials !== []) {
      $messages[] = $this->message('twiliosms_ignored_credentials', LogLevel::WARNING,
        E::ts('Twilio SMS providers have unused credentials'),
        E::ts('This site sends with its own Twilio API key, so the Username and Password stored on these providers are not used. Replace them with a placeholder such as "-" so they are not kept in the database: %1.', [1 => $this->titleList($unusedCredentials)]));
    }
    if ($tokenStillVerifies !== []) {
      $messages[] = $this->message('twiliosms_row_webhook_token', LogLevel::NOTICE,
        E::ts('Twilio SMS providers\' passwords still check webhooks'),
        E::ts('This site sends with its own Twilio API key, so these providers\' Username is not used to send: %1. Their Password, the account\'s auth token, still checks the signature of Twilio\'s requests (incoming messages and delivery status). Before replacing it with a placeholder, set %2 to that auth token, or set up a webhook SharedKey (%3) whose Twilio Rule covers the site\'s callback URL.', [1 => $this->titleList($tokenStillVerifies), 2 => Config::ENV['twiliosms_webhook_auth_token'], 3 => Config::ENV['twiliosms_webhook_shared_key']]));
    }
    if ($authTokenRows !== []) {
      $messages[] = $this->message('twiliosms_auth_token', LogLevel::NOTICE,
        E::ts('Twilio SMS providers send with an auth token'),
        E::ts('These providers authenticate with the account\'s auth token: %1. A Twilio API key restricted to creating messages is enough to send; see the <a href="%2">Twilio SMS settings</a>.', [1 => $this->titleList($authTokenRows), 2 => $settingsUrl]));
    }

    if (!$this->verifier->hasSecrets()) {
      $messages[] = $this->message('twiliosms_webhook_secret', LogLevel::ERROR,
        E::ts('Incoming SMS are being rejected'),
        E::ts('No webhook signing secret is configured, so Twilio\'s requests (incoming messages and delivery status) cannot be verified and are refused. Set %1 to the secret of the Twilio webhook SharedKey, or %2 to the auth token of the Twilio account that owns the numbers, or enter one on the <a href="%3">Twilio SMS settings</a> page. An environment variable that is set but empty counts as set and hides the value on the settings page: give it a value or remove it.', [1 => Config::ENV['twiliosms_webhook_shared_key'], 2 => Config::ENV['twiliosms_webhook_auth_token'], 3 => $settingsUrl]));
    }

    if ($this->config->webhookBaseUrlHasQuery()) {
      $messages[] = $this->message('twiliosms_webhook_base_url', LogLevel::WARNING,
        E::ts('Twilio SMS webhook base URL has a query string'),
        E::ts('The public webhook base URL (%1) should stop before the "?"; the query string is ignored.', [1 => Config::ENV['twiliosms_webhook_base_url']]));
    }

    if ($this->config->testMode()) {
      $messages[] = $this->message('twiliosms_test_mode', LogLevel::WARNING,
        E::ts('Twilio SMS test mode is on'),
        E::ts('Messages are recorded but not sent to Twilio.'));
    }
    elseif ($this->config->lockdownActive()) {
      $allowed = $this->config->allowedRecipients();
      $messages[] = $this->message('twiliosms_lockdown', LogLevel::NOTICE,
        E::ts('Twilio SMS sending is restricted'),
        $allowed === []
          ? E::ts('This is the "%1" environment and no allowed recipients are configured, so no SMS is sent.', [1 => htmlspecialchars($this->config->environment(), ENT_QUOTES)])
          : E::ts('This is the "%1" environment, so SMS is only sent to the allowed recipients.', [1 => htmlspecialchars($this->config->environment(), ENT_QUOTES)]));
    }

    $eventMessages = &$event->messages;
    foreach ($messages as $message) {
      $eventMessages[] = $message;
    }
  }

  /**
   * @param string[] $titles already HTML-escaped
   */
  private function titleList(array $titles): string {
    return implode(', ', array_map(fn(string $title): string => '"' . $title . '"', $titles));
  }

  private function message(string $name, string $level, string $title, string $body): \CRM_Utils_Check_Message {
    return new \CRM_Utils_Check_Message($name, $body, $title, $level, 'fa-commenting');
  }

}
