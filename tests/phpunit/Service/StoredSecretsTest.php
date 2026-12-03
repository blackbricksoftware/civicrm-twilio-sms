<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\Config;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ConfigurationException;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRow;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\StoredSecrets;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeCrypto;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeProviderRows;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeSettingsStore;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\Sids;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StoredSecretsTest extends TestCase {

  private const PROVIDER = 'com.blackbricksoftware.twiliosms';

  private FakeSettingsStore $settings;
  private FakeProviderRows $rows;

  private function secrets(?FakeCrypto $crypto = NULL, array $stored = [1 => []], array $overrides = [], ProviderRow ...$rows): StoredSecrets {
    $this->settings = new FakeSettingsStore($stored, $overrides);
    $this->rows = new FakeProviderRows(...$rows);
    return new StoredSecrets($crypto ?? new FakeCrypto(), $this->settings, $this->rows);
  }

  private static function row(int $id, string $username, string $password, bool $active = TRUE): ProviderRow {
    return ProviderRow::fromArray(['id' => $id, 'title' => "Line $id", 'username' => $username, 'password' => $password, 'api_params' => 'From=+15005550006', 'is_active' => $active]);
  }

  #[DataProvider('saves')]
  public function testPasswordToSave(string $action, ?int $id, array $params, ?string $expected): void {
    $secrets = $this->secrets(NULL, [1 => []], [], self::row(3, Sids::API_KEY, FakeCrypto::token('old')));
    $this->assertSame($expected, $secrets->passwordToSave($action, $id, $params));
  }

  public static function saves(): array {
    return [
      'new row of this provider' => ['create', NULL, ['name' => self::PROVIDER, 'password' => 'secret'], FakeCrypto::token('secret')],
      'edited row of this provider' => ['edit', 3, ['name' => self::PROVIDER, 'password' => 'secret'], FakeCrypto::token('secret')],
      'edit without the name, row of this provider' => ['edit', 3, ['password' => 'secret'], FakeCrypto::token('secret')],
      'edit without the name, row of another provider' => ['edit', 4, ['password' => 'secret'], NULL],
      'row of another provider' => ['create', NULL, ['name' => 'org.example.sms', 'password' => 'secret'], NULL],
      'row renamed to another provider' => ['edit', 3, ['name' => 'org.example.sms', 'password' => 'secret'], NULL],
      'already encrypted' => ['edit', 3, ['name' => self::PROVIDER, 'password' => FakeCrypto::token('secret')], NULL],
      'no password given' => ['edit', 3, ['name' => self::PROVIDER, 'is_active' => 0], NULL],
      'empty password' => ['edit', 3, ['name' => self::PROVIDER, 'password' => ''], NULL],
      'delete' => ['delete', 3, ['name' => self::PROVIDER, 'password' => 'secret'], NULL],
    ];
  }

  public function testPasswordToSaveWithoutCredentialKey(): void {
    $secrets = $this->secrets(new FakeCrypto(NULL, []));
    $this->assertNull($secrets->passwordToSave('create', NULL, ['name' => self::PROVIDER, 'password' => 'secret']));
  }

  public function testPasswordForForm(): void {
    $secrets = $this->secrets(NULL, [1 => []], [], self::row(3, Sids::API_KEY, FakeCrypto::token('secret')), self::row(5, Sids::API_KEY, 'plain'));
    $this->assertSame('secret', $secrets->passwordForForm(3));
    $this->assertNull($secrets->passwordForForm(5), 'plain text is shown as stored');
    $this->assertNull($secrets->passwordForForm(4), 'another provider\'s row');
    $this->assertNull($secrets->passwordForForm(0));
  }

  public function testPasswordForFormUndecryptable(): void {
    $secrets = $this->secrets(new FakeCrypto('key2', ['key2']), [1 => []], [], self::row(3, Sids::API_KEY, FakeCrypto::token('secret', 'key1')));
    $this->expectException(ConfigurationException::class);
    $this->expectExceptionMessage('The provider\'s stored Password is encrypted with a key this site does not have');
    $secrets->passwordForForm(3);
  }

  public function testEncryptStored(): void {
    $secrets = $this->secrets(NULL, [
      1 => ['twiliosms_api_key_secret' => 'key-secret', 'twiliosms_webhook_shared_key' => FakeCrypto::token('shared')],
      2 => ['twiliosms_webhook_shared_key' => 'shared-2'],
    ], [], self::row(3, Sids::API_KEY, 'row-secret'), self::row(4, Sids::API_KEY, FakeCrypto::token('done')), self::row(5, '-', ''));

    $result = $secrets->encryptStored();
    $this->assertSame(['twiliosms_api_key_secret (domain 1)', 'twiliosms_webhook_shared_key (domain 2)'], $result['settings']);
    $this->assertSame(1, $result['providers']);
    $this->assertSame(FakeCrypto::token('key-secret'), $this->settings->stored[1]['twiliosms_api_key_secret']);
    $this->assertSame(FakeCrypto::token('shared'), $this->settings->stored[1]['twiliosms_webhook_shared_key']);
    $this->assertSame(FakeCrypto::token('shared-2'), $this->settings->stored[2]['twiliosms_webhook_shared_key']);
    $this->assertSame([3 => FakeCrypto::token('row-secret')], $this->rows->passwordWrites);

    // Running it again changes nothing.
    $writes = count($this->settings->writes);
    $this->assertSame(['settings' => [], 'providers' => 0], $secrets->encryptStored());
    $this->assertCount($writes, $this->settings->writes);
    $this->assertCount(1, $this->rows->passwordWrites);
  }

  /**
   * A value stored in the database underneath one the environment supplies
   * is encrypted too; the environment's value is neither read nor changed.
   */
  public function testEncryptStoredIncludesAValueUnderneathTheEnvironments(): void {
    $secrets = $this->secrets(NULL, [1 => ['twiliosms_api_key_secret' => 'older-value']], ['twiliosms_api_key_secret' => 'from-env']);
    $this->assertSame(['twiliosms_api_key_secret'], $secrets->encryptStored()['settings']);
    $this->assertSame(FakeCrypto::token('older-value'), $this->settings->stored[1]['twiliosms_api_key_secret']);
    $this->assertSame(['twiliosms_api_key_secret' => 'from-env'], $this->settings->overrides);
    $this->assertSame([], $secrets->plaintext()['settings']);
  }

  public function testEncryptStoredWithoutCredentialKeyChangesNothing(): void {
    $secrets = $this->secrets(new FakeCrypto(NULL, []), [1 => ['twiliosms_api_key_secret' => 'key-secret']], [], self::row(3, Sids::API_KEY, 'row-secret'));
    $this->assertSame(['settings' => [], 'providers' => 0], $secrets->encryptStored());
    $this->assertSame([], $this->settings->writes);
    $this->assertSame([], $this->rows->passwordWrites);
  }

  public function testRekey(): void {
    $crypto = new FakeCrypto('key2', ['key2', 'key1']);
    $secrets = $this->secrets($crypto, [
      1 => ['twiliosms_api_key_secret' => FakeCrypto::token('key-secret', 'key1'), 'twiliosms_webhook_shared_key' => FakeCrypto::token('shared', 'key2')],
    ], [], self::row(3, Sids::API_KEY, FakeCrypto::token('row-secret', 'key1')), self::row(4, Sids::API_KEY, 'plain'), self::row(5, Sids::API_KEY, FakeCrypto::token('current', 'key2')), self::row(6, '-', ''));

    $result = $secrets->rekey();
    $this->assertSame(['twiliosms_api_key_secret'], $result['settings']);
    $this->assertSame(2, $result['providers'], 'the old token and the plain text');
    $this->assertSame([], $result['failed']);
    $this->assertSame(FakeCrypto::token('key-secret', 'key2'), $this->settings->stored[1]['twiliosms_api_key_secret']);
    $this->assertSame([3 => FakeCrypto::token('row-secret', 'key2'), 4 => FakeCrypto::token('plain', 'key2')], $this->rows->passwordWrites);

    $this->assertSame(['settings' => [], 'providers' => 0, 'failed' => [], 'overrides' => []], $secrets->rekey());
  }

  public function testRekeyReportsWhatItCannotChange(): void {
    $secrets = $this->secrets(new FakeCrypto('key2', ['key2']), [
      1 => ['twiliosms_webhook_shared_key' => "\x02broken"],
    ], ['twiliosms_api_key_secret' => FakeCrypto::token('env-secret', 'key1')], self::row(3, Sids::API_KEY, "\x02broken"));
    $result = $secrets->rekey();
    $this->assertSame(['twiliosms_api_key_secret'], $result['overrides']);
    $this->assertSame(['twiliosms_webhook_shared_key', 'the Password of SMS provider id 3'], $result['failed']);
    $this->assertSame([], $this->settings->writes);
    $this->assertSame([], $this->rows->passwordWrites);
  }

  /**
   * CiviCRM's rekey() leaves a token whose key is no longer configured as it
   * is, without an error; such a value cannot be read and is reported.
   */
  public function testRekeyReportsValuesEncryptedWithAKeyNoLongerConfigured(): void {
    $secrets = $this->secrets(new FakeCrypto('key2', ['key2']), [
      1 => ['twiliosms_api_key_secret' => FakeCrypto::token('key-secret', 'key1'), 'twiliosms_webhook_shared_key' => FakeCrypto::token('shared', 'key2')],
    ], [], self::row(3, Sids::API_KEY, FakeCrypto::token('row-secret', 'key1')), self::row(4, Sids::API_KEY, FakeCrypto::token('current', 'key2')));
    $result = $secrets->rekey();
    $this->assertSame(['twiliosms_api_key_secret', 'the Password of SMS provider id 3'], $result['failed']);
    $this->assertSame([], $result['settings'], 'a value already encrypted with the current key is not reported');
    $this->assertSame(0, $result['providers']);
    $this->assertSame([], $this->settings->writes);
    $this->assertSame([], $this->rows->passwordWrites);
  }

  public function testEncryptSaved(): void {
    $secrets = $this->secrets(NULL, [1 => [], 2 => []]);
    $this->assertTrue($secrets->encryptSaved('twiliosms_webhook_shared_key', 2, ' shared '));
    $this->assertSame([[2, 'twiliosms_webhook_shared_key', FakeCrypto::token('shared')]], $this->settings->writes);

    // Storing the token calls the callback again, which has nothing to do.
    $this->assertFalse($secrets->encryptSaved('twiliosms_webhook_shared_key', 2, FakeCrypto::token('shared')));
    $this->assertCount(1, $this->settings->writes);
  }

  #[DataProvider('savesLeftAlone')]
  public function testEncryptSavedLeavesValueAlone(string $key, mixed $value, ?FakeCrypto $crypto = NULL): void {
    $secrets = $this->secrets($crypto);
    $this->assertFalse($secrets->encryptSaved($key, 1, $value));
    $this->assertSame([], $this->settings->writes);
  }

  public static function savesLeftAlone(): array {
    return [
      'not a secret setting' => ['twiliosms_api_key_sid', Sids::API_KEY],
      'empty' => ['twiliosms_api_key_secret', ''],
      'blank' => ['twiliosms_api_key_secret', '  '],
      'cleared' => ['twiliosms_api_key_secret', NULL],
      'already encrypted' => ['twiliosms_api_key_secret', FakeCrypto::token('key-secret')],
      'no credential key' => ['twiliosms_api_key_secret', 'key-secret', new FakeCrypto(NULL, [])],
    ];
  }

  public function testPlaintext(): void {
    $secrets = $this->secrets(NULL, [
      1 => ['twiliosms_api_key_secret' => FakeCrypto::token('key-secret')],
      2 => ['twiliosms_webhook_shared_key' => 'shared'],
    ], [],
      self::row(3, Sids::API_KEY, 'row-secret'),
      self::row(4, Sids::API_KEY, FakeCrypto::token('done')),
      self::row(5, '-', '-'),
      self::row(6, Sids::API_KEY, 'inactive-secret', FALSE),
    );
    $result = $secrets->plaintext();
    $this->assertSame(['twiliosms_webhook_shared_key'], $result['settings']);
    $this->assertSame([3, 6], array_keys($result['providers']));
  }

  public function testDeleteRetiredSettings(): void {
    $secrets = $this->secrets(NULL, [1 => [Config::RETIRED_SETTING => 'x', 'twiliosms_api_key_secret' => 'y'], 2 => [Config::RETIRED_SETTING => 'z']]);
    $secrets->deleteRetiredSettings();
    $this->assertSame([Config::RETIRED_SETTING], $this->settings->deleted);
    $this->assertSame([1 => ['twiliosms_api_key_secret' => 'y'], 2 => []], $this->settings->stored);
  }

}
