<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\Log;

class FakeLog extends Log {

  /** @var array<int, array{0: string, 1: string, 2: array}> level, message, context */
  public array $entries = [];

  public function error(string $message, array $context = []): void {
    $this->entries[] = ['error', $message, $context];
  }

  public function warning(string $message, array $context = []): void {
    $this->entries[] = ['warning', $message, $context];
  }

  public function info(string $message, array $context = []): void {
    $this->entries[] = ['info', $message, $context];
  }

  public function debug(string $message, array $context = []): void {
    $this->entries[] = ['debug', $message, $context];
  }

  /**
   * @return string[]
   */
  public function levels(): array {
    return array_column($this->entries, 0);
  }

}
