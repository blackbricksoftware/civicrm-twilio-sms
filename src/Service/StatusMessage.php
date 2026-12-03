<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * One System Status message (CRM_Utils_Check_Message's name, level, title
 * and body). The body is HTML; the title is plain text.
 */
final class StatusMessage {

  /** PSR-3 level names, as CRM_Utils_Check_Message takes them. */
  public const ERROR = 'error';
  public const WARNING = 'warning';
  public const NOTICE = 'notice';

  public function __construct(
    public readonly string $name,
    public readonly string $level,
    public readonly string $title,
    public readonly string $body,
  ) {}

}
