<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * The URLs Twilio calls: the inbound webhook (configured on each phone number
 * in Twilio) and the delivery-status callback (sent with each message).
 *
 * Both go to CiviCRM's SMS callback route with provider=<provider name>; the
 * status callback adds status=1, which makes CiviCRM call the provider's
 * callback() instead of inbound(). With twiliosms_webhook_base_url set, both
 * are addressed to that base URL instead of CiviCRM's own.
 */
class CallbackUrls {

  public function __construct(private readonly Config $config) {}

  public function inbound(): string {
    return $this->build(['provider' => Config::PROVIDER_NAME]);
  }

  /**
   * NULL when status callbacks are turned off or no absolute URL can be made
   * (for example a command-line run with no base URL configured).
   */
  public function status(): ?string {
    if (!$this->config->statusCallbacks()) {
      return NULL;
    }
    $url = $this->build(['provider' => Config::PROVIDER_NAME, 'status' => '1']);
    return preg_match('#^https?://[^/?\#]+#i', $url) ? $url : NULL;
  }

  /**
   * @param array<string, string> $query
   */
  protected function build(array $query): string {
    $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    $base = $this->config->webhookBaseUrl();
    if ($base !== '') {
      return $base . '?' . $queryString;
    }
    return (string) \CRM_Utils_System::url('civicrm/sms/callback', $queryString, TRUE, NULL, FALSE, TRUE);
  }

}
