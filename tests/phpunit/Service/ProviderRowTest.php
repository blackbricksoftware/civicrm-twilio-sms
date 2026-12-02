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
    $this->assertSame([Sids::FROM], $row->fromNumbers());
    $this->assertSame(Sids::FROM, $row->fromFor(Sids::TO));
    $this->assertSame('Twilio SMS provider "Main line" (id 3)', $row->label());
  }

  public function testSeveralFromNumbersAreStablePerRecipient(): void {
    $row = $this->row('From=+15005550006 | +15005550007|+15005550008|');
    $this->assertSame(['+15005550006', '+15005550007', '+15005550008'], $row->fromNumbers());
    $picks = [];
    for ($i = 0; $i < 200; $i++) {
      $to = '+1500555' . str_pad((string) $i, 4, '0', STR_PAD_LEFT);
      $pick = $row->fromFor($to);
      $this->assertSame($pick, $row->fromFor($to), 'same recipient, same sender');
      $this->assertSame($pick, $row->fromFor(' ' . substr($to, 0, 5) . '-' . substr($to, 5)), 'formatting does not change the sender');
      $picks[$pick] = TRUE;
    }
    $this->assertCount(3, $picks, 'recipients are spread over all numbers');
  }

  public function testSenderDoesNotDependOnHowTheNumberIsWritten(): void {
    $row = $this->row('From=+15005550006|+15005550007|+15005550008|+15005550009|+15005550011');
    for ($i = 0; $i < 100; $i++) {
      $line = str_pad((string) $i, 4, '0', STR_PAD_LEFT);
      $pick = $row->fromFor('+1500555' . $line);
      // As CiviCRM passes phones: stored format, digits only, with or without the country code.
      foreach (['(500) 555-' . $line, '500555' . $line, '1500555' . $line, '+1 500 555 ' . $line] as $written) {
        $this->assertSame($pick, $row->fromFor($written), $written);
      }
    }
    // Trunk-prefix national format against international.
    $this->assertSame($row->fromFor('+33 6 12 34 56 78'), $row->fromFor('06 12 34 56 78'));
  }

  public function testMessagingServiceSuppressesFrom(): void {
    $row = $this->row("From=+15005550006\nMessagingServiceSid=" . Sids::MESSAGING_SERVICE);
    $this->assertSame(Sids::MESSAGING_SERVICE, $row->messagingServiceSid());
    $this->assertNull($row->fromFor(Sids::TO));
    $this->assertSame([Sids::FROM], $row->fromNumbers());
  }

  public function testNoSender(): void {
    $this->assertNull($this->row('')->fromFor(Sids::TO));
    $this->assertSame([], $this->row('From=')->fromNumbers());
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
