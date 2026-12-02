<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\CallbackUrls;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\CredentialResolver;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\MessageSender;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRow;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\RecipientGuard;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\SendFailure;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeConfig;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeHttpClient;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\Sids;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\Client;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MessageSenderTest extends TestCase {

  private const SITE = [
    'twiliosms_account_sid' => Sids::ACCOUNT,
    'twiliosms_api_key_sid' => Sids::API_KEY,
    'twiliosms_api_key_secret' => 'site-secret',
    'twiliosms_webhook_base_url' => 'https://crm.example.org/civicrm/sms/callback',
  ];

  private FakeHttpClient $http;

  private function sender(array $settings, string $env = 'Production', ?FakeHttpClient $http = NULL): MessageSender {
    $config = new FakeConfig($settings + self::SITE, $env);
    $this->http = $http ?? new FakeHttpClient(new Response(201, [], json_encode(['sid' => Sids::MESSAGE, 'status' => 'queued'])));
    return new MessageSender($config, new CredentialResolver($config), new RecipientGuard($config), new CallbackUrls($config), new Client($this->http));
  }

  private function row(string $apiParams = 'From=+15005550006'): ProviderRow {
    return ProviderRow::fromArray(['id' => 7, 'title' => 'Main line', 'username' => '-', 'password' => '-', 'api_params' => $apiParams, 'is_active' => 1]);
  }

  private function sentForm(): array {
    parse_str((string) $this->http->requests[0]->getBody(), $form);
    return $form;
  }

  public function testSendsFromNumberWithStatusCallback(): void {
    $result = $this->sender([])->send($this->row(), ' +1 (500) 555-0010 ', 'Hello');
    $this->assertSame(Sids::MESSAGE, $result->sid);
    $this->assertSame(Sids::FROM, $result->from);
    $this->assertFalse($result->testMode);
    $this->assertSame('queued', $result->status);
    $this->assertSame([
      'To' => Sids::TO,
      'Body' => 'Hello',
      'From' => Sids::FROM,
      'StatusCallback' => 'https://crm.example.org/civicrm/sms/callback?provider=com.blackbricksoftware.twiliosms&status=1',
    ], $this->sentForm());
  }

  public function testMessagingService(): void {
    $this->sender(['twiliosms_status_callbacks' => FALSE])->send($this->row("From=+15005550006\nMessagingServiceSid=" . Sids::MESSAGING_SERVICE), Sids::TO, 'Hi');
    $this->assertSame(['To' => Sids::TO, 'Body' => 'Hi', 'MessagingServiceSid' => Sids::MESSAGING_SERVICE], $this->sentForm());
  }

  public function testTestModeNeverCallsTwilio(): void {
    // Even in a locked-down environment with no credentials: nothing leaves.
    $result = $this->sender(['twiliosms_test_mode' => '1', 'twiliosms_api_key_secret' => ''], 'Staging')->send($this->row(), Sids::TO, 'Hi');
    $this->assertTrue($result->testMode);
    $this->assertMatchesRegularExpression('/^TEST-[0-9A-F]{16}$/', $result->sid);
    $this->assertSame([], $this->http->requests);
  }

  #[DataProvider('refusals')]
  public function testRefusedBeforeTwilio(array $settings, string $env, ProviderRow $row, string $to, string $expected, bool $refusal): void {
    $sender = $this->sender($settings, $env);
    try {
      $sender->send($row, $to, 'Hi');
      $this->fail('Expected SendFailure');
    }
    catch (SendFailure $e) {
      $this->assertStringContainsString($expected, $e->getMessage());
      $this->assertStringNotContainsString('site-secret', $e->getMessage());
      $this->assertSame($refusal, $e->isRefusal(), 'only the recipient rules are refusals');
    }
    $this->assertSame([], $this->http->requests);
  }

  public static function refusals(): array {
    $row = fn(string $params = 'From=+15005550006') => ProviderRow::fromArray(['id' => 7, 'title' => 'Main line', 'username' => '-', 'password' => '-', 'api_params' => $params]);
    return [
      'no recipient' => [[], 'Production', $row(), ' - ', 'no recipient phone number', FALSE],
      'lockdown' => [[], 'Staging', $row(), Sids::TO, 'locked down', TRUE],
      'not allowed' => [['twiliosms_allowed_recipients' => '+15005550006'], 'Production', $row(), Sids::TO, 'not on the allowed SMS recipients list', TRUE],
      'credentials' => [['twiliosms_api_key_secret' => ''], 'Production', $row(), Sids::TO, 'Twilio SMS provider "Main line" (id 7): The site\'s Twilio API key is only partly configured', FALSE],
      'no sender' => [[], 'Production', $row(''), Sids::TO, 'no sender configured', FALSE],
      'bad messaging service' => [[], 'Production', $row('MessagingServiceSid=MG123'), Sids::TO, 'MessagingServiceSid API parameter', FALSE],
    ];
  }

  public function testTwilioRejection(): void {
    $http = new FakeHttpClient(new Response(401, [], json_encode(['code' => 20003, 'message' => 'Authenticate', 'status' => 401])));
    $this->expectException(SendFailure::class);
    $this->expectExceptionMessage('Twilio SMS provider "Main line" (id 7): Twilio error 20003: Authenticate (HTTP 401) Check the credentials in the site\'s Twilio SMS settings.');
    $this->sender([], 'Production', $http)->send($this->row(), Sids::TO, 'Hi');
  }

  public function testCleanNumber(): void {
    $this->assertSame('+15005550006', MessageSender::cleanNumber(' +1 (500) 555-0006 '));
    $this->assertSame('5005550006', MessageSender::cleanNumber('500.555.0006'));
    $this->assertSame('15005550006', MessageSender::cleanNumber('1-500-555+0006'));
    $this->assertSame('', MessageSender::cleanNumber(' + '));
  }

}
