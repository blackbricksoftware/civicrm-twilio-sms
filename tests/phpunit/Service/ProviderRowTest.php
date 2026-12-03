<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRow;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\Sids;
use PHPUnit\Framework\TestCase;

final class ProviderRowTest extends TestCase {

  private function row(string $apiParams, array $extra = []): ProviderRow {
    return ProviderRow::fromArray($extra + ['id' => 3, 'title' => 'Main line', 'username' => ' u ', 'password' => 'p', 'api_params' => $apiParams, 'is_active' => 1]);
  }

  public function testFromArray(): void {
    $row = $this->row('From=' . Sids::FROM);
    $this->assertSame(3, $row->id);
    $this->assertSame('u', $row->username);
    $this->assertTrue($row->isActive);
    $this->assertSame(Sids::FROM, $row->from());
    $this->assertFalse($row->hasSeveralFromNumbers());
    $this->assertSame('Twilio SMS provider "Main line" (id 3)', $row->label());
  }

  public function testSeveralFromNumbersGiveNoSender(): void {
    foreach (['From=+15005550006|+15005550007', 'From=+15005550006 | +15005550007 |', 'From=|+15005550006||+15005550007'] as $params) {
      $row = $this->row($params);
      $this->assertTrue($row->hasSeveralFromNumbers(), $params);
      $this->assertNull($row->from(), $params);
    }
  }

  /**
   * A stray separator does not make one number several.
   */
  public function testEmptyFromEntriesAreIgnored(): void {
    foreach (['From=+15005550006|', 'From=+15005550006 | ', 'From=|+15005550006', 'From= | +15005550006 ||'] as $params) {
      $row = $this->row($params);
      $this->assertFalse($row->hasSeveralFromNumbers(), $params);
      $this->assertSame(Sids::FROM, $row->from(), $params);
    }
    foreach (['From=|', 'From= | | '] as $params) {
      $row = $this->row($params);
      $this->assertFalse($row->hasSeveralFromNumbers(), $params);
      $this->assertNull($row->from(), $params);
    }
  }

  public function testMessagingServiceSuppressesFrom(): void {
    $row = $this->row("From=+15005550006\nMessagingServiceSid=" . Sids::MESSAGING_SERVICE);
    $this->assertSame(Sids::MESSAGING_SERVICE, $row->messagingServiceSid());
    $this->assertNull($row->from());
  }

  public function testNoSender(): void {
    $this->assertNull($this->row('')->from());
    $this->assertNull($this->row('From=')->from());
    $this->assertFalse($this->row('')->hasSeveralFromNumbers());
  }

  public function testFromNameIsCaseInsensitive(): void {
    $this->assertSame(Sids::FROM, $this->row('from = ' . Sids::FROM)->from());
  }

  public function testNone(): void {
    $none = ProviderRow::none();
    $this->assertFalse($none->exists());
    $this->assertSame('Twilio SMS provider', $none->label());
  }

  public function testDebugOutputHidesPassword(): void {
    $this->assertStringNotContainsString('hunter2', print_r($this->row('', ['password' => 'hunter2']), TRUE));
  }

}
