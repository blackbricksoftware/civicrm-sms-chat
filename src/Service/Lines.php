<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Service;

use Civi\Api4\SmsProvider;
use BlackBrickSoftware\CiviCRMSmsChat\Line\LineResolvers;

/**
 * The organisation's SMS "lines": one per active SmsProvider row of the
 * current domain (or of no domain). Display name = the provider's title
 * (installs already label their providers: that is the generic "name of the
 * phone number"); numbers come from the provider's LineResolver, when one
 * exists.
 */
final class Lines {

  /** Per-request cache. */
  private static ?array $lines = NULL;

  /**
   * @return array<int, array{id:int, title:string, numbers:string[], isDefault:bool}>
   *   keyed by provider id, default lines first, then by title.
   */
  public static function all(): array {
    if (self::$lines !== NULL) {
      return self::$lines;
    }
    $providers = SmsProvider::get(FALSE)
      ->addSelect('id', 'name', 'title', 'api_params', 'is_default')
      ->addWhere('is_active', '=', TRUE)
      ->addClause('OR', ['domain_id', '=', 'current_domain'], ['domain_id', 'IS NULL'])
      ->addOrderBy('is_default', 'DESC')
      ->addOrderBy('title', 'ASC')
      ->execute();

    $lines = [];
    foreach ($providers as $provider) {
      $numbers = [];
      try {
        $resolver = LineResolvers::for($provider);
        $numbers = $resolver ? $resolver->providerNumbers($provider) : [];
      }
      catch (\Throwable $e) {
        // A line without numbers still works; it is just not attributed.
        (new Log())->warning('could not read the numbers of SMS provider {id}: {error}', [
          'id' => $provider['id'],
          'error' => $e->getMessage(),
          'exception' => $e,
        ]);
      }
      $lines[(int) $provider['id']] = [
        'id' => (int) $provider['id'],
        'title' => (string) $provider['title'],
        'numbers' => self::normalizeAll($numbers),
        'isDefault' => (bool) $provider['is_default'],
      ];
    }
    return self::$lines = $lines;
  }

  /** The current line owning a given number, or NULL. */
  public static function byNumber(?string $number): ?array {
    return self::findByNumber(self::all(), $number);
  }

  /**
   * The line in $lines owning a given number, or NULL.
   *
   * @param array<int, array{numbers: string[]}> $lines
   */
  public static function findByNumber(array $lines, ?string $number): ?array {
    if ($number === NULL || $number === '') {
      return NULL;
    }
    $needle = self::normalize($number);
    if ($needle === '') {
      return NULL;
    }
    foreach ($lines as $line) {
      if (in_array($needle, $line['numbers'], TRUE)) {
        return $line;
      }
    }
    return NULL;
  }

  /**
   * Every number of every line in $lines.
   *
   * @param array<int, array{numbers: string[]}> $lines
   * @return string[]
   */
  public static function allNumbers(array $lines): array {
    $numbers = [];
    foreach ($lines as $line) {
      foreach ($line['numbers'] as $number) {
        $numbers[$number] = $number;
      }
    }
    return array_values($numbers);
  }

  /**
   * Canonical comparison form: digits with a leading '+'. Not a full E.164
   * normalizer (no country inference); good enough to match a provider's
   * configured number against what a webhook/activity carries.
   */
  public static function normalize(string $number): string {
    $digits = preg_replace('/\D+/', '', $number) ?? '';
    return $digits === '' ? '' : '+' . $digits;
  }

  /**
   * A sender with no digits (an alphanumeric sender ID) is not a line number.
   *
   * @param array $numbers
   * @return string[]
   */
  private static function normalizeAll(array $numbers): array {
    $normalized = [];
    foreach ($numbers as $number) {
      $number = is_scalar($number) ? self::normalize((string) $number) : '';
      if ($number !== '') {
        $normalized[$number] = $number;
      }
    }
    return array_values($normalized);
  }

  /**
   * @internal Clears the cached lines (tests, long-running processes).
   */
  public static function reset(): void {
    self::$lines = NULL;
  }

}
