<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRow;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRows;

class FakeProviderRows extends ProviderRows {

  /** @var array<int, ProviderRow> */
  public array $rows = [];

  /** @var array<int, bool> id => active, in call order */
  public array $activeChanges = [];

  public function __construct(ProviderRow ...$rows) {
    foreach ($rows as $row) {
      $this->rows[$row->id] = $row;
    }
  }

  public function load(int $id): ?ProviderRow {
    return $this->rows[$id] ?? NULL;
  }

  public function all(bool $activeOnly = FALSE): array {
    return array_filter($this->rows, fn(ProviderRow $row): bool => !$activeOnly || $row->isActive);
  }

  public function allDomains(bool $activeOnly = FALSE): array {
    return $this->all($activeOnly);
  }

  public function setActive(int $id, bool $active): void {
    $this->activeChanges[$id] = $active;
  }

}
