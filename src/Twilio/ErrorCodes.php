<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Twilio;

/**
 * Twilio error codes the extension explains in its own words.
 *
 * @see https://www.twilio.com/docs/api/errors
 */
final class ErrorCodes {

  /**
   * "Attempt to send to unsubscribed recipient": the recipient opted out of
   * texts from the sender by texting STOP or another opt-out keyword, and
   * Twilio refuses to send them more until they opt back in (START). Twilio
   * may report 21610 when the message is created, or only once the message
   * has failed (a message sent through a Messaging Service can be accepted
   * first). 30630 has the same title and meaning.
   *
   * Only codes whose sole meaning is an opt-out belong here. 30004 ("Message
   * blocked") does not: an opt-out is only one of its causes.
   *
   * @see https://www.twilio.com/docs/api/errors/21610
   * @see https://www.twilio.com/docs/api/errors/30630
   */
  public const OPT_OUT = [21610, 30630];

  public static function isOptOut(?int $code): bool {
    return $code !== NULL && in_array($code, self::OPT_OUT, TRUE);
  }

}
