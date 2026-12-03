<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake;

/**
 * Placeholder identifiers in the shape Twilio uses, and Twilio's documented
 * magic test numbers.
 */
final class Sids {

  public const ACCOUNT = 'AC00000000000000000000000000000000';
  public const OTHER_ACCOUNT = 'AC11111111111111111111111111111111';
  public const API_KEY = 'SK00000000000000000000000000000000';
  public const MESSAGING_SERVICE = 'MG00000000000000000000000000000000';
  public const MESSAGE = 'SM00000000000000000000000000000000';

  /** Twilio test credentials: a valid From number. */
  public const FROM = '+15005550006';
  public const TO = '+15005550010';

  /** Twilio test credentials: a To number that has opted out (error 21610). */
  public const OPTED_OUT = '+15005550004';

  /** Twilio test credentials: an invalid To number (error 21211). */
  public const INVALID = '+15005550001';

}
