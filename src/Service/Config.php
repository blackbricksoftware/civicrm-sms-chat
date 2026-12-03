<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Service;

/**
 * Reads sms_chat_* settings and reports which are env-overridden.
 *
 * All reads go through Civi::settings(), so CiviCRM's own resolution order
 * applies: env var (`global_name`) → $civicrm_setting → DB → default.
 * isOverridden() lets the settings form freeze env-managed fields.
 */
class Config {

  /** Configuration settings, in settings-form order. */
  public const SETTINGS = [
    'sms_chat_environment_lockdown',
    'sms_chat_allowed_recipients',
    'sms_chat_test_mode',
    'sms_chat_details_preamble',
  ];

  public const BOOLEAN_SETTINGS = [
    'sms_chat_environment_lockdown',
    'sms_chat_test_mode',
    'sms_chat_details_preamble',
  ];

  /** Env var names, for messages that tell an admin what to set. */
  public const ENV = [
    'sms_chat_environment_lockdown' => 'CIVICRM_SMSCHAT_ENVIRONMENT_LOCKDOWN',
    'sms_chat_allowed_recipients' => 'CIVICRM_SMSCHAT_ALLOWED_RECIPIENTS',
    'sms_chat_test_mode' => 'CIVICRM_SMSCHAT_TEST_MODE',
    'sms_chat_details_preamble' => 'CIVICRM_SMSCHAT_DETAILS_PREAMBLE',
  ];

  /**
   * Allowed-recipient entries need at least this many digits: shorter ones
   * (a bare country code such as "+1") match far too many numbers.
   */
  public const MIN_ENTRY_DIGITS = 4;

  /**
   * An E.164 number has at most 15 digits, so a longer entry (two numbers
   * separated by a space, say) never matches one.
   */
  public const MAX_ENTRY_DIGITS = 15;

  /** Boolean values read as on, after trimming and lower-casing. */
  public const TRUE_VALUES = ['1', 'true', 'yes', 'on'];

  /** Boolean values read as off, after trimming and lower-casing. */
  public const FALSE_VALUES = ['0', 'false', 'no', 'off'];

  private readonly Log $log;

  private bool $environmentEntriesChecked = FALSE;

  /** @var array<string, true> boolean settings whose unrecognised value was logged */
  private array $unrecognisedLogged = [];

  public function __construct(?Log $log = NULL) {
    $this->log = $log ?? new Log();
  }

  public function get(string $key): mixed {
    return \Civi::settings()->get($key);
  }

  public function isOverridden(string $key): bool {
    return \Civi::settings()->getMandatory($key) !== NULL;
  }

  /**
   * The setting's declared default (settings/sms_chat.setting.php).
   */
  public function defaultValue(string $key): mixed {
    return \Civi::settings()->getDefault($key);
  }

  public function detailsPreamble(): bool {
    return $this->boolValue('sms_chat_details_preamble');
  }

  public function environmentLockdown(): bool {
    return $this->boolValue('sms_chat_environment_lockdown');
  }

  public function testMode(): bool {
    return $this->boolValue('sms_chat_test_mode');
  }

  /**
   * The allowed-recipients restriction, each entry reduced to "+digits" (a
   * full number or a prefix):
   *  - NULL when there is none: the setting is empty, or holds only
   *    separators;
   *  - an empty array, which matches no number, when the setting has entries
   *    but none of them contains a digit;
   *  - otherwise the entries that contain digits.
   *
   * @return string[]|null
   */
  public function recipientRestriction(): ?array {
    $entries = self::splitRecipients($this->readString('sms_chat_allowed_recipients'));
    if ($entries === []) {
      return NULL;
    }
    if (!$this->environmentEntriesChecked && $this->isOverridden('sms_chat_allowed_recipients')) {
      // The settings form refuses such entries; a value from the environment
      // never passes through it.
      $this->environmentEntriesChecked = TRUE;
      $this->logProblemEntries($entries);
    }
    $numbers = array_map([Lines::class, 'normalize'], $entries);
    return array_values(array_unique(array_filter($numbers, fn(string $number): bool => $number !== '')));
  }

  /**
   * The allowed-recipients list (see recipientRestriction()); empty when
   * there is no restriction or when it matches no number.
   *
   * @return string[]
   */
  public function allowedRecipients(): array {
    return $this->recipientRestriction() ?? [];
  }

  /**
   * Whether the allowed-recipients setting has entries but none with a
   * digit, so that no number is allowed.
   */
  public function allowedRecipientsMatchNothing(): bool {
    return $this->recipientRestriction() === [];
  }

  /**
   * Allowed-recipient entries, as configured, that have too few digits.
   *
   * @return string[]
   */
  public function shortAllowedRecipients(): array {
    return self::shortEntries(self::splitRecipients($this->readString('sms_chat_allowed_recipients')));
  }

  /**
   * Allowed-recipient entries, as configured, that have too many digits to
   * match any number.
   *
   * @return string[]
   */
  public function longAllowedRecipients(): array {
    return self::longEntries(self::splitRecipients($this->readString('sms_chat_allowed_recipients')));
  }

  /**
   * Split on commas, semicolons and line breaks only: an entry may contain
   * spaces ("+1 500 555 0006"), and splitting on them would turn its
   * country code into a prefix that matches everything.
   *
   * @return string[] entries as written, trimmed
   */
  public static function splitRecipients(string $raw): array {
    $entries = array_map('trim', preg_split('/[,;\r\n]+/', $raw) ?: []);
    return array_values(array_filter($entries, fn(string $entry): bool => $entry !== ''));
  }

  /**
   * The entries with at least one digit but fewer than MIN_ENTRY_DIGITS.
   *
   * @param string[] $entries
   * @return string[]
   */
  public static function shortEntries(array $entries): array {
    return array_values(array_filter($entries, function (string $entry): bool {
      $digits = self::digitCount($entry);
      return $digits > 0 && $digits < self::MIN_ENTRY_DIGITS;
    }));
  }

  /**
   * The entries with more than MAX_ENTRY_DIGITS digits.
   *
   * @param string[] $entries
   * @return string[]
   */
  public static function longEntries(array $entries): array {
    return array_values(array_filter($entries, fn(string $entry): bool => self::digitCount($entry) > self::MAX_ENTRY_DIGITS));
  }

  /**
   * Whether there are entries and none of them contains a digit.
   *
   * @param string[] $entries
   */
  public static function noEntryHasDigits(array $entries): bool {
    foreach ($entries as $entry) {
      if (self::digitCount($entry) > 0) {
        return FALSE;
      }
    }
    return $entries !== [];
  }

  /**
   * CiviCRM's own environment setting (Administer › System Settings ›
   * Debugging and Error Handling).
   */
  public function environment(): string {
    return (string) (\CRM_Core_Config::environment() ?: 'Production');
  }

  /**
   * Whether the non-production lockdown is in force right now.
   */
  public function lockdownActive(): bool {
    return $this->environmentLockdown() && $this->environment() !== 'Production';
  }

  /**
   * Boolean coercion tolerant of env-sourced strings. An empty value (an env
   * var that is set but blank) means the setting's default. "0", "false",
   * "no" and "off" are off; any other value is on, so a mistyped value never
   * turns the lockdown or test mode off. A value that is neither on nor off
   * is logged, once per setting.
   */
  public function boolValue(string $key): bool {
    $value = $this->get($key);
    if (is_bool($value)) {
      return $value;
    }
    if (is_int($value)) {
      return $value !== 0;
    }
    $value = is_scalar($value) ? strtolower(trim((string) $value)) : '';
    if ($value === '') {
      return (bool) $this->defaultValue($key);
    }
    if (in_array($value, self::FALSE_VALUES, TRUE)) {
      return FALSE;
    }
    $unrecognised = $this->unrecognisedBoolean($key);
    if ($unrecognised !== NULL && !isset($this->unrecognisedLogged[$key])) {
      $this->unrecognisedLogged[$key] = TRUE;
      $this->log->warning('{setting} ({env}) has the unrecognised value "{value}", which is read as on; use 1 or 0', [
        'setting' => $key,
        'env' => self::ENV[$key] ?? $key,
        'value' => $unrecognised,
      ]);
    }
    return TRUE;
  }

  /**
   * The value of a boolean setting, trimmed, when boolValue() does not
   * recognise it (and reads it as on); otherwise NULL.
   */
  public function unrecognisedBoolean(string $key): ?string {
    $value = $this->get($key);
    if (is_bool($value) || is_int($value) || !is_scalar($value)) {
      return NULL;
    }
    $value = trim((string) $value);
    $normalized = strtolower($value);
    if ($normalized === '' || in_array($normalized, self::TRUE_VALUES, TRUE) || in_array($normalized, self::FALSE_VALUES, TRUE)) {
      return NULL;
    }
    return $value;
  }

  protected function readString(string $key): string {
    $value = $this->get($key);
    return is_scalar($value) ? trim((string) $value) : '';
  }

  /**
   * Logs allowed-recipient entries that match too much or nothing.
   *
   * @param string[] $entries
   */
  private function logProblemEntries(array $entries): void {
    $short = self::shortEntries($entries);
    if ($short !== []) {
      $this->log->warning('allowed recipients entries with fewer than {min} digits match a very large range of numbers: {entries}', [
        'min' => self::MIN_ENTRY_DIGITS,
        'entries' => implode(', ', $short),
      ]);
    }
    $long = self::longEntries($entries);
    if ($long !== []) {
      $this->log->warning('allowed recipients entries with more than {max} digits never match a number (separate numbers with commas): {entries}', [
        'max' => self::MAX_ENTRY_DIGITS,
        'entries' => implode(', ', $long),
      ]);
    }
    if (self::noEntryHasDigits($entries)) {
      $this->log->warning('allowed recipients has a value but no entry contains a digit, so no number is allowed');
    }
  }

  private static function digitCount(string $entry): int {
    return strlen(preg_replace('/\D+/', '', $entry) ?? '');
  }

}
