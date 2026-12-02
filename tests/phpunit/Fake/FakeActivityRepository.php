<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\ActivityRepository;

class FakeActivityRepository extends ActivityRepository {

  /** @var string[] message SIDs of recorded inbound messages */
  public array $inbound = [];

  /** @var array<string, array{id: int, status: ?string, subject: ?string}> SID => delivery activity */
  public array $deliveries = [];

  /** @var array<int, array{0: int, 1: string, 2: ?string}> */
  public array $updates = [];

  public function inboundExists(string $messageSid): bool {
    return in_array($messageSid, $this->inbound, TRUE);
  }

  public function findDelivery(string $messageSid): ?array {
    return $this->deliveries[$messageSid] ?? NULL;
  }

  public function updateDelivery(int $activityId, string $statusName, ?string $subject): void {
    $this->updates[] = [$activityId, $statusName, $subject];
  }

}
