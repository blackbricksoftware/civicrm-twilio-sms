<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * The secrets this extension keeps in the database, and their encryption
 * with CiviCRM's credential key (Crypto):
 *  - the twiliosms_api_key_secret and twiliosms_webhook_shared_key
 *    settings, as stored in the database (a value the environment supplies
 *    is never stored);
 *  - the Password of this provider's civicrm_sms_provider rows.
 *
 * Rows of other SMS providers are never read or changed.
 */
class StoredSecrets {

  public function __construct(
    private readonly Crypto $crypto,
    private readonly SettingsStore $settings,
    private readonly ProviderRows $rows,
  ) {}

  /**
   * For hook_civicrm_pre on SmsProvider: the encrypted password to save
   * instead of the plain text in $params, or NULL to leave $params as they
   * are (another provider's row, no password given, already encrypted, or
   * nothing to encrypt with).
   *
   * @param string $action create, edit or delete
   * @param int|null $id the row being edited
   * @param array $params the values being saved
   */
  public function passwordToSave(string $action, ?int $id, array $params): ?string {
    if (!in_array($action, ['create', 'edit'], TRUE) || !isset($params['password']) || !is_string($params['password'])) {
      return NULL;
    }
    $password = $params['password'];
    if (trim($password) === '' || $this->crypto->isEncrypted($password)) {
      return NULL;
    }
    if (array_key_exists('name', $params)) {
      $ours = $params['name'] === Config::PROVIDER_NAME;
    }
    else {
      $ours = $action === 'edit' && $id !== NULL && $id > 0 && $this->rows->storedPassword($id) !== NULL;
    }
    if (!$ours) {
      return NULL;
    }
    $token = $this->crypto->encrypt($password);
    return $token === $password ? NULL : $token;
  }

  /**
   * The plain-text password to show on CiviCRM's SMS provider form for row
   * $id, or NULL when the stored value is not encrypted or the row is not
   * this provider's (the form then shows what is stored, as it always has).
   *
   * @throws ConfigurationException when the stored password cannot be decrypted
   */
  public function passwordForForm(int $id): ?string {
    $stored = $id > 0 ? $this->rows->storedPassword($id) : NULL;
    if ($stored === NULL || !$this->crypto->isEncrypted($stored)) {
      return NULL;
    }
    return $this->crypto->decrypt($stored, 'The provider\'s stored Password');
  }

  /**
   * post_change callback of the secret settings
   * (settings/twiliosms.setting.php): CiviCRM calls it after any write of
   * the setting (the settings page, the Setting API,
   * Civi::settings()->set()), and a value saved in plain text is stored
   * again, encrypted. Storing the token calls this once more, with nothing
   * left to do.
   *
   * Built directly rather than taken from the container, which may not have
   * this version's services while an upgrade runs.
   *
   * @param mixed $oldValue
   * @param mixed $newValue the value just saved
   * @param array $metadata the setting's definition
   * @param int|string|null $domainId the domain it was saved for
   */
  public static function onSecretSettingChange(mixed $oldValue, mixed $newValue, array $metadata, int|string|null $domainId): void {
    $key = (string) ($metadata['name'] ?? '');
    try {
      (new self(new Crypto(), new SettingsStore(), new ProviderRows()))->encryptSaved($key, (int) $domainId, $newValue);
    }
    catch (\Throwable $e) {
      // The value is already saved. Leave it as it is, rather than fail the
      // save: System Status lists secrets stored in plain text.
      (new Log())->warning('could not encrypt the {setting} setting: {error}', [
        'setting' => $key,
        'error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Stores $value, just saved in plain text as secret setting $key of
   * $domainId, encrypted. Nothing changes for another setting, an empty or
   * already encrypted value, or a site without a CRED key.
   *
   * @return bool whether the encrypted value was stored
   */
  public function encryptSaved(string $key, int $domainId, mixed $value): bool {
    if (!in_array($key, Config::SECRET_SETTINGS, TRUE) || !is_string($value)) {
      return FALSE;
    }
    $value = trim($value);
    if ($value === '' || $this->crypto->isEncrypted($value)) {
      return FALSE;
    }
    $token = $this->crypto->encrypt($value);
    if ($token === $value) {
      return FALSE;
    }
    $this->settings->store($domainId, $key, $token);
    return TRUE;
  }

  /**
   * Encrypts the secrets still stored in plain text, including a value
   * stored underneath one the environment supplies (only the database is
   * read and written). Values already encrypted are left alone, so running
   * this again changes nothing. Without a CRED key there is nothing to
   * encrypt with and nothing changes.
   *
   * @return array{settings: string[], providers: int} what was encrypted
   */
  public function encryptStored(): array {
    $result = ['settings' => [], 'providers' => 0];
    $domains = $this->settings->domainIds();
    foreach (Config::SECRET_SETTINGS as $key) {
      foreach ($domains as $domainId) {
        $stored = $this->settings->stored($domainId, $key);
        if (!is_string($stored) || trim($stored) === '' || $this->crypto->isEncrypted($stored)) {
          continue;
        }
        $token = $this->crypto->encrypt($stored);
        if ($token !== $stored) {
          $this->settings->store($domainId, $key, $token);
          $result['settings'][] = $this->settingLabel($key, $domainId, $domains);
        }
      }
    }
    foreach ($this->rows->allDomains() as $id => $row) {
      if ($row->password === '' || $this->crypto->isEncrypted($row->password)) {
        continue;
      }
      $token = $this->crypto->encrypt($row->password);
      if ($token !== $row->password) {
        $this->rows->setStoredPassword($id, $token);
        $result['providers']++;
      }
    }
    return $result;
  }

  /**
   * For hook_civicrm_cryptoRotateKey: re-encrypts every stored secret with
   * the current CRED key (plain text included, when there is one).
   *
   * @return array{settings: string[], providers: int, failed: string[], overrides: string[]}
   *   settings and providers re-keyed; values that cannot be decrypted with
   *   the site's keys (malformed, or encrypted with a key no longer
   *   configured), which are left as they are; and settings whose encrypted
   *   value comes from the environment, which cannot be changed here
   */
  public function rekey(): array {
    $result = ['settings' => [], 'providers' => 0, 'failed' => [], 'overrides' => []];
    $domains = $this->settings->domainIds();
    foreach (Config::SECRET_SETTINGS as $key) {
      $override = $this->settings->override($key);
      if (is_string($override) && $this->crypto->isEncrypted(trim($override))) {
        $result['overrides'][] = $key;
      }
      foreach ($domains as $domainId) {
        $stored = $this->settings->stored($domainId, $key);
        if (!is_string($stored) || trim($stored) === '') {
          continue;
        }
        $label = $this->settingLabel($key, $domainId, $domains);
        try {
          $token = $this->rekeyed(trim($stored));
        }
        catch (\Throwable $e) {
          $result['failed'][] = $label;
          continue;
        }
        if ($token !== NULL) {
          $this->settings->store($domainId, $key, $token);
          $result['settings'][] = $label;
        }
      }
    }
    foreach ($this->rows->allDomains() as $id => $row) {
      if ($row->password === '') {
        continue;
      }
      try {
        $token = $this->rekeyed($row->password);
      }
      catch (\Throwable $e) {
        $result['failed'][] = sprintf('the Password of SMS provider id %d', $id);
        continue;
      }
      if ($token !== NULL) {
        $this->rows->setStoredPassword($id, $token);
        $result['providers']++;
      }
    }
    return $result;
  }

  /**
   * Secrets stored in the database in plain text: secret settings (in any
   * domain, including a value stored underneath one the environment
   * supplies), and the Password of rows whose Username is an API key SID.
   * Placeholder credentials are not secrets and are not listed; rows with
   * an Account SID as Username are reported on their own (SystemStatus).
   *
   * @return array{settings: string[], providers: ProviderRow[]}
   */
  public function plaintext(): array {
    $result = ['settings' => [], 'providers' => []];
    $domains = $this->settings->domainIds();
    foreach (Config::SECRET_SETTINGS as $key) {
      foreach ($domains as $domainId) {
        $stored = $this->settings->stored($domainId, $key);
        if (is_string($stored) && trim($stored) !== '' && !$this->crypto->isEncrypted(trim($stored))) {
          $result['settings'][] = $key;
          break;
        }
      }
    }
    foreach ($this->rows->allDomains() as $id => $row) {
      if ($row->password !== '' && str_starts_with($row->username, 'SK') && !$this->crypto->isEncrypted($row->password)) {
        $result['providers'][$id] = $row;
      }
    }
    return $result;
  }

  public function canEncrypt(): bool {
    return $this->crypto->canEncrypt();
  }

  /**
   * Deletes the stored values of settings this version no longer has.
   */
  public function deleteRetiredSettings(): void {
    $this->settings->deleteEverywhere(Config::RETIRED_SETTING);
  }

  /**
   * $value re-encrypted with the current CRED key, or NULL when it stays as
   * it is.
   *
   * @throws \Throwable when $value cannot be decrypted. CiviCRM's rekey()
   *   leaves a token whose key is no longer configured unchanged, without an
   *   error, so a token it leaves alone is decrypted here to find out.
   */
  private function rekeyed(#[\SensitiveParameter] string $value): ?string {
    $token = $this->crypto->rekey($value);
    if ($token === NULL && $this->crypto->isEncrypted($value)) {
      $this->crypto->decrypt($value, 'A stored secret');
    }
    return $token;
  }

  /**
   * @param int[] $domains
   */
  private function settingLabel(string $key, int $domainId, array $domains): string {
    return count($domains) > 1 ? sprintf('%s (domain %d)', $key, $domainId) : $key;
  }

}
