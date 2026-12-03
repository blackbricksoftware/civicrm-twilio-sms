<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\Crypto;

/**
 * The extension's Crypto class, unchanged, on top of stand-ins for
 * CiviCRM's crypto.token and crypto.registry services that follow their
 * rules (FakeCryptoToken, FakeCryptoRegistry). Tokens have CiviCRM's shape
 * (chr(2), "CTK?", the key ID, the text) but the text is only
 * base64-encoded: see self::token().
 */
class FakeCrypto extends Crypto {

  public readonly FakeCryptoRegistry $registry;

  /**
   * @param string|null $key the current CRED key ID; NULL for a site without
   *   one, where values stay plain text
   * @param string[] $keys every CRED key ID the site has, the current one
   *   included; tokens made with any other key cannot be decrypted
   */
  public function __construct(?string $key = 'key1', array $keys = ['key1']) {
    $this->registry = new FakeCryptoRegistry($key, $keys);
  }

  public static function token(string $plain, string $key = 'key1'): string {
    return FakeCryptoToken::format($plain, $key);
  }

  protected function cryptoToken(): object {
    return new FakeCryptoToken($this->registry);
  }

  protected function cryptoRegistry(): object {
    return $this->registry;
  }

}
