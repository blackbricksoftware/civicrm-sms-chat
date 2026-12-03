<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Service;

use CRM_SmsChat_ExtensionUtil as E;

/**
 * Which recipients SMS Chat may text, before anything reaches a provider:
 *  - when sms_chat_allowed_recipients is set, only numbers on it, in every
 *    environment and in test mode (a value with no digits in it allows no
 *    number);
 *  - when the environment lockdown is in force (not Production) and the
 *    list is empty, nobody, unless test mode is on (test mode never contacts
 *    a provider).
 *
 * Sender refuses on it, and Context reports it as a blocker.
 */
class RecipientGuard {

  public const NOT_ALLOWED = 'not_allowed';

  public const LOCKED_DOWN = 'locked_down';

  public function __construct(private readonly Config $config) {}

  /**
   * NOT_ALLOWED, LOCKED_DOWN, or NULL when $to may be texted. With no
   * recipient, only the lockdown can block.
   */
  public function blocker(?string $to): ?string {
    $allowed = $this->config->recipientRestriction();
    if ($allowed !== NULL) {
      if ($to === NULL) {
        return NULL;
      }
      return self::matches($to, $allowed) ? NULL : self::NOT_ALLOWED;
    }
    if ($this->config->lockdownActive() && !$this->config->testMode()) {
      return self::LOCKED_DOWN;
    }
    return NULL;
  }

  /**
   * NULL when $to may be texted, otherwise the reason it may not.
   */
  public function refusal(string $to): ?string {
    return match ($this->blocker($to)) {
      self::NOT_ALLOWED => E::ts('%1 is not on the allowed-recipients list, so this message was not sent.', [1 => $to]),
      self::LOCKED_DOWN => E::ts('Sending is locked down in the "%1" environment and no allowed recipients are configured (Administer › System Settings › SMS Chat).', [1 => $this->config->environment()]),
      default => NULL,
    };
  }

  /**
   * Whether the E.164 number is on the list: equal to an entry, or starting
   * with it (entries are full numbers or prefixes). Both sides are compared
   * as "+digits".
   *
   * @param string[] $allowed
   */
  public static function matches(string $number, array $allowed): bool {
    $needle = Lines::normalize($number);
    if ($needle === '') {
      return FALSE;
    }
    foreach ($allowed as $entry) {
      $entry = Lines::normalize($entry);
      if ($entry !== '' && str_starts_with($needle, $entry)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
