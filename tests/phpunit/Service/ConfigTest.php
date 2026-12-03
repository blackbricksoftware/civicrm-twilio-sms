<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\Config;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ConfigurationException;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeConfig;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeCrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase {

  public static function booleans(): array {
    return [
      'bool true' => [TRUE, TRUE],
      'bool false' => [FALSE, FALSE],
      'int 1' => [1, TRUE],
      'int 0' => [0, FALSE],
      '"1"' => ['1', TRUE],
      '"0"' => ['0', FALSE],
      '"true"' => ['true', TRUE],
      '"FALSE"' => ['FALSE', FALSE],
      '"yes"' => ['yes', TRUE],
      '"no"' => ['no', FALSE],
      '"On"' => ['On', TRUE],
      '" off "' => [' off ', FALSE],
      'unrecognised value is on' => ['ture', TRUE],
    ];
  }

  #[DataProvider('booleans')]
  public function testBooleanValues(mixed $value, bool $expected): void {
    foreach (['twiliosms_environment_lockdown' => 'environmentLockdown', 'twiliosms_test_mode' => 'testMode', 'twiliosms_status_callbacks' => 'statusCallbacks'] as $setting => $method) {
      $config = new FakeConfig([$setting => $value]);
      $this->assertSame($expected, $config->$method(), $setting);
    }
  }

  public function testBlankBooleanMeansDefault(): void {
    $config = new FakeConfig([
      'twiliosms_environment_lockdown' => '',
      'twiliosms_status_callbacks' => ' ',
      'twiliosms_test_mode' => '',
    ]);
    $this->assertTrue($config->environmentLockdown());
    $this->assertTrue($config->statusCallbacks());
    $this->assertFalse($config->testMode());
  }

  public function testLockdownOnlyOutsideProduction(): void {
    $this->assertFalse((new FakeConfig([], 'Production'))->lockdownActive());
    $this->assertTrue((new FakeConfig([], 'Staging'))->lockdownActive());
    $this->assertFalse((new FakeConfig(['twiliosms_environment_lockdown' => 'off'], 'Staging'))->lockdownActive());
  }

  public function testSharedKeysSplitOnCommasAndWhitespace(): void {
    $this->assertSame(['first', 'second', 'third'], (new FakeConfig(['twiliosms_webhook_shared_key' => ' first , second third ']))->webhookSharedKeys());
    $this->assertSame([], (new FakeConfig(['twiliosms_webhook_shared_key' => '']))->webhookSharedKeys());
    $this->assertFalse((new FakeConfig())->hasWebhookSharedKey());
  }

  public function testEncryptedSecretsAreDecrypted(): void {
    $config = new FakeConfig([
      'twiliosms_api_key_secret' => FakeCrypto::token(' key-secret '),
      'twiliosms_webhook_shared_key' => FakeCrypto::token('first, second'),
    ]);
    $this->assertSame('key-secret', $config->apiKeySecret());
    $this->assertTrue($config->hasApiKeySecret());
    $this->assertSame(['first', 'second'], $config->webhookSharedKeys());
    $this->assertTrue($config->hasWebhookSharedKey());
  }

  public function testUndecryptableSecretIsAConfigurationError(): void {
    $config = new FakeConfig(['twiliosms_webhook_shared_key' => FakeCrypto::token('lost', 'old-key')]);
    // Presence is known without decrypting.
    $this->assertTrue($config->hasWebhookSharedKey());
    $this->expectException(ConfigurationException::class);
    $this->expectExceptionMessage('twiliosms_webhook_shared_key setting is encrypted with a key this site does not have');
    $config->webhookSharedKeys();
  }

  public function testSiteCredentialsCompleteNeedsAllThree(): void {
    $this->assertFalse((new FakeConfig(['twiliosms_account_sid' => 'AC1', 'twiliosms_api_key_sid' => 'SK1']))->siteCredentialsComplete());
    $this->assertTrue((new FakeConfig(['twiliosms_account_sid' => 'AC1', 'twiliosms_api_key_sid' => 'SK1', 'twiliosms_api_key_secret' => 's']))->siteCredentialsComplete());
    // An encrypted secret counts as set, whether or not it can be decrypted.
    $this->assertTrue((new FakeConfig(['twiliosms_account_sid' => 'AC1', 'twiliosms_api_key_sid' => 'SK1', 'twiliosms_api_key_secret' => FakeCrypto::token('s', 'old-key')]))->siteCredentialsComplete());
  }

  public function testSettingListsHaveNoRetiredSetting(): void {
    foreach ([Config::SETTINGS, Config::SECRET_SETTINGS, array_keys(Config::ENV)] as $list) {
      $this->assertNotContains(Config::RETIRED_SETTING, $list);
    }
    $this->assertSame(['twiliosms_api_key_secret', 'twiliosms_webhook_shared_key'], Config::SECRET_SETTINGS);
  }

  public function testWebhookBaseUrlDropsQueryAndFragment(): void {
    $config = new FakeConfig(['twiliosms_webhook_base_url' => 'https://proxy.example.org/sms?provider=x#frag']);
    $this->assertSame('https://proxy.example.org/sms', $config->webhookBaseUrl());
    $this->assertTrue($config->webhookBaseUrlHasQuery());
    $this->assertSame('', (new FakeConfig(['twiliosms_webhook_base_url' => ' / ']))->webhookBaseUrl());
  }

}
