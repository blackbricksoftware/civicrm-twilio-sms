<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Webhook;

use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\DeliveryStatus;
use PHPUnit\Framework\TestCase;

final class DeliveryStatusTest extends TestCase {

  public function testMapping(): void {
    $this->assertSame('Unreachable', DeliveryStatus::activityStatus('undelivered'));
    $this->assertSame('Unreachable', DeliveryStatus::activityStatus(' FAILED '));
    $this->assertSame('Completed', DeliveryStatus::activityStatus('delivered'));
    foreach (['accepted', 'scheduled', 'queued', 'sending', 'sent', 'read', 'canceled', ''] as $status) {
      $this->assertNull(DeliveryStatus::activityStatus($status), $status);
    }
    $this->assertTrue(DeliveryStatus::isFailure('failed'));
    $this->assertFalse(DeliveryStatus::isFailure('sent'));
  }

}
