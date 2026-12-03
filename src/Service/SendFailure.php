<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * A message was not sent. The message is fit to show the person who tried to
 * send it, and contains no secrets.
 */
final class SendFailure extends \RuntimeException {

  private bool $refusal = FALSE;

  private bool $optOut = FALSE;

  /**
   * Not sent because of this site's own rules (the allowed-recipients list or
   * the non-production lockdown).
   */
  public static function refused(string $reason): self {
    $failure = new self($reason);
    $failure->refusal = TRUE;
    return $failure;
  }

  /**
   * Twilio refused the message because the recipient opted out of texts from
   * the sender. Twilio keeps the opt-out list, and the recipient decides when
   * to opt back in.
   */
  public static function optedOut(string $message, ?\Throwable $previous = NULL): self {
    $failure = new self($message, 0, $previous);
    $failure->optOut = TRUE;
    return $failure;
  }

  /**
   * Whether this site's own rules stopped the message (see refused()).
   */
  public function isRefusal(): bool {
    return $this->refusal;
  }

  /**
   * Whether the recipient had opted out (see optedOut()).
   */
  public function isOptOut(): bool {
    return $this->optOut;
  }

  /**
   * Whether this is an expected outcome rather than a fault to fix: a
   * refusal by this site's rules, or a recipient who opted out. Expected
   * outcomes are logged as warnings, anything else as an error.
   */
  public function isExpected(): bool {
    return $this->refusal || $this->optOut;
  }

}
