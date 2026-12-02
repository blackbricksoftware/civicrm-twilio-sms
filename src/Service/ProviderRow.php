<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * One civicrm_sms_provider row that uses this provider.
 *
 * API Parameters this provider reads (names are case-insensitive):
 *  - From: the sending number (or alphanumeric sender ID). Several numbers
 *    may be given separated by "|": each recipient is then always sent from
 *    the same one of them, chosen from the recipient's number.
 *  - MessagingServiceSid: a Twilio Messaging Service (MG…) to send through
 *    instead; Twilio then chooses the sender and From is not sent.
 *  - AccountSid: the account (AC…) that owns an API key given as this row's
 *    Username, when no site-wide account SID is configured.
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

  /**
   * @return string[] the From value split on "|"
   */
  public function fromNumbers(): array {
    $numbers = array_map('trim', explode('|', $this->param('From')));
    return array_values(array_filter($numbers, fn(string $n): bool => $n !== ''));
  }

  public function messagingServiceSid(): string {
    return $this->param('MessagingServiceSid');
  }

  /**
   * The From number a message to $to goes out from: always the same one for
   * the same recipient. NULL when the row sends through a Messaging Service
   * or has no From.
   */
  public function fromFor(string $to): ?string {
    if ($this->messagingServiceSid() !== '') {
      return NULL;
    }
    $numbers = $this->fromNumbers();
    if ($numbers === []) {
      return NULL;
    }
    if (count($numbers) === 1) {
      return $numbers[0];
    }
    // The last 9 digits: the same for a number written with or without its
    // country code or trunk prefix ("(500) 555-0006", "+1 500 555 0006",
    // "0612345678", "+33 6 12 34 56 78"), as CiviCRM passes phones as stored.
    $key = substr(preg_replace('/\D+/', '', $to) ?? '', -9);
    return $numbers[abs(crc32($key)) % count($numbers)];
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
