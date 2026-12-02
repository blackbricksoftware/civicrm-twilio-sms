<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Twilio;

/**
 * Twilio webhook signatures (the X-Twilio-Signature request header).
 *
 * Twilio signs each webhook request with a secret: the auth token of the
 * account that owns the phone number (HMAC-SHA1), or, when the account's
 * webhook settings say so, a SharedKey secret (HMAC-SHA1 or HMAC-SHA256). A
 * SharedKey-signed request names the key and algorithm in the
 * X-Twilio-Webhooks-Signature-Settings header.
 *
 * The signed string is the full URL Twilio requested, followed by every POST
 * parameter sorted by name and appended as name + value with no delimiters;
 * the HMAC is base64-encoded. GET requests sign the URL alone. Requests with
 * a JSON body sign the URL alone too and carry a bodySHA256 query parameter
 * holding the hex SHA-256 of the body.
 *
 * Twilio is not consistent about whether the signed URL includes the default
 * port, so each URL is checked both with and without it (as Twilio's own
 * helper libraries do).
 *
 * @see https://www.twilio.com/docs/usage/webhooks/webhooks-security
 * @see https://www.twilio.com/docs/usage/webhooks/webhook-shared-keys
 */
final class RequestValidator {

  /** Header naming the SharedKey and algorithm: key=<sharedKeyId>,algorithm=<algorithm> */
  public const SETTINGS_HEADER = 'X-Twilio-Webhooks-Signature-Settings';

  /** Twilio algorithm name => PHP hash name. */
  public const ALGORITHMS = [
    'HMAC_SHA1' => 'sha1',
    'HMAC_SHA256' => 'sha256',
  ];

  /**
   * @param array<string, string|string[]> $params POST parameters
   * @param string $algorithm a key of self::ALGORITHMS
   */
  public static function computeSignature(string $secret, string $url, array $params = [], string $algorithm = 'HMAC_SHA1'): string {
    $hash = self::ALGORITHMS[strtoupper($algorithm)] ?? NULL;
    if ($hash === NULL) {
      throw new \InvalidArgumentException('Unsupported webhook signature algorithm: ' . $algorithm);
    }
    ksort($params, SORT_STRING);
    $data = $url;
    foreach ($params as $name => $value) {
      $values = is_array($value) ? array_values(array_unique(array_map('strval', $value))) : [(string) $value];
      sort($values, SORT_STRING);
      foreach ($values as $item) {
        $data .= $name . $item;
      }
    }
    return base64_encode(hash_hmac($hash, $data, $secret, TRUE));
  }

  /**
   * Parses the X-Twilio-Webhooks-Signature-Settings header.
   *
   * @return array{key: string, algorithm: string}|null NULL when the header
   *   is absent or empty, meaning the request was signed with the auth token
   *   (HMAC_SHA1). The algorithm is upper-cased; it may be one this class
   *   does not support.
   */
  public static function parseSettingsHeader(string $header): ?array {
    if (trim($header) === '') {
      return NULL;
    }
    $settings = ['key' => '', 'algorithm' => 'HMAC_SHA1'];
    foreach (explode(',', $header) as $part) {
      $pair = explode('=', $part, 2);
      if (count($pair) !== 2) {
        continue;
      }
      $name = strtolower(trim($pair[0]));
      $value = trim($pair[1]);
      if ($name === 'key') {
        $settings['key'] = $value;
      }
      elseif ($name === 'algorithm' && $value !== '') {
        $settings['algorithm'] = strtoupper($value);
      }
    }
    return $settings;
  }

  /**
   * Whether $signature matches any combination of secret and URL.
   *
   * @param string[] $secrets
   * @param string[] $urls the URLs Twilio may have requested
   * @param array<string, string|string[]> $params form POST parameters; empty for GET
   * @param string|null $rawBody a request body the form parameters do not cover
   *   (JSON); NULL for form POSTs and GET. Such a body is only accepted when the
   *   signed URL carries a bodySHA256 that matches it, as Twilio's own
   *   validators require.
   * @param string $algorithm a key of self::ALGORITHMS; anything else never validates
   */
  public static function isValid(string $signature, array $secrets, array $urls, array $params = [], ?string $rawBody = NULL, string $algorithm = 'HMAC_SHA1'): bool {
    if ($signature === '' || !isset(self::ALGORITHMS[strtoupper($algorithm)])) {
      return FALSE;
    }
    $candidates = [];
    foreach ($urls as $url) {
      foreach (self::portVariants($url) as $variant) {
        $candidates[$variant] = TRUE;
      }
    }
    foreach (array_keys($candidates) as $url) {
      $bodyHash = self::bodyHashParameter((string) $url);
      if ($bodyHash !== NULL) {
        // JSON body: the URL alone is signed and the body must match its hash.
        if ($rawBody === NULL || !hash_equals(strtolower($bodyHash), hash('sha256', $rawBody))) {
          continue;
        }
        $signed = [];
      }
      elseif ($rawBody !== NULL) {
        // A body nothing in the signature covers.
        continue;
      }
      else {
        $signed = $params;
      }
      foreach ($secrets as $secret) {
        if ($secret !== '' && hash_equals(self::computeSignature($secret, (string) $url, $signed, $algorithm), $signature)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * The URL as given, with any port removed, and with the scheme's default
   * port added when it has none.
   *
   * @return string[]
   */
  public static function portVariants(string $url): array {
    $parts = parse_url($url);
    if ($parts === FALSE || empty($parts['scheme']) || empty($parts['host'])) {
      return [$url];
    }
    $defaultPort = match (strtolower($parts['scheme'])) {
      'https' => 443,
      'http' => 80,
      default => NULL,
    };
    $variants = [$url, self::buildUrl($parts, NULL)];
    if (!isset($parts['port']) && $defaultPort !== NULL) {
      $variants[] = self::buildUrl($parts, $defaultPort);
    }
    return array_values(array_unique($variants));
  }

  private static function buildUrl(array $parts, ?int $port): string {
    $url = $parts['scheme'] . '://';
    if (isset($parts['user'])) {
      $url .= $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@';
    }
    $url .= $parts['host'];
    if ($port !== NULL) {
      $url .= ':' . $port;
    }
    $url .= $parts['path'] ?? '';
    if (isset($parts['query'])) {
      $url .= '?' . $parts['query'];
    }
    if (isset($parts['fragment'])) {
      $url .= '#' . $parts['fragment'];
    }
    return $url;
  }

  private static function bodyHashParameter(string $url): ?string {
    $query = parse_url($url, PHP_URL_QUERY);
    if (!is_string($query) || !str_contains($query, 'bodySHA256=')) {
      return NULL;
    }
    parse_str($query, $values);
    $hash = $values['bodySHA256'] ?? NULL;
    return is_string($hash) && $hash !== '' ? $hash : NULL;
  }

}
