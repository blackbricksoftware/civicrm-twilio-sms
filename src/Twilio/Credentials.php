<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Twilio;

/**
 * What the REST client authenticates with: an API key.
 *
 * $username is the API key SID (SK…) and $password its secret; $accountSid
 * is the account (AC…) the key belongs to. $source says where the values
 * came from, in words fit for an error message (never the values
 * themselves).
 */
final class Credentials {

  public function __construct(
    public readonly string $accountSid,
    public readonly string $username,
    #[\SensitiveParameter]
    public readonly string $password,
    public readonly string $source,
  ) {}

  /**
   * Keep the secret out of var_dump()/print_r() output and debug logs.
   */
  public function __debugInfo(): array {
    return [
      'accountSid' => $this->accountSid,
      'username' => $this->username,
      'password' => '********',
      'source' => $this->source,
    ];
  }

}
