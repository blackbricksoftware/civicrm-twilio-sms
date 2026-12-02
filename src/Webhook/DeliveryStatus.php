<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Webhook;

/**
 * Twilio message status → "SMS delivery" activity status.
 *
 * The activity is created Completed once Twilio accepts the message (CiviCRM
 * core does the same). Only the outcomes that change that are mapped:
 * undelivered and failed make it Unreachable; delivered makes it Completed
 * again should a failure have been reported first. Interim statuses (queued,
 * sending, sent, …) change nothing.
 *
 * @see https://www.twilio.com/docs/messaging/api/message-resource#message-status-values
 */
final class DeliveryStatus {

  public const FAILED_STATUSES = ['undelivered', 'failed'];

  /**
   * The activity status name for a Twilio status, or NULL to leave it alone.
   */
  public static function activityStatus(string $twilioStatus): ?string {
    $twilioStatus = strtolower(trim($twilioStatus));
    if (in_array($twilioStatus, self::FAILED_STATUSES, TRUE)) {
      return 'Unreachable';
    }
    if ($twilioStatus === 'delivered') {
      return 'Completed';
    }
    return NULL;
  }

  public static function isFailure(string $twilioStatus): bool {
    return in_array(strtolower(trim($twilioStatus)), self::FAILED_STATUSES, TRUE);
  }

}
