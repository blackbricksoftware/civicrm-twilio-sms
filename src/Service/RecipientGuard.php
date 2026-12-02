<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * Refuses messages to numbers that are not allowed, before anything reaches
 * Twilio:
 *  - when twiliosms_allowed_recipients is set, only numbers on it;
 *  - when the environment lockdown is in force (not Production) and the list
 *    is empty, nothing at all.
 */
class RecipientGuard {

  public function __construct(private readonly Config $config) {}

  /**
   * NULL when $to may be texted, otherwise the reason it may not.
   */
  public function refusal(string $to): ?string {
    $allowed = $this->config->allowedRecipients();
    if ($allowed === []) {
      if ($this->config->lockdownActive()) {
        return sprintf('Sending SMS is locked down in the "%s" environment and no allowed recipients are configured, so the message was not sent.', $this->config->environment());
      }
      return NULL;
    }
    if (self::matches($to, $allowed)) {
      return NULL;
    }
    return sprintf('%s is not on the allowed SMS recipients list, so the message was not sent.', $to);
  }

  /**
   * Whether $number is on the list. Entries are full numbers or prefixes,
   * compared digit by digit ("+1 500-555" is the prefix 1500555). A number
   * written without a "+" (no country code) only matches a full number on the
   * list that ends with it, and only when it has at least 10 digits.
   *
   * @param string[] $allowed
   */
  public static function matches(string $number, array $allowed): bool {
    $digits = self::digits($number);
    if ($digits === '') {
      return FALSE;
    }
    $international = str_starts_with(ltrim($number), '+');
    foreach ($allowed as $entry) {
      $entryDigits = self::digits($entry);
      if ($entryDigits === '') {
        continue;
      }
      if ($international) {
        if (str_starts_with($digits, $entryDigits)) {
          return TRUE;
        }
      }
      elseif (strlen($digits) >= 10 && str_ends_with($entryDigits, $digits)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private static function digits(string $value): string {
    return preg_replace('/\D+/', '', $value) ?? '';
  }

}
