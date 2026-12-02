<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Webhook;

use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeActivityRepository;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeConfig;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeLog;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeProviderRows;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\Sids;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\RequestValidator;
use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\Request;
use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\WebhookHandler;
use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\WebhookVerifier;
use PHPUnit\Framework\TestCase;

final class WebhookHandlerTest extends TestCase {

  private const TOKEN = 'auth-token';
  private const URI = '/civicrm/sms/callback?provider=com.blackbricksoftware.twiliosms';

  private FakeActivityRepository $activities;
  private FakeLog $log;

  /** @var array<int, array{0: string, 1: string, 2: ?string}> */
  private array $recorded = [];

  private function handler(array $settings = ['twiliosms_webhook_auth_token' => self::TOKEN]): WebhookHandler {
    $this->activities = new FakeActivityRepository();
    $this->log = new FakeLog();
    return new WebhookHandler(new WebhookVerifier(new FakeConfig($settings), new FakeProviderRows()), $this->activities, $this->log);
  }

  private function request(array $params, string $uri = self::URI, ?string $signature = NULL): Request {
    $signature ??= RequestValidator::computeSignature(self::TOKEN, 'https://crm.example.org' . $uri, $params);
    return new Request('POST', 'crm.example.org', $uri, TRUE, 'application/x-www-form-urlencoded', http_build_query($params), $params, $signature, '192.0.2.1');
  }

  private function recorder(): \Closure {
    return function (string $from, string $body, ?string $sid): void {
      $this->recorded[] = [$from, $body, $sid];
    };
  }

  public function testInboundRecorded(): void {
    $response = $this->handler()->inbound($this->request(['MessageSid' => Sids::MESSAGE, 'From' => Sids::TO, 'To' => Sids::FROM, 'Body' => "It's me"]), $this->recorder());
    $this->assertSame(200, $response->status);
    $this->assertStringContainsString('<Response/>', $response->body);
    $this->assertSame([[Sids::TO, "It's me", Sids::MESSAGE]], $this->recorded);
  }

  public function testUnsignedRejectedAndNothingRecorded(): void {
    $handler = $this->handler();
    $response = $handler->inbound($this->request(['From' => Sids::TO, 'Body' => 'x'], self::URI, 'not-a-valid-signature'), $this->recorder());
    $this->assertSame(403, $response->status);
    $this->assertSame([], $this->recorded);
    $this->assertSame(['warning'], $this->log->levels());
  }

  public function testNoSecretIsLoggedAsError(): void {
    $response = $this->handler([])->inbound($this->request(['From' => Sids::TO, 'Body' => 'x']), $this->recorder());
    $this->assertSame(403, $response->status);
    $this->assertSame(['error'], $this->log->levels());
  }

  public function testRepeatNotRecordedAgain(): void {
    $handler = $this->handler();
    $this->activities->inbound[] = Sids::MESSAGE;
    $response = $handler->inbound($this->request(['MessageSid' => Sids::MESSAGE, 'From' => Sids::TO, 'Body' => 'again']), $this->recorder());
    $this->assertSame(200, $response->status);
    $this->assertSame([], $this->recorded);
  }

  public function testMissingFrom(): void {
    $response = $this->handler()->inbound($this->request(['Body' => 'x']), $this->recorder());
    $this->assertSame(400, $response->status);
  }

  public function testRecordingFailureIs500(): void {
    $response = $this->handler()->inbound($this->request(['From' => Sids::TO, 'Body' => 'x']), function (): void {
      throw new \RuntimeException('database gone');
    });
    $this->assertSame(500, $response->status);
    $this->assertSame(['error'], $this->log->levels());
  }

  public function testFailedDeliveryMarksActivityUnreachable(): void {
    $handler = $this->handler();
    $this->activities->deliveries[Sids::MESSAGE] = ['id' => 42, 'status' => 'Completed', 'subject' => NULL];
    $uri = self::URI . '&status=1';
    $response = $handler->status($this->request(['MessageSid' => Sids::MESSAGE, 'MessageStatus' => 'undelivered', 'ErrorCode' => '30003'], $uri));
    $this->assertSame(200, $response->status);
    $this->assertSame([[42, 'Unreachable', 'SMS undelivered (Twilio error 30003)']], $this->activities->updates);
  }

  public function testExistingSubjectKept(): void {
    $handler = $this->handler();
    $this->activities->deliveries[Sids::MESSAGE] = ['id' => 42, 'status' => 'Completed', 'subject' => 'Reminder'];
    $handler->status($this->request(['MessageSid' => Sids::MESSAGE, 'MessageStatus' => 'failed']));
    $this->assertSame([[42, 'Unreachable', NULL]], $this->activities->updates);
  }

  public function testInterimAndUnchangedStatusesWriteNothing(): void {
    $handler = $this->handler();
    $this->activities->deliveries[Sids::MESSAGE] = ['id' => 42, 'status' => 'Completed', 'subject' => NULL];
    foreach (['queued', 'sending', 'sent', 'delivered'] as $status) {
      $this->assertSame(200, $handler->status($this->request(['MessageSid' => Sids::MESSAGE, 'MessageStatus' => $status]))->status);
    }
    $this->assertSame([], $this->activities->updates);
  }

  public function testDeliveredAfterFailureRestoresCompleted(): void {
    $handler = $this->handler();
    $this->activities->deliveries[Sids::MESSAGE] = ['id' => 42, 'status' => 'Unreachable', 'subject' => 'SMS undelivered (Twilio error 30003)'];
    $handler->status($this->request(['MessageSid' => Sids::MESSAGE, 'MessageStatus' => 'delivered']));
    $this->assertSame([[42, 'Completed', '']], $this->activities->updates, 'the failure note is cleared');
  }

  public function testDeliveredKeepsOtherSubjects(): void {
    $handler = $this->handler();
    $this->activities->deliveries[Sids::MESSAGE] = ['id' => 42, 'status' => 'Unreachable', 'subject' => 'SMS undelivered list review'];
    $handler->status($this->request(['MessageSid' => Sids::MESSAGE, 'MessageStatus' => 'delivered']));
    $this->assertSame([[42, 'Completed', NULL]], $this->activities->updates);
  }

  public function testUnknownMessageIgnored(): void {
    $response = $this->handler()->status($this->request(['MessageSid' => Sids::MESSAGE, 'MessageStatus' => 'failed']));
    $this->assertSame(200, $response->status);
    $this->assertSame(['debug'], $this->log->levels());
  }

  public function testStatusSentToInboundUrlIsHandledAsStatus(): void {
    $handler = $this->handler();
    $this->activities->deliveries[Sids::MESSAGE] = ['id' => 42, 'status' => 'Completed', 'subject' => NULL];
    $handler->inbound($this->request(['MessageSid' => Sids::MESSAGE, 'MessageStatus' => 'failed', 'ErrorCode' => '30008']), $this->recorder());
    $this->assertSame([], $this->recorded);
    $this->assertSame([[42, 'Unreachable', 'SMS failed (Twilio error 30008)']], $this->activities->updates);
  }

  public function testUnsignedStatusRejected(): void {
    $handler = $this->handler();
    $this->activities->deliveries[Sids::MESSAGE] = ['id' => 42, 'status' => 'Completed', 'subject' => NULL];
    $response = $handler->status($this->request(['MessageSid' => Sids::MESSAGE, 'MessageStatus' => 'failed'], self::URI, 'not-a-valid-signature'));
    $this->assertSame(403, $response->status);
    $this->assertSame([], $this->activities->updates);
  }

}
