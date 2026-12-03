<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Twilio;

/**
 * Twilio refused a request, or could not be reached.
 */
final class ApiException extends \RuntimeException {

  public function __construct(
    string $message,
    public readonly int $httpStatus = 0,
    public readonly ?int $twilioCode = NULL,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($message, 0, $previous);
  }

  /**
   * @param array|null $data decoded error body: {code, message, more_info, status}
   */
  public static function fromResponse(int $httpStatus, ?array $data): self {
    $code = isset($data['code']) && is_numeric($data['code']) ? (int) $data['code'] : NULL;
    $detail = isset($data['message']) && is_string($data['message']) && $data['message'] !== ''
      ? $data['message']
      : 'unexpected response';
    $message = $code !== NULL
      ? sprintf('Twilio error %d: %s (HTTP %d)', $code, $detail, $httpStatus)
      : sprintf('Twilio returned HTTP %d: %s', $httpStatus, $detail);
    return new self($message, $httpStatus, $code);
  }

  public static function transport(\Throwable $e): self {
    return new self('Could not reach Twilio: ' . $e->getMessage(), 0, NULL, $e);
  }

  public function isAuthenticationFailure(): bool {
    return $this->httpStatus === 401 || $this->twilioCode === 20003;
  }

  /**
   * Twilio refused the message because the recipient opted out of texts
   * from the sender.
   */
  public function isOptOut(): bool {
    return ErrorCodes::isOptOut($this->twilioCode);
  }

}
