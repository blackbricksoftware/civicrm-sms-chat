<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Service;

/**
 * The extension's log channel ("sms_chat"), behind a seam that tests can
 * replace.
 *
 * {placeholder}s are filled in here from scalar context values, because
 * CiviCRM's default file log writes the message as given; the context is
 * still passed on for loggers that use it.
 */
class Log {

  public function error(string $message, array $context = []): void {
    \Civi::log('sms_chat')->error(self::interpolate($message, $context), $context);
  }

  public function warning(string $message, array $context = []): void {
    \Civi::log('sms_chat')->warning(self::interpolate($message, $context), $context);
  }

  public function info(string $message, array $context = []): void {
    \Civi::log('sms_chat')->info(self::interpolate($message, $context), $context);
  }

  public function debug(string $message, array $context = []): void {
    \Civi::log('sms_chat')->debug(self::interpolate($message, $context), $context);
  }

  public static function interpolate(string $message, array $context): string {
    $replace = [];
    foreach ($context as $key => $value) {
      if (is_scalar($value) || $value === NULL || ($value instanceof \Stringable && !$value instanceof \Throwable)) {
        $replace['{' . $key . '}'] = (string) $value;
      }
    }
    return 'sms_chat: ' . strtr($message, $replace);
  }

}
