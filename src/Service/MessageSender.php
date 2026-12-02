<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\ApiException;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\Client;

/**
 * Sends one message for a provider row.
 *
 * In order: test mode (record only, never contact Twilio) → recipient guard
 * → credentials → sender (Messaging Service or From) → Twilio. Any failure is
 * a SendFailure whose message names the provider row and what to fix.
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
      return new SendResult('TEST-' . strtoupper(bin2hex(random_bytes(8))), $row->fromFor($to), TRUE);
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
      if (!CredentialResolver::isSid($row->messagingServiceSid(), 'MG')) {
        throw new SendFailure($row->label() . ': the MessagingServiceSid API parameter must be "MG" followed by 32 hexadecimal characters.');
      }
      $params['MessagingServiceSid'] = $row->messagingServiceSid();
    }
    else {
      $from = $row->fromFor($to);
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
      $hint = $e->isAuthenticationFailure() ? sprintf(' Check the credentials in %s.', $credentials->source) : '';
      throw new SendFailure($row->label() . ': ' . $e->getMessage() . $hint, 0, $e);
    }

    return new SendResult((string) $message['sid'], $from, FALSE, isset($message['status']) ? (string) $message['status'] : NULL);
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
