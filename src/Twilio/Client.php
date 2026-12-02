<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Twilio;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;

/**
 * The one Twilio REST call this extension makes: create a message.
 *
 * Talks to the API directly over the PSR-18 HTTP client that CiviCRM already
 * ships (Guzzle), so the extension needs no Twilio SDK.
 *
 * @see https://www.twilio.com/docs/messaging/api/message-resource#create-a-message-resource
 */
class Client {

  public const API_BASE = 'https://api.twilio.com/2010-04-01';

  private ?ClientInterface $http;

  public function __construct(?ClientInterface $http = NULL) {
    $this->http = $http;
  }

  /**
   * POST /Accounts/{AccountSid}/Messages.json
   *
   * @param array<string, string> $params Twilio parameter names: To, Body,
   *   From or MessagingServiceSid, and optionally StatusCallback
   *
   * @return array the message resource Twilio returned (sid, status, …)
   *
   * @throws ApiException
   */
  public function createMessage(Credentials $credentials, array $params): array {
    $url = self::API_BASE . '/Accounts/' . rawurlencode($credentials->accountSid) . '/Messages.json';
    $request = new \GuzzleHttp\Psr7\Request(
      'POST',
      $url,
      [
        'Authorization' => 'Basic ' . base64_encode($credentials->username . ':' . $credentials->password),
        'Accept' => 'application/json',
        'Content-Type' => 'application/x-www-form-urlencoded',
        'User-Agent' => 'civicrm-twilio-sms',
      ],
      http_build_query($params, '', '&', PHP_QUERY_RFC1738),
    );

    try {
      $response = $this->http()->sendRequest($request);
    }
    catch (ClientExceptionInterface $e) {
      throw ApiException::transport($e);
    }

    $status = $response->getStatusCode();
    $data = json_decode((string) $response->getBody(), TRUE);
    if ($status >= 200 && $status < 300 && is_array($data) && !empty($data['sid']) && is_string($data['sid'])) {
      return $data;
    }
    throw ApiException::fromResponse($status, is_array($data) ? $data : NULL);
  }

  /**
   * @throws ApiException when CiviCRM's Guzzle predates PSR-18 (Guzzle 6)
   */
  private function http(): ClientInterface {
    if ($this->http === NULL) {
      // CiviCRM's bundled Guzzle; PSR-18 sendRequest() never throws on 4xx/5xx.
      $guzzle = new \GuzzleHttp\Client([
        'connect_timeout' => 10,
        'timeout' => 30,
      ]);
      if (!$guzzle instanceof ClientInterface) {
        throw new ApiException('CiviCRM\'s HTTP client (guzzlehttp/guzzle) is older than version 7, which sending SMS through Twilio needs.');
      }
      $this->http = $guzzle;
    }
    return $this->http;
  }

}
