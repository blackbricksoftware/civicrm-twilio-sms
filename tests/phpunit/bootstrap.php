<?php
declare(strict_types = 1);

/**
 * Unit tests run without CiviCRM: they cover the classes under src/ that do
 * not touch the database, with fakes for those that do. CiviCRM's own
 * classes that src/ refers to are stubbed below only as far as the tests
 * need.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (!class_exists('CRM_Twiliosms_ExtensionUtil')) {
  // phpcs:ignore
  class CRM_Twiliosms_ExtensionUtil {

    public static function ts($text, $params = []): string {
      foreach ($params as $key => $value) {
        if (is_int($key)) {
          $text = str_replace('%' . $key, (string) $value, $text);
        }
      }
      return $text;
    }

  }
}
