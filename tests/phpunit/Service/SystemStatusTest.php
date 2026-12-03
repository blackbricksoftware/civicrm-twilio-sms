<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\Config;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\CredentialResolver;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRow;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\StatusMessage;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\StoredSecrets;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\SystemStatus;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeConfig;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeCrypto;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeProviderRows;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeSettingsStore;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\Sids;
use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\WebhookVerifier;
use PHPUnit\Framework\TestCase;

final class SystemStatusTest extends TestCase {

  private const SITE = [
    'twiliosms_account_sid' => Sids::ACCOUNT,
    'twiliosms_api_key_sid' => Sids::API_KEY,
    'twiliosms_api_key_secret' => 'site-secret',
    'twiliosms_webhook_shared_key' => 'shared-secret',
  ];

  /**
   * @param array<int, array<string, mixed>> $stored
   *
   * @return array<string, StatusMessage> keyed by name
   */
  private function messages(array $settings, array $rows = [], array $envVars = [], ?FakeCrypto $crypto = NULL, array $stored = [1 => []]): array {
    $crypto ??= new FakeCrypto();
    $config = new FakeConfig($settings, 'Production', [], $crypto, $envVars);
    $providerRows = new FakeProviderRows(...$rows);
    $status = new SystemStatus(
      $config,
      $providerRows,
      new CredentialResolver($config, $crypto),
      new WebhookVerifier($config),
      new StoredSecrets($crypto, new FakeSettingsStore($stored), $providerRows),
    );
    $messages = [];
    foreach ($status->messages('/civicrm/admin/twiliosms?reset=1') as $message) {
      $this->assertArrayNotHasKey($message->name, $messages, 'message names are unique');
      $messages[$message->name] = $message;
    }
    return $messages;
  }

  private static function row(int $id, string $username, string $password, string $apiParams = 'From=+15005550006', bool $active = TRUE, string $title = ''): ProviderRow {
    return ProviderRow::fromArray(['id' => $id, 'title' => $title ?: "Line $id", 'username' => $username, 'password' => $password, 'api_params' => $apiParams, 'is_active' => $active]);
  }

  public function testHealthySiteHasNoMessages(): void {
    $this->assertSame([], $this->messages(self::SITE, [self::row(1, '-', '-')]));
  }

  public function testAccountSidUsernameIsAnErrorListingTheRows(): void {
    $messages = $this->messages(self::SITE, [
      self::row(1, Sids::ACCOUNT, 'row-token', title: 'Main <line>'),
      self::row(2, Sids::ACCOUNT, 'other-token', active: FALSE),
      self::row(3, '-', '-'),
    ]);
    $message = $messages['twiliosms_account_sid_username'];
    $this->assertSame(StatusMessage::ERROR, $message->level);
    $this->assertStringContainsString('"Main &lt;line&gt;", "Line 2"', $message->body);
    $this->assertStringContainsString('Create an API key', $message->body);
    $this->assertStringNotContainsString('row-token', $message->body);
    // Not reported a second time as a credentials error.
    $this->assertArrayNotHasKey('twiliosms_credentials_1', $messages);
  }

  public function testAccountSidUsernameReportedWithoutActiveRows(): void {
    $messages = $this->messages([], [self::row(2, Sids::ACCOUNT, 'row-token', active: FALSE)]);
    $this->assertSame(['twiliosms_account_sid_username'], array_keys($messages));
  }

  public function testSeveralFromNumbersIsAnErrorListingTheRows(): void {
    $messages = $this->messages(self::SITE, [
      self::row(1, '-', '-', 'From=+15005550006|+15005550007'),
      self::row(2, '-', '-', 'From=+15005550006'),
      self::row(3, '-', '-', "From=+15005550008|+15005550009\nMessagingServiceSid=" . Sids::MESSAGING_SERVICE),
      self::row(4, '-', '-', 'From=+15005550006|'),
    ]);
    $message = $messages['twiliosms_several_from'];
    $this->assertSame(StatusMessage::ERROR, $message->level);
    $this->assertStringContainsString('refuse to send: "Line 1".', $message->body);
    $this->assertStringContainsString('create one Twilio SMS provider per number', $message->body);
    // A row with a Messaging Service does not use From, and a stray
    // separator is not a second number: neither is listed.
    $this->assertStringNotContainsString('Line 3', $message->body);
    $this->assertStringNotContainsString('Line 4', $message->body);
    $this->assertArrayNotHasKey('twiliosms_sender_1', $messages);
    $this->assertArrayNotHasKey('twiliosms_sender_3', $messages);
    $this->assertArrayNotHasKey('twiliosms_sender_4', $messages);
  }

  public function testNoSender(): void {
    $messages = $this->messages(self::SITE, [self::row(1, '-', '-', ''), self::row(2, '-', '-', 'From=|')]);
    $this->assertSame(StatusMessage::ERROR, $messages['twiliosms_sender_1']->level);
    $this->assertSame(StatusMessage::ERROR, $messages['twiliosms_sender_2']->level);
    $this->assertArrayNotHasKey('twiliosms_several_from', $messages);
  }

  public function testCredentialsError(): void {
    $messages = $this->messages(['twiliosms_webhook_shared_key' => 's'], [self::row(1, '-', '-')]);
    $this->assertSame(StatusMessage::ERROR, $messages['twiliosms_credentials_1']->level);
    $this->assertStringContainsString('No Twilio credentials', $messages['twiliosms_credentials_1']->body);
  }

  public function testRetiredEnvironmentVariableIsAWarning(): void {
    $messages = $this->messages(self::SITE, [], [Config::RETIRED_ENV]);
    $message = $messages['twiliosms_retired_env'];
    $this->assertSame(StatusMessage::WARNING, $message->level);
    $this->assertStringContainsString(Config::RETIRED_ENV . ' is no longer used', $message->title);
    $this->assertStringContainsString('can be removed', $message->body);
  }

  public function testPlaintextSecretsAreANotice(): void {
    $messages = $this->messages(self::SITE, [
      self::row(1, Sids::API_KEY, 'row-secret', 'From=+15005550006', title: 'Main line'),
      self::row(2, Sids::API_KEY, FakeCrypto::token('done')),
      self::row(3, '-', '-'),
    ], [], NULL, [1 => ['twiliosms_api_key_secret' => 'site-secret', 'twiliosms_webhook_shared_key' => FakeCrypto::token('shared-secret')]]);
    $message = $messages['twiliosms_plaintext_secrets'];
    $this->assertSame(StatusMessage::NOTICE, $message->level);
    $this->assertStringContainsString('the twiliosms_api_key_secret setting, the Password of provider "Main line".', $message->body);
    $this->assertStringContainsString('System.rotateKey tag=CRED', $message->body);
    // The settings page never fills in a secret: saving it blank changes nothing.
    $this->assertStringContainsString('a setting by typing it again', $message->body);
    $this->assertStringNotContainsString('Line 2', $message->body);
    $this->assertStringNotContainsString('Line 3', $message->body);
    $this->assertStringNotContainsString('site-secret', $message->body);
    $this->assertStringNotContainsString('row-secret', $message->body);
  }

  public function testPlaintextNoticeWithoutCredentialKey(): void {
    $messages = $this->messages(self::SITE, [], [], new FakeCrypto(NULL, []), [1 => ['twiliosms_webhook_shared_key' => 'shared-secret']]);
    $this->assertStringContainsString('This site has no credential key (CIVICRM_CRED_KEYS)', $messages['twiliosms_plaintext_secrets']->body);
  }

  public function testNoSharedKeyIsAnError(): void {
    $settings = self::SITE;
    unset($settings['twiliosms_webhook_shared_key']);
    $message = $this->messages($settings, [self::row(1, '-', '-')])['twiliosms_webhook_secret'];
    $this->assertSame(StatusMessage::ERROR, $message->level);
    $this->assertStringContainsString('exact-match Rule for that URL, or the DEFAULT Rule', $message->body);
    // The site gets the secret before anything signs with it.
    $this->assertLessThan(strpos($message->body, 'create a Setting'), strpos($message->body, 'CIVICRM_TWILIOSMS_WEBHOOK_SHARED_KEY'));
  }

  public function testUndecryptableSharedKeyIsAnError(): void {
    $settings = ['twiliosms_webhook_shared_key' => FakeCrypto::token('shared-secret', 'old-key')] + self::SITE;
    $message = $this->messages($settings, [self::row(1, '-', '-')])['twiliosms_webhook_secret'];
    $this->assertSame(StatusMessage::ERROR, $message->level);
    $this->assertStringContainsString('CIVICRM_CRED_KEYS', $message->body);
  }

  public function testUnusedRowCredentials(): void {
    $messages = $this->messages(self::SITE, [self::row(1, Sids::API_KEY, FakeCrypto::token('row-secret'))]);
    $this->assertSame(StatusMessage::WARNING, $messages['twiliosms_ignored_credentials']->level);
  }

  public function testSendingChecksNeedAnActiveRow(): void {
    $this->assertSame([], $this->messages([], [self::row(1, '-', '-', '', FALSE)]));
  }

}
