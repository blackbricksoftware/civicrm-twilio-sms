<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * Parser for an SMS provider's "API Parameters" text.
 *
 * One `Name=value` pair per line. Each line is split at its first "=" only,
 * so values may themselves contain "=". (CiviCRM's
 * CRM_SMS_BAO_SmsProvider::getProviderInfo() splits at every "=" and keeps
 * only the first two pieces, which truncates such values; this extension
 * reads the raw column instead.)
 */
final class ApiParams {

  /**
   * @return array<string, string> name => value, names as written
   */
  public static function parse(string $text): array {
    $params = [];
    foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
      if (!str_contains($line, '=')) {
        continue;
      }
      [$name, $value] = explode('=', $line, 2);
      $name = trim($name);
      if ($name !== '') {
        $params[$name] = trim($value);
      }
    }
    return $params;
  }

  /**
   * Case-insensitive lookup; '' when absent.
   *
   * @param array<string, string> $params
   */
  public static function get(array $params, string $name): string {
    if (isset($params[$name])) {
      return $params[$name];
    }
    foreach ($params as $key => $value) {
      if (strcasecmp((string) $key, $name) === 0) {
        return $value;
      }
    }
    return '';
  }

}
