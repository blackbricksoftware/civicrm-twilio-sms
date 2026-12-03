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
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeCrypto;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeHttpClient;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\Sids;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\ApiException;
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
    $crypto = new FakeCrypto();
    $config = new FakeConfig($settings + self::SITE, $env, [], $crypto);
    $this->http = $http ?? new FakeHttpClient(new Response(201, [], json_encode(['sid' => Sids::MESSAGE, 'status' => 'queued'])));
    return new MessageSender($config, new CredentialResolver($config, $crypto), new RecipientGuard($config), new CallbackUrls($config), new Client($this->http));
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

  /**
   * A From with one number and a stray separator sends from that number.
   */
  public function testStraySeparatorInFrom(): void {
    $result = $this->sender(['twiliosms_status_callbacks' => FALSE])->send($this->row('From=+15005550006|'), Sids::TO, 'Hi');
    $this->assertSame(Sids::FROM, $result->from);
    $this->assertSame(['To' => Sids::TO, 'Body' => 'Hi', 'From' => Sids::FROM], $this->sentForm());
  }

  public function testMessagingService(): void {
    $this->sender(['twiliosms_status_callbacks' => FALSE])->send($this->row("From=+15005550006\nMessagingServiceSid=" . Sids::MESSAGING_SERVICE), Sids::TO, 'Hi');
    $this->assertSame(['To' => Sids::TO, 'Body' => 'Hi', 'MessagingServiceSid' => Sids::MESSAGING_SERVICE], $this->sentForm());
  }

  /**
   * A row with a Messaging Service does not use From, so a From that lists
   * several numbers does not stop it from sending.
   */
  public function testMessagingServiceRowIgnoresFrom(): void {
    $result = $this->sender(['twiliosms_status_callbacks' => FALSE])->send($this->row("From=+15005550006|+15005550007\nMessagingServiceSid=" . Sids::MESSAGING_SERVICE), Sids::TO, 'Hi');
    $this->assertNull($result->from);
    $this->assertSame(['To' => Sids::TO, 'Body' => 'Hi', 'MessagingServiceSid' => Sids::MESSAGING_SERVICE], $this->sentForm());
  }

  public function testRowApiKeyWithEncryptedPassword(): void {
    $row = ProviderRow::fromArray(['id' => 7, 'title' => 'Main line', 'username' => Sids::API_KEY, 'password' => FakeCrypto::token('row-secret'), 'api_params' => "From=+15005550006\nAccountSid=" . Sids::ACCOUNT, 'is_active' => 1]);
    $this->sender(['twiliosms_api_key_sid' => '', 'twiliosms_api_key_secret' => ''])->send($row, Sids::TO, 'Hi');
    $this->assertSame('Basic ' . base64_encode(Sids::API_KEY . ':row-secret'), $this->http->requests[0]->getHeaderLine('Authorization'));
  }

  public function testTestModeNeverCallsTwilio(): void {
    // Even in a locked-down environment with no credentials: nothing leaves.
    $result = $this->sender(['twiliosms_test_mode' => '1', 'twiliosms_api_key_secret' => ''], 'Staging')->send($this->row(), Sids::TO, 'Hi');
    $this->assertTrue($result->testMode);
    $this->assertSame(Sids::FROM, $result->from);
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
      $this->assertStringNotContainsString('row-token', $e->getMessage());
      $this->assertSame($refusal, $e->isRefusal(), 'only the recipient rules are refusals');
      $this->assertSame($refusal, $e->isExpected(), 'of these, only the recipient rules are expected');
      $this->assertFalse($e->isOptOut());
    }
    $this->assertSame([], $this->http->requests);
  }

  public static function refusals(): array {
    $row = fn(string $params = 'From=+15005550006') => ProviderRow::fromArray(['id' => 7, 'title' => 'Main line', 'username' => '-', 'password' => '-', 'api_params' => $params]);
    $accountSidRow = ProviderRow::fromArray(['id' => 7, 'title' => 'Main line', 'username' => Sids::ACCOUNT, 'password' => 'row-token', 'api_params' => 'From=+15005550006']);
    return [
      'no recipient' => [[], 'Production', $row(), ' - ', 'no recipient phone number', FALSE],
      'lockdown' => [[], 'Staging', $row(), Sids::TO, 'locked down', TRUE],
      'not allowed' => [['twiliosms_allowed_recipients' => '+15005550006'], 'Production', $row(), Sids::TO, 'not on the allowed SMS recipients list', TRUE],
      'credentials' => [['twiliosms_api_key_secret' => ''], 'Production', $row(), Sids::TO, 'Twilio SMS provider "Main line" (id 7): The site\'s Twilio API key is only partly configured', FALSE],
      'no sender' => [[], 'Production', $row(''), Sids::TO, 'no sender configured', FALSE],
      'several numbers' => [[], 'Production', $row('From=+15005550006|+15005550007'), Sids::TO, 'Twilio SMS provider "Main line" (id 7): its From API parameter lists several numbers, and a provider sends from one number only. Create one Twilio SMS provider per number', FALSE],
      'account SID username' => [[], 'Production', $accountSidRow, Sids::TO, 'Twilio SMS provider "Main line" (id 7): The provider\'s Username is an Account SID (AC…). It must hold an API key instead: create an API key', FALSE],
      'account SID username without site credentials' => [['twiliosms_api_key_sid' => '', 'twiliosms_api_key_secret' => ''], 'Production', $accountSidRow, Sids::TO, 'Username is an Account SID', FALSE],
      'bad messaging service' => [[], 'Production', $row('MessagingServiceSid=MG123'), Sids::TO, 'MessagingServiceSid API parameter', FALSE],
    ];
  }

  public function testTwilioRejection(): void {
    $http = new FakeHttpClient(new Response(401, [], json_encode(['code' => 20003, 'message' => 'Authenticate', 'status' => 401])));
    $this->expectException(SendFailure::class);
    $this->expectExceptionMessage('Twilio SMS provider "Main line" (id 7): Twilio error 20003: Authenticate (HTTP 401) Check the credentials in the site\'s Twilio SMS settings.');
    $this->sender([], 'Production', $http)->send($this->row(), Sids::TO, 'Hi');
  }

  /**
   * Twilio refuses a recipient who opted out (texted STOP to the sender). The
   * message says so, and how they opt back in, without Twilio's codes having
   * to be known; it is an expected outcome, not one of this site's rules.
   */
  #[DataProvider('optOuts')]
  public function testOptedOutRecipient(string $apiParams, int $code, string $expected): void {
    $http = new FakeHttpClient(self::twilioError(400, $code, 'Attempt to send to unsubscribed recipient'));
    try {
      $this->sender([], 'Production', $http)->send($this->row($apiParams), Sids::OPTED_OUT, 'Hi');
      $this->fail('Expected SendFailure');
    }
    catch (SendFailure $e) {
      $this->assertSame($expected, $e->getMessage());
      $this->assertTrue($e->isOptOut());
      $this->assertTrue($e->isExpected());
      $this->assertFalse($e->isRefusal());
      $previous = $e->getPrevious();
      $this->assertInstanceOf(ApiException::class, $previous);
      $this->assertSame($code, $previous->twilioCode);
    }
    $this->assertCount(1, $this->http->requests);
  }

  public static function optOuts(): array {
    return [
      'From number' => [
        'From=+15005550006',
        21610,
        'Twilio SMS provider "Main line" (id 7): +15005550004 has opted out of texts from +15005550006 by texting STOP or another opt-out keyword. They can text START to +15005550006 to receive texts again (Twilio error 21610)',
      ],
      'Messaging Service' => [
        "From=+15005550006\nMessagingServiceSid=" . Sids::MESSAGING_SERVICE,
        21610,
        'Twilio SMS provider "Main line" (id 7): +15005550004 has opted out of texts from this Messaging Service by texting STOP or another opt-out keyword to one of its numbers. They can text START to that number to receive texts again (Twilio error 21610)',
      ],
      'long code and toll-free code' => [
        'From=+15005550006',
        30630,
        'Twilio SMS provider "Main line" (id 7): +15005550004 has opted out of texts from +15005550006 by texting STOP or another opt-out keyword. They can text START to +15005550006 to receive texts again (Twilio error 30630)',
      ],
    ];
  }

  /**
   * Other refusals keep Twilio's own message, and are not expected.
   */
  #[DataProvider('otherTwilioErrors')]
  public function testOtherTwilioErrorKeepsTwilioMessage(int $code, string $detail): void {
    $http = new FakeHttpClient(self::twilioError(400, $code, $detail));
    try {
      $this->sender([], 'Production', $http)->send($this->row(), Sids::INVALID, 'Hi');
      $this->fail('Expected SendFailure');
    }
    catch (SendFailure $e) {
      $this->assertSame(sprintf('Twilio SMS provider "Main line" (id 7): Twilio error %d: %s (HTTP 400)', $code, $detail), $e->getMessage());
      $this->assertFalse($e->isOptOut());
      $this->assertFalse($e->isExpected());
    }
  }

  public static function otherTwilioErrors(): array {
    return [
      'invalid number' => [21211, "The 'To' number +15005550001 is not a valid phone number."],
      'message blocked' => [30004, 'Message blocked'],
    ];
  }

  private static function twilioError(int $httpStatus, int $code, string $message): Response {
    return new Response($httpStatus, ['Content-Type' => 'application/json'], json_encode([
      'code' => $code,
      'message' => $message,
      'more_info' => 'https://www.twilio.com/docs/errors/' . $code,
      'status' => $httpStatus,
    ]));
  }

  public function testCleanNumber(): void {
    $this->assertSame('+15005550006', MessageSender::cleanNumber(' +1 (500) 555-0006 '));
    $this->assertSame('5005550006', MessageSender::cleanNumber('500.555.0006'));
    $this->assertSame('15005550006', MessageSender::cleanNumber('1-500-555+0006'));
    $this->assertSame('', MessageSender::cleanNumber(' + '));
  }

}
