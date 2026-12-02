<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Webhook;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\Config;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\CredentialResolver;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRows;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\RequestValidator;

/**
 * Checks a webhook request's X-Twilio-Signature. There is no unsigned mode:
 * with no secret to check against, every request fails.
 *
 * Secrets, chosen the way Twilio documents:
 *  - a request carrying X-Twilio-Webhooks-Signature-Settings was signed with
 *    a SharedKey: checked against twiliosms_webhook_shared_key, with the
 *    algorithm the header names;
 *  - any other request was signed with the account auth token (HMAC-SHA1):
 *    checked against twiliosms_webhook_auth_token, plus the Password of any
 *    active provider row whose Username is an Account SID, since that
 *    Password is the account's auth token.
 * Each setting may hold several comma-separated secrets, for rotation.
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
  public const NO_AUTH_TOKEN = 'signed with the auth token, and no webhook auth token is configured';
  public const NO_SHARED_KEY = 'signed with a SharedKey, and no webhook SharedKey secret is configured';
  public const BAD_ALGORITHM = 'unsupported signature algorithm';
  public const MISMATCH = 'signature does not match';

  public function __construct(
    private readonly Config $config,
    private readonly ProviderRows $rows,
  ) {}

  /**
   * self::OK, or the reason the request failed.
   */
  public function check(Request $request): string {
    if ($request->signature === '') {
      return self::NO_SIGNATURE;
    }
    $settings = RequestValidator::parseSettingsHeader($request->signatureSettings);
    if ($settings === NULL) {
      $algorithm = 'HMAC_SHA1';
      $secrets = $this->authTokens();
      if ($secrets === []) {
        return self::NO_AUTH_TOKEN;
      }
    }
    else {
      $algorithm = $settings['algorithm'];
      if (!isset(RequestValidator::ALGORITHMS[$algorithm])) {
        return self::BAD_ALGORITHM;
      }
      $secrets = $this->config->webhookSharedKeys();
      if ($secrets === []) {
        return self::NO_SHARED_KEY;
      }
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
   * Whether any secret at all is available (for the system status check).
   */
  public function hasSecrets(): bool {
    return $this->config->webhookSharedKeys() !== [] || $this->authTokens() !== [];
  }

  /**
   * @return string[]
   */
  public function authTokens(): array {
    $tokens = $this->config->webhookAuthTokens();
    foreach ($this->rows->all(TRUE) as $row) {
      if ($row->password !== '' && CredentialResolver::isSid($row->username, 'AC')) {
        $tokens[] = $row->password;
      }
    }
    return array_values(array_unique($tokens));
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
