<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\CallbackUrls;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\CredentialResolver;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\Log;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\MessageSender;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRow;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\RecipientGuard;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\SendFailure;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeConfig;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeCrypto;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeHttpClient;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeLog;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\Sids;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\Client;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The provider class: which number a message goes out from, and how a
 * message that was not sent is reported and logged.
 */
final class ProviderTest extends TestCase {

  private const SITE = [
    'twiliosms_account_sid' => Sids::ACCOUNT,
    'twiliosms_api_key_sid' => Sids::API_KEY,
    'twiliosms_api_key_secret' => 'site-secret',
    'twiliosms_webhook_base_url' => 'https://crm.example.org/civicrm/sms/callback',
  ];

  protected function tearDown(): void {
    \Civi::$services = [];
  }

  private function provider(string $apiParams): \com_blackbricksoftware_twiliosms {
    return new \com_blackbricksoftware_twiliosms(ProviderRow::fromArray(['id' => 3, 'title' => 'Main line', 'api_params' => $apiParams, 'is_active' => 1]));
  }

  public function testFromNumberIsTheRowsFromForEveryRecipient(): void {
    $provider = $this->provider('From=' . Sids::FROM);
    $this->assertSame(Sids::FROM, $provider->fromNumberFor(Sids::TO));
    $this->assertSame(Sids::FROM, $provider->fromNumberFor('(500) 555-0011'));
    $this->assertSame([Sids::FROM], $provider->fromNumbers());
  }

  public function testMessagingServiceHasNoFromNumber(): void {
    $provider = $this->provider("From=+15005550006\nMessagingServiceSid=" . Sids::MESSAGING_SERVICE);
    $this->assertNull($provider->fromNumberFor(Sids::TO));
    $this->assertSame([], $provider->fromNumbers());
  }

  public function testNoSingleFromNumber(): void {
    foreach (['', 'From=+15005550006|+15005550007'] as $params) {
      $provider = $this->provider($params);
      $this->assertNull($provider->fromNumberFor(Sids::TO), $params);
      $this->assertSame([], $provider->fromNumbers(), $params);
    }
    $this->assertNull((new \com_blackbricksoftware_twiliosms())->fromNumberFor(Sids::TO));
  }

  /**
   * A message that was not sent reaches CiviCRM as a CRM_Core_Exception with
   * the explanation. A recipient who opted out, like a refusal by the site's
   * own rules, is an expected outcome and logged as a warning; any other
   * failure is logged as an error.
   */
  #[DataProvider('failures')]
  public function testFailureIsReportedAndLogged(string $environment, string $to, ?Response $twilio, string $expected, string $level): void {
    $log = new FakeLog();
    $crypto = new FakeCrypto();
    $config = new FakeConfig(self::SITE, $environment, [], $crypto);
    $http = $twilio === NULL ? new FakeHttpClient() : new FakeHttpClient($twilio);
    \Civi::$services = [
      MessageSender::class => new MessageSender($config, new CredentialResolver($config, $crypto), new RecipientGuard($config), new CallbackUrls($config), new Client($http)),
      Log::class => $log,
    ];

    $exception = NULL;
    try {
      $this->provider('From=' . Sids::FROM)->send($to, [], 'Hi');
    }
    catch (\CRM_Core_Exception $e) {
      $exception = $e;
    }
    $this->assertNotNull($exception, 'the failure reaches CiviCRM as a CRM_Core_Exception');
    $this->assertStringContainsString($expected, $exception->getMessage());
    $this->assertInstanceOf(SendFailure::class, $exception->getPrevious());
    $this->assertSame([$level], $log->levels());
    $this->assertSame('message not sent: {error}', $log->entries[0][1]);
    $this->assertSame($exception->getMessage(), $log->entries[0][2]['error']);
  }

  public static function failures(): array {
    $twilioError = fn(int $code, string $message) => new Response(400, ['Content-Type' => 'application/json'], json_encode(['code' => $code, 'message' => $message, 'status' => 400]));
    return [
      'recipient opted out' => [
        'Production',
        Sids::OPTED_OUT,
        $twilioError(21610, 'Attempt to send to unsubscribed recipient'),
        'Twilio SMS provider "Main line" (id 3): +15005550004 has opted out of texts from +15005550006 by texting STOP or another opt-out keyword. They can text START to +15005550006 to receive texts again (Twilio error 21610)',
        'warning',
      ],
      'refused by the lockdown' => ['Staging', Sids::TO, NULL, 'locked down', 'warning'],
      'other Twilio error' => [
        'Production',
        Sids::INVALID,
        $twilioError(21211, "The 'To' number +15005550001 is not a valid phone number."),
        'Twilio SMS provider "Main line" (id 3): Twilio error 21211:',
        'error',
      ],
    ];
  }

}
