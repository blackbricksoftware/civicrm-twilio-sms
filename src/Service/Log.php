<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * The extension's log channel ("twiliosms"), behind a seam that tests can
 * replace. Never pass secrets in a message or its context.
 *
 * {placeholder}s are filled in here from scalar context values, because
 * CiviCRM's default file log writes the message as given; the context is
 * still passed on for loggers that use it.
 */
class Log {

  public function error(string $message, array $context = []): void {
    \Civi::log('twiliosms')->error(self::interpolate($message, $context), $context);
  }

  public function warning(string $message, array $context = []): void {
    \Civi::log('twiliosms')->warning(self::interpolate($message, $context), $context);
  }

  public function info(string $message, array $context = []): void {
    \Civi::log('twiliosms')->info(self::interpolate($message, $context), $context);
  }

  public function debug(string $message, array $context = []): void {
    \Civi::log('twiliosms')->debug(self::interpolate($message, $context), $context);
  }

  public static function interpolate(string $message, array $context): string {
    $replace = [];
    foreach ($context as $key => $value) {
      if (is_scalar($value) || $value === NULL || ($value instanceof \Stringable && !$value instanceof \Throwable)) {
        $replace['{' . $key . '}'] = (string) $value;
      }
    }
    return 'twiliosms: ' . strtr($message, $replace);
  }

}
