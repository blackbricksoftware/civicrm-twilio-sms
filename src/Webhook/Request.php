<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Webhook;

/**
 * A webhook request from Twilio, as received.
 *
 * Parameters come from the raw body (form-encoded POST) or the query string
 * (GET), parsed here rather than taken from $_POST/$_GET: parameter names
 * stay exactly as sent, and nothing a CMS does to the superglobals (adding
 * slashes, for one) can change what the signature is checked against.
 */
final class Request {

  /**
   * @param array<string, string|string[]> $params the message parameters (POST body, or query for GET)
   */
  public function __construct(
    public readonly string $method,
    public readonly string $host,
    public readonly string $requestUri,
    public readonly bool $https,
    public readonly string $contentType,
    public readonly string $rawBody,
    public readonly array $params,
    public readonly string $signature,
    public readonly string $remoteAddress = '',
    public readonly string $signatureSettings = '',
  ) {}

  public static function fromGlobals(): self {
    $server = $_SERVER;
    $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
    $contentType = strtolower(trim(explode(';', (string) ($server['CONTENT_TYPE'] ?? $server['HTTP_CONTENT_TYPE'] ?? ''))[0]));
    $requestUri = (string) ($server['REQUEST_URI'] ?? '/');
    $rawBody = '';
    if ($method === 'POST') {
      $rawBody = (string) file_get_contents('php://input');
    }

    if ($method !== 'POST') {
      $params = self::parseUrlEncoded((string) (parse_url($requestUri, PHP_URL_QUERY) ?? ''));
    }
    elseif ($contentType === 'application/x-www-form-urlencoded') {
      $params = $rawBody !== '' ? self::parseUrlEncoded($rawBody) : self::fromSuperglobal($_POST);
    }
    elseif ($contentType === 'application/json') {
      $decoded = json_decode($rawBody, TRUE);
      $params = is_array($decoded) ? self::fromSuperglobal($decoded) : [];
    }
    else {
      $params = [];
    }

    $https = FALSE;
    if (isset($server['HTTPS']) && $server['HTTPS'] !== '' && strtolower((string) $server['HTTPS']) !== 'off') {
      $https = TRUE;
    }
    elseif (strtolower((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
      $https = TRUE;
    }

    return new self(
      $method,
      (string) ($server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? ''),
      $requestUri,
      $https,
      $contentType,
      $rawBody,
      $params,
      (string) ($server['HTTP_X_TWILIO_SIGNATURE'] ?? ''),
      (string) ($server['REMOTE_ADDR'] ?? ''),
      (string) ($server['HTTP_X_TWILIO_WEBHOOKS_SIGNATURE_SETTINGS'] ?? ''),
    );
  }

  /**
   * application/x-www-form-urlencoded, names kept verbatim (no PHP name
   * mangling, no [] arrays); a repeated name collects its values in a list.
   *
   * @return array<string, string|string[]>
   */
  public static function parseUrlEncoded(string $encoded): array {
    $params = [];
    foreach (explode('&', $encoded) as $pair) {
      if ($pair === '') {
        continue;
      }
      $parts = explode('=', $pair, 2);
      $name = urldecode($parts[0]);
      $value = urldecode($parts[1] ?? '');
      if (!array_key_exists($name, $params)) {
        $params[$name] = $value;
      }
      elseif (is_array($params[$name])) {
        $params[$name][] = $value;
      }
      else {
        $params[$name] = [$params[$name], $value];
      }
    }
    return $params;
  }

  /**
   * The first value of a parameter, NULL when absent.
   */
  public function param(string $name): ?string {
    if (!array_key_exists($name, $this->params)) {
      return NULL;
    }
    $value = $this->params[$name];
    if (is_array($value)) {
      $value = reset($value);
      return $value === FALSE ? NULL : (string) $value;
    }
    return (string) $value;
  }

  /**
   * The parameters the signature covers: the form body of a POST; nothing
   * for GET (the URL carries them) or a JSON body (covered by bodySHA256).
   *
   * @return array<string, string|string[]>
   */
  public function signedParams(): array {
    return $this->method === 'POST' && $this->contentType === 'application/x-www-form-urlencoded' ? $this->params : [];
  }

  /**
   * The body when the signed parameters do not cover it (a POST that is not
   * form-encoded), for the bodySHA256 check; NULL otherwise.
   */
  public function unsignedBody(): ?string {
    if ($this->method !== 'POST' || $this->contentType === 'application/x-www-form-urlencoded' || $this->rawBody === '') {
      return NULL;
    }
    return $this->rawBody;
  }

  /**
   * The query string of the URL as the client requested it.
   */
  public function query(): string {
    $position = strpos($this->requestUri, '?');
    return $position === FALSE ? '' : substr($this->requestUri, $position + 1);
  }

  /**
   * @param array $values
   * @return array<string, string|string[]>
   */
  private static function fromSuperglobal(array $values): array {
    $params = [];
    foreach ($values as $name => $value) {
      if (is_array($value)) {
        $params[(string) $name] = array_values(array_map(fn($v) => is_scalar($v) ? (string) $v : '', $value));
      }
      elseif (is_scalar($value) || $value === NULL) {
        $params[(string) $name] = (string) $value;
      }
    }
    return $params;
  }

}
