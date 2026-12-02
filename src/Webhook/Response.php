<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Webhook;

/**
 * What a webhook request is answered with. Twilio reads a 2xx answer to a
 * messaging webhook as TwiML, so successes send an empty <Response/>.
 */
final class Response {

  public function __construct(
    public readonly int $status,
    public readonly string $body,
    public readonly string $contentType,
  ) {}

  public static function ok(): self {
    return new self(200, '<?xml version="1.0" encoding="UTF-8"?><Response/>', 'text/xml; charset=utf-8');
  }

  public static function forbidden(): self {
    return new self(403, "Forbidden\n", 'text/plain; charset=utf-8');
  }

  public static function badRequest(string $reason): self {
    return new self(400, $reason . "\n", 'text/plain; charset=utf-8');
  }

  public static function serverError(): self {
    return new self(500, "Internal Server Error\n", 'text/plain; charset=utf-8');
  }

}
