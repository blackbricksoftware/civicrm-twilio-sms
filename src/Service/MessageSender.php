<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\ApiException;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\Client;
use CRM_Twiliosms_ExtensionUtil as E;

/**
 * Sends one message for a provider row.
 *
 * In order: test mode (record only, never contact Twilio) → recipient guard
 * → credentials → sender (a Messaging Service, or else a single From
 * number) → Twilio. Any failure is
 * a SendFailure whose message names the provider row and what to fix. When
 * Twilio refuses a recipient who opted out, the message says so and how they
 * can opt back in.
 */
class MessageSender {

  public function __construct(
    private readonly Config $config,
    private readonly CredentialResolver $credentials,
    private readonly RecipientGuard $guard,
    private readonly CallbackUrls $callbackUrls,
    private readonly Client $client,
  ) {}

  /**
   * @throws SendFailure
   */
  public function send(ProviderRow $row, string $to, string $body): SendResult {
    $to = self::cleanNumber($to);
    if ($to === '') {
      throw new SendFailure($row->label() . ': no recipient phone number.');
    }

    if ($this->config->testMode()) {
      return new SendResult('TEST-' . strtoupper(bin2hex(random_bytes(8))), $row->from(), TRUE);
    }

    $refusal = $this->guard->refusal($to);
    if ($refusal !== NULL) {
      throw SendFailure::refused($refusal);
    }

    try {
      $credentials = $this->credentials->resolve($row);
    }
    catch (ConfigurationException $e) {
      throw new SendFailure($row->label() . ': ' . $e->getMessage(), 0, $e);
    }

    $params = ['To' => $to, 'Body' => $body];
    $from = NULL;
    if ($row->messagingServiceSid() !== '') {
      // Twilio chooses the sender; the row's From, if any, is not used.
      if (!CredentialResolver::isSid($row->messagingServiceSid(), 'MG')) {
        throw new SendFailure($row->label() . ': the MessagingServiceSid API parameter must be "MG" followed by 32 hexadecimal characters.');
      }
      $params['MessagingServiceSid'] = $row->messagingServiceSid();
    }
    else {
      if ($row->hasSeveralFromNumbers()) {
        throw new SendFailure($row->label() . ': its From API parameter lists several numbers, and a provider sends from one number only. Create one Twilio SMS provider per number, each with From=<that number>, or send through a Messaging Service (MessagingServiceSid=MG…).');
      }
      $from = $row->from();
      if ($from === NULL) {
        throw new SendFailure($row->label() . ': no sender configured. Add From=<number> or MessagingServiceSid=MG… to its API Parameters.');
      }
      $params['From'] = $from;
    }
    $statusCallback = $this->callbackUrls->status();
    if ($statusCallback !== NULL) {
      $params['StatusCallback'] = $statusCallback;
    }

    try {
      $message = $this->client->createMessage($credentials, $params);
    }
    catch (ApiException $e) {
      if ($e->isOptOut()) {
        throw SendFailure::optedOut(self::optOutMessage($row, $to, $from, (int) $e->twilioCode), $e);
      }
      $hint = $e->isAuthenticationFailure() ? sprintf(' Check the credentials in %s.', $credentials->source) : '';
      throw new SendFailure($row->label() . ': ' . $e->getMessage() . $hint, 0, $e);
    }

    return new SendResult((string) $message['sid'], $from, FALSE, isset($message['status']) ? (string) $message['status'] : NULL);
  }

  /**
   * Why Twilio refused a message to $to: the recipient opted out of texts
   * from the sender by texting STOP (or another opt-out keyword) to it, and
   * can text START to it to opt back in. START works for long code and
   * toll-free numbers alike.
   *
   * @param string|null $from the number the message was sent from; NULL when
   *   it was sent through a Messaging Service, where a STOP to any of its
   *   numbers opts the recipient out of the service
   */
  private static function optOutMessage(ProviderRow $row, string $to, ?string $from, int $code): string {
    if ($from === NULL) {
      return E::ts('%1: %2 has opted out of texts from this Messaging Service by texting STOP or another opt-out keyword to one of its numbers. They can text START to that number to receive texts again (Twilio error %3)', [
        1 => $row->label(),
        2 => $to,
        3 => $code,
      ]);
    }
    return E::ts('%1: %2 has opted out of texts from %3 by texting STOP or another opt-out keyword. They can text START to %3 to receive texts again (Twilio error %4)', [
      1 => $row->label(),
      2 => $to,
      3 => $from,
      4 => $code,
    ]);
  }

  /**
   * Strips formatting (spaces, dashes, dots, brackets) from a phone number,
   * keeping digits and a leading "+". A number without a country code is
   * passed to Twilio without one; Twilio documents E.164 (+15005550006).
   */
  public static function cleanNumber(string $number): string {
    $number = trim($number);
    $plus = str_starts_with($number, '+');
    $digits = preg_replace('/\D+/', '', $number) ?? '';
    return $digits === '' ? '' : ($plus ? '+' : '') . $digits;
  }

}
