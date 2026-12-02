<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeConfig;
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

  public function testSecretListsSplitOnCommasAndWhitespace(): void {
    $config = new FakeConfig([
      'twiliosms_webhook_auth_token' => ' first , second third ',
      'twiliosms_webhook_shared_key' => '',
    ]);
    $this->assertSame(['first', 'second', 'third'], $config->webhookAuthTokens());
    $this->assertSame([], $config->webhookSharedKeys());
  }

  public function testSiteCredentialsCompleteNeedsAllThree(): void {
    $this->assertFalse((new FakeConfig(['twiliosms_account_sid' => 'AC1', 'twiliosms_api_key_sid' => 'SK1']))->siteCredentialsComplete());
    $this->assertTrue((new FakeConfig(['twiliosms_account_sid' => 'AC1', 'twiliosms_api_key_sid' => 'SK1', 'twiliosms_api_key_secret' => 's']))->siteCredentialsComplete());
  }

  public function testWebhookBaseUrlDropsQueryAndFragment(): void {
    $config = new FakeConfig(['twiliosms_webhook_base_url' => 'https://proxy.example.org/sms?provider=x#frag']);
    $this->assertSame('https://proxy.example.org/sms', $config->webhookBaseUrl());
    $this->assertTrue($config->webhookBaseUrlHasQuery());
    $this->assertSame('', (new FakeConfig(['twiliosms_webhook_base_url' => ' / ']))->webhookBaseUrl());
  }

}
