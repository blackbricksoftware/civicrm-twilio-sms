<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\RecipientGuard;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecipientGuardTest extends TestCase {

  public function testProductionWithoutListAllowsAll(): void {
    $guard = new RecipientGuard(new FakeConfig([], 'Production'));
    $this->assertNull($guard->refusal('+15005550010'));
  }

  public function testLockdownWithoutListRefusesAll(): void {
    $guard = new RecipientGuard(new FakeConfig([], 'Staging'));
    $this->assertStringContainsString('locked down in the "Staging" environment', (string) $guard->refusal('+15005550010'));
  }

  public function testLockdownOff(): void {
    $guard = new RecipientGuard(new FakeConfig(['twiliosms_environment_lockdown' => '0'], 'Development'));
    $this->assertNull($guard->refusal('+15005550010'));
  }

  public function testListIsEnforcedEverywhere(): void {
    foreach (['Production', 'Staging'] as $env) {
      $guard = new RecipientGuard(new FakeConfig(['twiliosms_allowed_recipients' => '+15005550006, +1 500-555-001'], $env));
      $this->assertNull($guard->refusal('+15005550006'));
      $this->assertNull($guard->refusal('+15005550012'));
      $this->assertStringContainsString('not on the allowed SMS recipients list', (string) $guard->refusal('+15005550020'));
    }
  }

  public function testEntriesMayContainSpaces(): void {
    $config = new FakeConfig(['twiliosms_allowed_recipients' => "+1 500 555 0006;\n+1 (500) 555-0007"]);
    $this->assertSame(['+1 500 555 0006', '+1 (500) 555-0007'], $config->allowedRecipients());
    $guard = new RecipientGuard($config);
    $this->assertNull($guard->refusal('+15005550007'));
    $this->assertNotNull($guard->refusal('+15005550008'), 'a spaced entry is not reduced to its country code');
  }

  #[DataProvider('numbers')]
  public function testMatches(string $number, array $allowed, bool $expected): void {
    $this->assertSame($expected, RecipientGuard::matches($number, $allowed));
  }

  public static function numbers(): array {
    return [
      'exact' => ['+15005550006', ['+15005550006'], TRUE],
      'prefix' => ['+15005550006', ['+1500'], TRUE],
      'formatted entry' => ['+15005550006', ['+1 (500) 555-0006'], TRUE],
      'other number' => ['+15005550007', ['+15005550006'], FALSE],
      'national, full entry' => ['(500) 555-0006', ['+15005550006'], TRUE],
      'national, prefix entry' => ['5005550006', ['+1500'], FALSE],
      'national, country-code entry' => ['443-555-0100', ['+44'], FALSE],
      'national, other country-code entry' => ['(614) 555-0123', ['+61'], FALSE],
      'national, bare country code' => ['5005550006', ['+1'], FALSE],
      'short national' => ['5550006', ['+15005550006'], FALSE],
      'empty' => ['', ['+1'], FALSE],
      'empty entry ignored' => ['+15005550006', ['', '+'], FALSE],
    ];
  }

}
