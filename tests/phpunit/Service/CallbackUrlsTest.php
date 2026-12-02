<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\CallbackUrls;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeConfig;
use PHPUnit\Framework\TestCase;

final class CallbackUrlsTest extends TestCase {

  public function testBaseUrl(): void {
    $urls = new CallbackUrls(new FakeConfig(['twiliosms_webhook_base_url' => ' https://proxy.example.org/sms?ignored=1 ']));
    $this->assertSame('https://proxy.example.org/sms?provider=com.blackbricksoftware.twiliosms', $urls->inbound());
    $this->assertSame('https://proxy.example.org/sms?provider=com.blackbricksoftware.twiliosms&status=1', $urls->status());
  }

  public function testStatusCallbacksOff(): void {
    $urls = new CallbackUrls(new FakeConfig(['twiliosms_webhook_base_url' => 'https://proxy.example.org/sms', 'twiliosms_status_callbacks' => '0']));
    $this->assertNull($urls->status());
  }

  public function testRelativeUrlIsNotSent(): void {
    $urls = new class(new FakeConfig()) extends CallbackUrls {

      protected function build(array $query): string {
        return '/civicrm/sms/callback?' . http_build_query($query);
      }

    };
    $this->assertNull($urls->status());
  }

}
