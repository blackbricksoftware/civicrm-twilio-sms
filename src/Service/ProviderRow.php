<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * One civicrm_sms_provider row that uses this provider.
 *
 * API Parameters this provider reads (names are case-insensitive):
 *  - From: the number (or alphanumeric sender ID) the row sends from. One
 *    row sends from one number: a site with several numbers has one row
 *    per number.
 *  - MessagingServiceSid: a Twilio Messaging Service (MG…) to send through
 *    instead; Twilio then chooses the sender and From is not sent.
 *  - AccountSid: the account (AC…) that owns the API key given as this row's
 *    Username, when no site-wide account SID is configured.
 *
 * $password is the value as stored, which may be encrypted
 * (CredentialResolver decrypts it).
 */
final class ProviderRow {

  /**
   * @param array<string, string> $apiParams
   */
  public function __construct(
    public readonly int $id,
    public readonly string $title,
    public readonly string $username,
    #[\SensitiveParameter]
    public readonly string $password,
    public readonly array $apiParams,
    public readonly bool $isActive,
  ) {}

  /**
   * @param array $row civicrm_sms_provider values with api_params as raw text
   */
  public static function fromArray(array $row): self {
    return new self(
      (int) ($row['id'] ?? 0),
      (string) ($row['title'] ?? ''),
      trim((string) ($row['username'] ?? '')),
      trim((string) ($row['password'] ?? '')),
      ApiParams::parse((string) ($row['api_params'] ?? '')),
      !empty($row['is_active']),
    );
  }

  /**
   * For webhook requests that name the provider but not a row.
   */
  public static function none(): self {
    return new self(0, '', '', '', [], FALSE);
  }

  public function exists(): bool {
    return $this->id > 0;
  }

  public function param(string $name): string {
    return ApiParams::get($this->apiParams, $name);
  }

  public function messagingServiceSid(): string {
    return $this->param('MessagingServiceSid');
  }

  /**
   * Whether the From API parameter lists several numbers ("|"-separated),
   * which this provider does not accept on a row that sends from its From
   * (one without a Messaging Service). Empty entries are not numbers, so
   * "+15005550006|" lists one.
   */
  public function hasSeveralFromNumbers(): bool {
    return count($this->fromEntries()) > 1;
  }

  /**
   * The number this row sends from: its From API parameter, without a
   * stray "|". NULL when the row sends through a Messaging Service, has no
   * From, or lists several numbers in it.
   */
  public function from(): ?string {
    $entries = $this->fromEntries();
    if ($this->messagingServiceSid() !== '' || count($entries) !== 1) {
      return NULL;
    }
    return $entries[0];
  }

  /**
   * How messages name this row: 'Twilio SMS provider "Title" (id 3)'.
   */
  public function label(): string {
    if (!$this->exists()) {
      return 'Twilio SMS provider';
    }
    return sprintf('Twilio SMS provider "%s" (id %d)', $this->title, $this->id);
  }

  /**
   * The non-empty "|"-separated entries of the From API parameter.
   *
   * @return string[]
   */
  private function fromEntries(): array {
    $entries = array_map('trim', explode('|', $this->param('From')));
    return array_values(array_filter($entries, fn(string $entry): bool => $entry !== ''));
  }

  public function __debugInfo(): array {
    return [
      'id' => $this->id,
      'title' => $this->title,
      'username' => $this->username,
      'password' => $this->password === '' ? '' : '********',
      'apiParams' => $this->apiParams,
      'isActive' => $this->isActive,
    ];
  }

}
