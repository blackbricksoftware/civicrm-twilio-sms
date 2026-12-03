<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Webhook;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\Config;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ConfigurationException;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\RequestValidator;

/**
 * Checks a webhook request's X-Twilio-Signature. There is no unsigned mode:
 * with no secret to check against, every request fails.
 *
 * Only requests signed with a webhook SharedKey are accepted. Twilio signs
 * with a SharedKey the webhooks a webhook Rule applies it to (an exact-match
 * Rule for the callback URL covers incoming messages and status callbacks,
 * since Twilio drops the query string before matching; a DEFAULT Rule
 * covers every webhook of the account); such a request carries
 * X-Twilio-Webhooks-Signature-Settings naming the key and the algorithm
 * (HMAC-SHA1 or HMAC-SHA256), and is checked against
 * twiliosms_webhook_shared_key. A request without that header was not
 * signed with a SharedKey and fails. The setting may hold several
 * comma-separated secrets, for rotation.
 *
 * URLs the signature may cover:
 *  - the request URL as received (host header + request URI), under both
 *    https and http, since TLS often ends at a proxy in front of PHP;
 *  - twiliosms_webhook_base_url + the request's query string, when set, for
 *    sites Twilio reaches through a proxy that rewrites the URL.
 */
class WebhookVerifier {

  public const OK = 'ok';
  public const NO_SIGNATURE = 'no X-Twilio-Signature header';
  public const NOT_SHARED_KEY = 'not signed with a SharedKey (no X-Twilio-Webhooks-Signature-Settings header). Only SharedKey-signed webhooks are accepted: webhooks to this URL must be signed with a SharedKey, through a webhook Rule of the Twilio account (an exact-match Rule for the URL, or the DEFAULT Rule) whose Setting signs with it';
  public const NO_SHARED_KEY = 'signed with a SharedKey, and no webhook SharedKey secret is configured';
  public const UNREADABLE_SHARED_KEY = 'the stored webhook SharedKey secret cannot be decrypted (CIVICRM_CRED_KEYS)';
  public const BAD_ALGORITHM = 'unsupported signature algorithm';
  public const MISMATCH = 'signature does not match';

  /**
   * Results that are this site's configuration to fix, not the request's
   * fault. An unsupported algorithm is not among them: the algorithm is
   * named by a request header, and Twilio signs only with the two it
   * documents, both of which are supported.
   */
  public const MISCONFIGURED = [self::NO_SHARED_KEY, self::UNREADABLE_SHARED_KEY];

  public function __construct(private readonly Config $config) {}

  /**
   * self::OK, or the reason the request failed.
   */
  public function check(Request $request): string {
    if ($request->signature === '') {
      return self::NO_SIGNATURE;
    }
    $settings = RequestValidator::parseSettingsHeader($request->signatureSettings);
    if ($settings === NULL) {
      return self::NOT_SHARED_KEY;
    }
    $algorithm = $settings['algorithm'];
    if (!isset(RequestValidator::ALGORITHMS[$algorithm])) {
      return self::BAD_ALGORITHM;
    }
    try {
      $secrets = $this->config->webhookSharedKeys();
    }
    catch (ConfigurationException $e) {
      return self::UNREADABLE_SHARED_KEY;
    }
    if ($secrets === []) {
      return self::NO_SHARED_KEY;
    }
    $valid = RequestValidator::isValid(
      $request->signature,
      $secrets,
      $this->candidateUrls($request),
      $request->signedParams(),
      $request->unsignedBody(),
      $algorithm,
    );
    return $valid ? self::OK : self::MISMATCH;
  }

  /**
   * Whether a SharedKey secret is configured (for the system status check).
   */
  public function hasSecrets(): bool {
    return $this->config->hasWebhookSharedKey();
  }

  /**
   * @return string[]
   */
  public function candidateUrls(Request $request): array {
    $urls = [];
    if ($request->host !== '') {
      $path = str_starts_with($request->requestUri, '/') ? $request->requestUri : '/' . $request->requestUri;
      $schemes = $request->https ? ['https', 'http'] : ['http', 'https'];
      foreach ($schemes as $scheme) {
        $urls[] = $scheme . '://' . $request->host . $path;
      }
    }
    $base = $this->config->webhookBaseUrl();
    if ($base !== '') {
      $query = $request->query();
      $urls[] = $base . ($query !== '' ? '?' . $query : '');
    }
    return array_values(array_unique($urls));
  }

}
