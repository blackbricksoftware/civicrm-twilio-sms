<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake;

/**
 * Stands in for CiviCRM's crypto.token service (Civi\Crypto\CryptoToken),
 * with its token format and its rules for plain text, key lookup and
 * re-keying. Only the cipher differs: the "ciphertext" is the plain text
 * itself, so tokens are predictable (self::format()).
 */
class FakeCryptoToken {

  private const DELIM = "\x02";
  private const FMT_QUERY = 'CTK?';

  public function __construct(private readonly FakeCryptoRegistry $registry) {}

  /**
   * The token this service makes for $plain encrypted with key $keyId.
   */
  public static function format(string $plain, string $keyId): string {
    return self::DELIM . self::FMT_QUERY . http_build_query([
      'k' => $keyId,
      't' => rtrim(strtr(base64_encode($plain), '+/', '-_'), '='),
    ]);
  }

  public function isPlainText(mixed $plainText): bool {
    return is_string($plainText) && ($plainText === '' || $plainText[0] !== self::DELIM);
  }

  /**
   * @param string|string[] $keyIdOrTag
   */
  public function encrypt(string $plainText, string|array $keyIdOrTag): string {
    $key = $this->registry->findKey($keyIdOrTag);
    if ($key['suite'] === 'plain') {
      if (!$this->isPlainText($plainText)) {
        throw new \RuntimeException('Cannot use plaintext encoding for data with reserved delimiter.');
      }
      return $plainText;
    }
    return self::format($plainText, $key['id']);
  }

  /**
   * @param string|string[] $keyIdOrTag acceptable keys; '*' for any
   */
  public function decrypt(string $token, string|array $keyIdOrTag = '*'): string {
    $keyIdOrTag = (array) $keyIdOrTag;
    if ($this->isPlainText($token)) {
      if (in_array('*', $keyIdOrTag, TRUE) || in_array('plain', $keyIdOrTag, TRUE)) {
        return $token;
      }
      throw new \RuntimeException('Cannot decrypt token. Unexpected key: plain');
    }
    $tokenData = $this->parse($token);
    $key = $this->registry->findKey($tokenData['k']);
    if (!in_array('*', $keyIdOrTag, TRUE) && !in_array($tokenData['k'], $keyIdOrTag, TRUE) && !array_intersect($keyIdOrTag, $key['tags'])) {
      throw new \RuntimeException('Cannot decrypt token. Unexpected key: ' . $tokenData['k']);
    }
    return $tokenData['t'];
  }

  /**
   * As CryptoToken::rekey(): NULL when plain text has no key to be encrypted
   * with, when a token already uses the current key, and also when a token's
   * key is not among the keys with $keyTag.
   */
  public function rekey(string $oldToken, string $keyTag): ?string {
    $sourceKeys = $this->registry->findKeysByTag($keyTag);
    $targetKey = array_shift($sourceKeys);
    if ($this->isPlainText($oldToken)) {
      if ($targetKey['suite'] === 'plain') {
        return NULL;
      }
    }
    else {
      $tokenData = $this->parse($oldToken);
      if ($tokenData['k'] === $targetKey['id'] || !isset($sourceKeys[$tokenData['k']])) {
        return NULL;
      }
    }
    return $this->encrypt($this->decrypt($oldToken), $targetKey['id']);
  }

  /**
   * @return array{k: string, t: string}
   */
  public function parse(string $token): array {
    if (substr($token, 1, 4) !== self::FMT_QUERY) {
      throw new \RuntimeException('Cannot decrypt token. Invalid format.');
    }
    parse_str(substr($token, 5), $tokenData);
    return [
      'k' => (string) ($tokenData['k'] ?? ''),
      't' => (string) base64_decode(strtr((string) ($tokenData['t'] ?? ''), '-_', '+/'), TRUE),
    ];
  }

}
