<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * A message was not sent. The message is fit to show the person who tried to
 * send it, and contains no secrets.
 */
final class SendFailure extends \RuntimeException {

  private bool $refusal = FALSE;

  /**
   * Not sent because of this site's own rules (the allowed-recipients list or
   * the non-production lockdown): expected, rather than an error.
   */
  public static function refused(string $reason): self {
    $failure = new self($reason);
    $failure->refusal = TRUE;
    return $failure;
  }

  public function isRefusal(): bool {
    return $this->refusal;
  }

}
