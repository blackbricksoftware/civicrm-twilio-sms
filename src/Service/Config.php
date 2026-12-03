<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * Reads twiliosms_* settings and reports which are env-overridden.
 *
 * All reads go through Civi::settings(), so CiviCRM's own resolution order
 * applies: env var (`global_name`) → $civicrm_setting → DB → default.
 * isOverridden() lets the settings form freeze env-managed fields.
 *
 * Secrets saved from the settings page are stored encrypted (Crypto); they
 * are decrypted here, and plain text (from the environment, or saved before
 * encryption) is read as it is.
 */
class Config {

  /** The SMS provider name: civicrm_sms_provider.name and the webhook's provider= value. */
  public const PROVIDER_NAME = 'com.blackbricksoftware.twiliosms';

  /** Configuration settings, in settings-form order. */
  public const SETTINGS = [
    'twiliosms_account_sid',
    'twiliosms_api_key_sid',
    'twiliosms_api_key_secret',
    'twiliosms_webhook_shared_key',
    'twiliosms_webhook_base_url',
    'twiliosms_status_callbacks',
    'twiliosms_allowed_recipients',
    'twiliosms_environment_lockdown',
    'twiliosms_test_mode',
  ];

  public const BOOLEAN_SETTINGS = [
    'twiliosms_status_callbacks',
    'twiliosms_environment_lockdown',
    'twiliosms_test_mode',
  ];

  /** Never shown back in the UI; stored encrypted when saved from it. */
  public const SECRET_SETTINGS = [
    'twiliosms_api_key_secret',
    'twiliosms_webhook_shared_key',
  ];

  /** Env var names, for messages that tell an admin what to set. */
  public const ENV = [
    'twiliosms_account_sid' => 'CIVICRM_TWILIOSMS_ACCOUNT_SID',
    'twiliosms_api_key_sid' => 'CIVICRM_TWILIOSMS_API_KEY_SID',
    'twiliosms_api_key_secret' => 'CIVICRM_TWILIOSMS_API_KEY_SECRET',
    'twiliosms_webhook_shared_key' => 'CIVICRM_TWILIOSMS_WEBHOOK_SHARED_KEY',
    'twiliosms_webhook_base_url' => 'CIVICRM_TWILIOSMS_WEBHOOK_BASE_URL',
    'twiliosms_status_callbacks' => 'CIVICRM_TWILIOSMS_STATUS_CALLBACKS',
    'twiliosms_allowed_recipients' => 'CIVICRM_TWILIOSMS_ALLOWED_RECIPIENTS',
    'twiliosms_environment_lockdown' => 'CIVICRM_TWILIOSMS_ENVIRONMENT_LOCKDOWN',
    'twiliosms_test_mode' => 'CIVICRM_TWILIOSMS_TEST_MODE',
  ];

  /**
   * A setting earlier versions had. Its stored values are deleted on upgrade
   * (CRM_Twiliosms_Upgrader), and System Status reports its environment
   * variable while that is still set.
   */
  public const RETIRED_SETTING = 'twiliosms_webhook_auth_token';
  public const RETIRED_ENV = 'CIVICRM_TWILIOSMS_WEBHOOK_AUTH_TOKEN';

  public function __construct(protected readonly Crypto $crypto) {}

  public function get(string $key): mixed {
    return \Civi::settings()->get($key);
  }

  public function isOverridden(string $key): bool {
    return \Civi::settings()->getMandatory($key) !== NULL;
  }

  public function isSecret(string $key): bool {
    return in_array($key, self::SECRET_SETTINGS, TRUE);
  }

  public function accountSid(): string {
    return $this->readString('twiliosms_account_sid');
  }

  public function apiKeySid(): string {
    return $this->readString('twiliosms_api_key_sid');
  }

  /**
   * @throws ConfigurationException when the stored secret cannot be decrypted
   */
  public function apiKeySecret(): string {
    return $this->readSecret('twiliosms_api_key_secret');
  }

  /**
   * Whether an API key secret is set (without decrypting it).
   */
  public function hasApiKeySecret(): bool {
    return $this->readString('twiliosms_api_key_secret') !== '';
  }

  /**
   * Site-wide API key credentials are complete: every provider sends with them.
   */
  public function siteCredentialsComplete(): bool {
    return $this->accountSid() !== '' && $this->apiKeySid() !== '' && $this->hasApiKeySecret();
  }

  /**
   * SharedKey secrets to check webhook signatures against. The setting may
   * hold several, separated by commas or whitespace, for rotation.
   *
   * @return string[]
   *
   * @throws ConfigurationException when the stored secret cannot be decrypted
   */
  public function webhookSharedKeys(): array {
    return preg_split('/[\s,]+/', $this->readSecret('twiliosms_webhook_shared_key'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
  }

  /**
   * Whether a webhook SharedKey secret is set (without decrypting it).
   */
  public function hasWebhookSharedKey(): bool {
    return $this->readString('twiliosms_webhook_shared_key') !== '';
  }

  /**
   * The public webhook base URL, without any query string or fragment; '' when unset.
   */
  public function webhookBaseUrl(): string {
    $url = $this->readString('twiliosms_webhook_base_url');
    $url = preg_replace('/[?#].*$/s', '', $url) ?? '';
    return rtrim($url, '/') === '' ? '' : $url;
  }

  /**
   * Whether the configured webhook base URL carried a query string (which is ignored).
   */
  public function webhookBaseUrlHasQuery(): bool {
    return str_contains($this->readString('twiliosms_webhook_base_url'), '?');
  }

  public function statusCallbacks(): bool {
    return $this->boolValue('twiliosms_status_callbacks');
  }

  /**
   * Split on commas, semicolons and line breaks only: an entry may contain
   * spaces ("+1 500 555 0006"), and splitting on them would turn its
   * country code into a prefix that matches everything.
   *
   * @return string[] entries as configured, trimmed (E.164 numbers or prefixes)
   */
  public function allowedRecipients(): array {
    $entries = array_map('trim', preg_split('/[,;\r\n]+/', $this->readString('twiliosms_allowed_recipients')) ?: []);
    return array_values(array_filter($entries, fn(string $entry): bool => $entry !== ''));
  }

  public function environmentLockdown(): bool {
    return $this->boolValue('twiliosms_environment_lockdown');
  }

  public function testMode(): bool {
    return $this->boolValue('twiliosms_test_mode');
  }

  /**
   * CiviCRM's own environment setting (Administer › System Settings ›
   * Debugging and Error Handling).
   */
  public function environment(): string {
    return (string) (\CRM_Core_Config::environment() ?: 'Production');
  }

  /**
   * Whether the non-production lockdown is in force right now.
   */
  public function lockdownActive(): bool {
    return $this->environmentLockdown() && $this->environment() !== 'Production';
  }

  /**
   * Whether an environment variable is set, even to an empty value. Its
   * value is not read.
   */
  public function envIsSet(string $name): bool {
    return getenv($name) !== FALSE;
  }

  protected function readString(string $key): string {
    $value = $this->get($key);
    return is_scalar($value) ? trim((string) $value) : '';
  }

  /**
   * @throws ConfigurationException
   */
  protected function readSecret(string $key): string {
    $value = $this->readString($key);
    if ($value === '') {
      return '';
    }
    return trim($this->crypto->decrypt($value, sprintf('The stored %s setting', $key)));
  }

  /**
   * The setting's declared default (settings/twiliosms.setting.php).
   */
  public function defaultValue(string $key): mixed {
    return \Civi::settings()->getDefault($key);
  }

  /**
   * Boolean coercion tolerant of env-sourced strings. An empty value (an env
   * var that is set but blank) means the setting's default. "0", "false",
   * "no" and "off" are off; any other value is on, so a mistyped value never
   * turns the lockdown or test mode off.
   */
  public function boolValue(string $key): bool {
    $value = $this->get($key);
    if (is_bool($value)) {
      return $value;
    }
    if (is_int($value)) {
      return $value !== 0;
    }
    $value = strtolower(trim((string) $value));
    if ($value === '') {
      return (bool) $this->defaultValue($key);
    }
    return !in_array($value, ['0', 'false', 'no', 'off'], TRUE);
  }

}
