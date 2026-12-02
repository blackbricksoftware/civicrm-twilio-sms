<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\ConfigurationException;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\CredentialResolver;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRow;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeConfig;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\Sids;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CredentialResolverTest extends TestCase {

  private const SITE = [
    'twiliosms_account_sid' => Sids::ACCOUNT,
    'twiliosms_api_key_sid' => Sids::API_KEY,
    'twiliosms_api_key_secret' => 'site-secret',
  ];

  private function row(string $username = '', string $password = '', string $apiParams = 'From=+15005550006'): ProviderRow {
    return ProviderRow::fromArray(['id' => 1, 'title' => 'Line', 'username' => $username, 'password' => $password, 'api_params' => $apiParams, 'is_active' => 1]);
  }

  private function resolve(array $settings, ProviderRow $row) {
    return (new CredentialResolver(new FakeConfig($settings)))->resolve($row);
  }

  public function testSiteApiKeyWinsOverRowCredentials(): void {
    $credentials = $this->resolve(self::SITE, $this->row(Sids::OTHER_ACCOUNT, 'stale-token'));
    $this->assertSame(Sids::ACCOUNT, $credentials->accountSid);
    $this->assertSame(Sids::API_KEY, $credentials->username);
    $this->assertSame('site-secret', $credentials->password);
    $this->assertTrue($credentials->usesApiKey());
  }

  public function testRowApiKeyWithAccountSidParameter(): void {
    $credentials = $this->resolve([], $this->row(Sids::API_KEY, 'row-secret', "From=+15005550006\nAccountSid=" . Sids::OTHER_ACCOUNT));
    $this->assertSame(Sids::OTHER_ACCOUNT, $credentials->accountSid);
    $this->assertSame(Sids::API_KEY, $credentials->username);
  }

  public function testRowApiKeyWithSiteAccountSid(): void {
    $credentials = $this->resolve(['twiliosms_account_sid' => Sids::ACCOUNT], $this->row(Sids::API_KEY, 'row-secret'));
    $this->assertSame(Sids::ACCOUNT, $credentials->accountSid);
  }

  public function testRowApiKeyWithoutAccountSid(): void {
    $this->expectException(ConfigurationException::class);
    $this->expectExceptionMessage('add AccountSid=AC… to its API Parameters, or set CIVICRM_TWILIOSMS_ACCOUNT_SID');
    $this->resolve([], $this->row(Sids::API_KEY, 'row-secret'));
  }

  public function testRowAuthToken(): void {
    $credentials = $this->resolve([], $this->row(Sids::ACCOUNT, 'auth-token'));
    $this->assertSame(Sids::ACCOUNT, $credentials->accountSid);
    $this->assertSame(Sids::ACCOUNT, $credentials->username);
    $this->assertFalse($credentials->usesApiKey());
  }

  #[DataProvider('placeholders')]
  public function testNoCredentials(string $username, string $password): void {
    $this->expectException(ConfigurationException::class);
    $this->expectExceptionMessage('No Twilio credentials');
    $this->resolve([], $this->row($username, $password));
  }

  public static function placeholders(): array {
    return [
      'empty' => ['', ''],
      'placeholder' => ['-', '-'],
      'sid without password' => [Sids::ACCOUNT, ''],
    ];
  }

  public function testPartlyConfiguredSiteKey(): void {
    $this->expectException(ConfigurationException::class);
    $this->expectExceptionMessage('CIVICRM_TWILIOSMS_ACCOUNT_SID and CIVICRM_TWILIOSMS_API_KEY_SECRET are not set');
    $this->resolve(['twiliosms_api_key_sid' => Sids::API_KEY], $this->row(Sids::ACCOUNT, 'auth-token'));
  }

  #[DataProvider('malformed')]
  public function testMalformedValuesNamedNotEchoed(array $settings, ProviderRow $row, string $expected): void {
    try {
      $this->resolve($settings, $row);
      $this->fail('Expected ConfigurationException');
    }
    catch (ConfigurationException $e) {
      $this->assertStringContainsString($expected, $e->getMessage());
      $this->assertStringNotContainsString('not-a-sid', $e->getMessage());
    }
  }

  public static function malformed(): array {
    $row = fn(string $u, string $p = 'x', string $params = '') => ProviderRow::fromArray(['id' => 1, 'username' => $u, 'password' => $p, 'api_params' => $params]);
    return [
      'site account' => [['twiliosms_account_sid' => 'not-a-sid'] + self::SITE, $row(''), 'CIVICRM_TWILIOSMS_ACCOUNT_SID'],
      'site key' => [['twiliosms_api_key_sid' => 'not-a-sid'] + self::SITE, $row(''), 'CIVICRM_TWILIOSMS_API_KEY_SID'],
      'row username' => [[], $row('ACnot-a-sid'), 'Username must be an API key SID'],
      'row account parameter' => [[], $row(Sids::API_KEY, 'x', 'AccountSid=not-a-sid'), 'AccountSid API parameter'],
    ];
  }

  public function testIsSid(): void {
    $this->assertTrue(CredentialResolver::isSid(Sids::ACCOUNT, 'AC'));
    $this->assertTrue(CredentialResolver::isSid('ACABCDEF0123456789abcdef0123456789', 'AC'));
    $this->assertFalse(CredentialResolver::isSid(Sids::ACCOUNT, 'SK'));
    $this->assertFalse(CredentialResolver::isSid(Sids::ACCOUNT . '0', 'AC'));
    $this->assertFalse(CredentialResolver::isSid('ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx', 'AC'));
  }

}
