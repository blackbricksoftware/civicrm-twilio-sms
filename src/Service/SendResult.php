<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

final class SendResult {

  /**
   * @param string $sid Twilio message SID, or a TEST- reference in test mode
   * @param string|null $from the From number used; NULL with a Messaging Service
   * @param string|null $status Twilio's status for the new message (queued, accepted, …)
   */
  public function __construct(
    public readonly string $sid,
    public readonly ?string $from,
    public readonly bool $testMode,
    public readonly ?string $status = NULL,
  ) {}

}
