<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\ConfigurationException;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\Crypto;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeCrypto;
use PHPUnit\Framework\TestCase;

/**
 * Crypto against stand-ins that follow the rules of CiviCRM's crypto.token
 * and crypto.registry services: which key it asks for, and how their
 * answers and errors come back.
 */
final class CryptoTest extends TestCase {

  public function testEncryptsWithTheCurrentCredentialKey(): void {
    // The site also has a SIGN key, which must not be used for secrets.
    $crypto = new FakeCrypto('key2', ['key2', 'key1']);
    $this->assertSame(FakeCrypto::token('secret', 'key2'), $crypto->encrypt('secret'));
    $this->assertSame('', $crypto->encrypt(''));
    $this->assertSame(FakeCrypto::token('secret', 'key1'), $crypto->encrypt(FakeCrypto::token('secret', 'key1')), 'a token is not encrypted again');
  }

  public function testWithoutCredentialKeyValuesStayPlain(): void {
    $crypto = new FakeCrypto(NULL, []);
    $this->assertFalse($crypto->canEncrypt());
    $this->assertSame('secret', $crypto->encrypt('secret'));
    $this->assertNull($crypto->rekey('secret'));
  }

  public function testCanEncrypt(): void {
    $this->assertTrue((new FakeCrypto())->canEncrypt());
    $broken = new class() extends Crypto {

      protected function cryptoRegistry(): object {
        throw new \RuntimeException('no registry');
      }

    };
    $this->assertFalse($broken->canEncrypt());
  }

  public function testIsEncrypted(): void {
    $crypto = new FakeCrypto();
    $this->assertFalse($crypto->isEncrypted(''));
    $this->assertFalse($crypto->isEncrypted('secret'));
    $this->assertTrue($crypto->isEncrypted(FakeCrypto::token('secret')));
    $this->assertTrue($crypto->isEncrypted("\x02broken"));
  }

  public function testDecrypt(): void {
    $crypto = new FakeCrypto('key2', ['key2', 'key1']);
    $this->assertSame('secret', $crypto->decrypt('secret', 'The value'));
    $this->assertSame('secret', $crypto->decrypt(FakeCrypto::token('secret', 'key2'), 'The value'));
    $this->assertSame('secret', $crypto->decrypt(FakeCrypto::token('secret', 'key1'), 'The value'), 'an older key still decrypts');
  }

  public function testUndecryptableValueIsAConfigurationError(): void {
    $crypto = new FakeCrypto('key2', ['key2']);
    foreach ([FakeCrypto::token('secret', 'key1'), "\x02broken"] as $token) {
      try {
        $crypto->decrypt($token, 'The stored value');
        $this->fail('Expected ConfigurationException');
      }
      catch (ConfigurationException $e) {
        $this->assertStringStartsWith('The stored value is encrypted with a key this site does not have (CIVICRM_CRED_KEYS)', $e->getMessage());
        $this->assertInstanceOf(\Throwable::class, $e->getPrevious());
        $this->assertStringNotContainsString('secret', $e->getMessage());
      }
    }
  }

  public function testRekey(): void {
    $crypto = new FakeCrypto('key2', ['key2', 'key1']);
    $this->assertSame(FakeCrypto::token('plain', 'key2'), $crypto->rekey('plain'));
    $this->assertSame(FakeCrypto::token('old', 'key2'), $crypto->rekey(FakeCrypto::token('old', 'key1')));
    $this->assertNull($crypto->rekey(FakeCrypto::token('current', 'key2')));
    // As in CiviCRM: a token whose key is not configured is left alone,
    // without an error (StoredSecrets checks whether it can be read).
    $this->assertNull($crypto->rekey(FakeCrypto::token('lost', 'key0')));
  }

  public function testRekeyToPlainTextDecrypts(): void {
    // A site that stopped encrypting (CIVICRM_CRED_KEYS="plain key1").
    $this->assertSame('old', (new FakeCrypto(NULL, ['key1']))->rekey(FakeCrypto::token('old', 'key1')));
  }

  public function testRekeyOfMalformedTokenThrows(): void {
    $this->expectException(\Throwable::class);
    (new FakeCrypto())->rekey("\x02broken");
  }

}
