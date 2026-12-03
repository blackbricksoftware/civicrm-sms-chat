<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Service;

/**
 * Opt-out and opt-in keywords in incoming messages.
 *
 * A message counts when its whole text, trimmed, is one of the keywords
 * (case-insensitive). These are the keywords carriers and providers such as
 * Twilio recognise; the provider may already block the number the reply was
 * sent to, but not the organisation's other lines.
 */
final class OptOut {

  public const OPT_OUT_KEYWORDS = ['STOP', 'STOPALL', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT', 'REVOKE', 'OPTOUT'];

  public const OPT_IN_KEYWORDS = ['START', 'YES', 'UNSTOP'];

  /**
   * Substrings that every keyword message contains, for a cheap first
   * filter in SQL (LIKE, case-insensitive) before the exact check here.
   */
  public const SEARCH_TERMS = ['stop', 'unsubscribe', 'cancel', 'end', 'quit', 'revoke', 'optout', 'start', 'yes'];

  /** Messages scan() asks for at a time. */
  public const SCAN_BATCH = 50;

  /**
   * The keyword a message consists of, upper-cased, or NULL.
   */
  public static function keyword(string $body): ?string {
    $word = strtoupper(trim($body));
    if (in_array($word, self::OPT_OUT_KEYWORDS, TRUE) || in_array($word, self::OPT_IN_KEYWORDS, TRUE)) {
      return $word;
    }
    return NULL;
  }

  public static function isOptOut(string $body): bool {
    return in_array(strtoupper(trim($body)), self::OPT_OUT_KEYWORDS, TRUE);
  }

  public static function isOptIn(string $body): bool {
    return in_array(strtoupper(trim($body)), self::OPT_IN_KEYWORDS, TRUE);
  }

  /**
   * The newest message that is an opt-out or opt-in keyword.
   *
   * @param iterable<array{body: string}> $messages incoming messages, newest first
   * @return array|null the message, with 'keyword' and 'optOut' (bool)
   *   added, or NULL when none is a keyword
   */
  public static function firstKeyword(iterable $messages): ?array {
    foreach ($messages as $message) {
      $body = (string) ($message['body'] ?? '');
      $keyword = self::keyword($body);
      if ($keyword !== NULL) {
        return $message + ['keyword' => $keyword, 'optOut' => self::isOptOut($body)];
      }
    }
    return NULL;
  }

  /**
   * The latest opt-out that no later opt-in cancels.
   *
   * @param iterable<array{body: string}> $messages incoming messages, newest first
   * @return array|null the opt-out message, with 'keyword' added, or NULL
   */
  public static function latest(iterable $messages): ?array {
    return self::optOutOnly(self::firstKeyword($messages));
  }

  /**
   * The latest opt-out that no later opt-in cancels, over a contact's whole
   * history: batches of messages are read newest first until one contains a
   * keyword message (the newest such message decides) or there are no more.
   *
   * @param callable(?array): array $fetch given NULL, the newest $batchSize
   *   messages; given ['at' => …, 'id' => …] of the last message of the
   *   previous batch, the next $batchSize messages strictly before it (by
   *   date, then id). Each message has 'id', 'at' and 'body'; newest first.
   * @return array|null the opt-out message, with 'keyword' added, or NULL
   */
  public static function scan(callable $fetch, int $batchSize = self::SCAN_BATCH): ?array {
    $after = NULL;
    while (TRUE) {
      $batch = array_values($fetch($after));
      $found = self::firstKeyword($batch);
      if ($found !== NULL) {
        return self::optOutOnly($found);
      }
      if ($batch === [] || count($batch) < $batchSize) {
        return NULL;
      }
      $last = $batch[count($batch) - 1];
      $next = ['at' => (string) ($last['at'] ?? ''), 'id' => (int) ($last['id'] ?? 0)];
      if ($next === $after) {
        // No progress: the batch did not move past the cursor.
        return NULL;
      }
      $after = $next;
    }
  }

  /**
   * A firstKeyword() result as an opt-out (without 'optOut'), or NULL when
   * it is an opt-in or nothing.
   */
  private static function optOutOnly(?array $found): ?array {
    if ($found === NULL || !$found['optOut']) {
      return NULL;
    }
    unset($found['optOut']);
    return $found;
  }

}
