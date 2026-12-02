<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

use Civi\Api4\Activity;

/**
 * The activity reads and writes the webhooks need. Twilio message SIDs are
 * stored in civicrm_activity.result, by CiviCRM for "Inbound SMS" and by
 * this provider for "SMS delivery".
 */
class ActivityRepository {

  /**
   * Whether an "Inbound SMS" activity already records this message.
   */
  public function inboundExists(string $messageSid): bool {
    $typeId = \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_type_id', 'Inbound SMS');
    if (!$typeId) {
      return FALSE;
    }
    return (bool) \CRM_Core_DAO::singleValueQuery(
      'SELECT id FROM civicrm_activity WHERE activity_type_id = %1 AND result = %2 LIMIT 1',
      [1 => [(int) $typeId, 'Integer'], 2 => [$messageSid, 'String']]
    );
  }

  /**
   * The "SMS delivery" activity for an outbound message SID.
   *
   * @return array{id: int, status: ?string, subject: ?string}|null
   */
  public function findDelivery(string $messageSid): ?array {
    $activity = Activity::get(FALSE)
      ->addSelect('id', 'status_id:name', 'subject')
      ->addWhere('activity_type_id:name', '=', 'SMS delivery')
      ->addWhere('result', '=', $messageSid)
      ->addOrderBy('id', 'DESC')
      ->setLimit(1)
      ->execute()
      ->first();
    if (!$activity) {
      return NULL;
    }
    return [
      'id' => (int) $activity['id'],
      'status' => $activity['status_id:name'] ?? NULL,
      'subject' => $activity['subject'] ?? NULL,
    ];
  }

  public function updateDelivery(int $activityId, string $statusName, ?string $subject): void {
    $update = Activity::update(FALSE)
      ->addWhere('id', '=', $activityId)
      ->addValue('status_id:name', $statusName);
    if ($subject !== NULL) {
      $update->addValue('subject', $subject);
    }
    $update->execute();
  }

}
