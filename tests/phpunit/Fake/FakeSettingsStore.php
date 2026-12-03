<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\SettingsStore;

/**
 * Stored settings from arrays instead of civicrm_setting.
 */
class FakeSettingsStore extends SettingsStore {

  /** @var array<int, array{0: int, 1: string, 2: mixed}> domain, key, value, in call order */
  public array $writes = [];

  /** @var string[] */
  public array $deleted = [];

  /**
   * @param array<int, array<string, mixed>> $stored domain id => setting => stored value
   * @param array<string, mixed> $overrides setting => value the environment supplies
   */
  public function __construct(
    public array $stored = [1 => []],
    public array $overrides = [],
  ) {}

  public function domainIds(): array {
    return array_keys($this->stored);
  }

  public function stored(int $domainId, string $key): mixed {
    return $this->stored[$domainId][$key] ?? NULL;
  }

  public function store(int $domainId, string $key, mixed $value): void {
    $this->stored[$domainId][$key] = $value;
    $this->writes[] = [$domainId, $key, $value];
  }

  public function override(string $key): mixed {
    return $this->overrides[$key] ?? NULL;
  }

  public function deleteEverywhere(string $key): void {
    foreach ($this->stored as $domainId => $values) {
      unset($this->stored[$domainId][$key]);
    }
    $this->deleted[] = $key;
  }

}
