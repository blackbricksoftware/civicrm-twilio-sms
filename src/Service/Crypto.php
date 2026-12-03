<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * Encrypts the secrets this extension stores in the database with CiviCRM's
 * credential key (the "CRED" keys of CIVICRM_CRED_KEYS), the way CiviCRM
 * stores the SMTP password: Civi::service('crypto.token').
 *
 * An encrypted value is a token that starts with chr(2); anything else is
 * plain text and reads back unchanged, so values from the environment and
 * values saved before encryption keep working. A site without a CRED key
 * stores plain text: encrypt() then returns its input.
 */
class Crypto {

  /** The CiviCRM key tag secrets are encrypted with. */
  public const KEY_TAG = 'CRED';

  public function encrypt(#[\SensitiveParameter] string $plain): string {
    if ($plain === '' || $this->isEncrypted($plain)) {
      return $plain;
    }
    return (string) $this->cryptoToken()->encrypt($plain, self::KEY_TAG);
  }

  /**
   * @param string $what names the value in the error message, e.g. "The
   *   provider's Password"
   *
   * @throws ConfigurationException when $value is a token this site cannot
   *   decrypt (for example, its key is no longer in CIVICRM_CRED_KEYS)
   */
  public function decrypt(#[\SensitiveParameter] string $value, string $what): string {
    if (!$this->isEncrypted($value)) {
      return $value;
    }
    try {
      return (string) $this->cryptoToken()->decrypt($value);
    }
    catch (\Throwable $e) {
      throw self::unreadable($what, $e);
    }
  }

  public function isEncrypted(#[\SensitiveParameter] string $value): bool {
    return $value !== '' && !$this->cryptoToken()->isPlainText($value);
  }

  /**
   * $value encrypted with the current CRED key, or NULL when it is left as
   * it is. Plain text is encrypted when the site has a CRED key. As in
   * CiviCRM's CryptoToken::rekey(), NULL is also returned, without an error,
   * for a token whose key is not among the CRED keys: whether such a value
   * can still be read is for the caller to check (StoredSecrets::rekey()).
   */
  public function rekey(#[\SensitiveParameter] string $value): ?string {
    $new = $this->cryptoToken()->rekey($value, self::KEY_TAG);
    return $new === NULL ? NULL : (string) $new;
  }

  /**
   * Whether the site has a CRED key, so that encrypt() actually encrypts.
   */
  public function canEncrypt(): bool {
    try {
      return $this->cryptoRegistry()->findKey(self::KEY_TAG)['suite'] !== 'plain';
    }
    catch (\Throwable $e) {
      return FALSE;
    }
  }

  public static function unreadable(string $what, ?\Throwable $previous = NULL): ConfigurationException {
    return new ConfigurationException(sprintf(
      '%s is encrypted with a key this site does not have (CIVICRM_CRED_KEYS), so it cannot be read: restore that key, or enter the value again.',
      $what,
    ), 0, $previous);
  }

  /**
   * @return \Civi\Crypto\CryptoToken
   */
  protected function cryptoToken(): object {
    return \Civi::service('crypto.token');
  }

  /**
   * @return \Civi\Crypto\CryptoRegistry
   */
  protected function cryptoRegistry(): object {
    return \Civi::service('crypto.registry');
  }

}
