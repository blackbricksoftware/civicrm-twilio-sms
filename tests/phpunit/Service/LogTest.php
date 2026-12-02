<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\Log;
use PHPUnit\Framework\TestCase;

final class LogTest extends TestCase {

  public function testInterpolate(): void {
    $this->assertSame(
      'twiliosms: sent SM1 to 5 {missing} {exception}',
      Log::interpolate('sent {sid} to {count} {missing} {exception}', ['sid' => 'SM1', 'count' => 5, 'exception' => new \RuntimeException('x')]),
    );
  }

}
