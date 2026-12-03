<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Service;

use BlackBrickSoftware\CiviCRMSmsChat\Service\OptOut;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OptOutTest extends TestCase {

  /** Ordinary replies that contain a search term but are not keywords. */
  private const FILLER = ['see you this weekend', 'can you send it again', 'yesterday was fine', 'quite busy', 'we started already', 'Yes I will be there'];

  public static function keywords(): array {
    return [
      'STOP' => ['STOP', 'STOP'],
      'lower case' => ['stop', 'STOP'],
      'padded' => ["  Stop \n", 'STOP'],
      'STOPALL' => ['stopall', 'STOPALL'],
      'UNSUBSCRIBE' => ['Unsubscribe', 'UNSUBSCRIBE'],
      'CANCEL' => ['cancel', 'CANCEL'],
      'END' => ['End', 'END'],
      'QUIT' => ['quit', 'QUIT'],
      'REVOKE' => ['revoke', 'REVOKE'],
      'OPTOUT' => ['optout', 'OPTOUT'],
      'START' => ['start', 'START'],
      'YES' => ['Yes', 'YES'],
      'UNSTOP' => ['unstop', 'UNSTOP'],
      'in a sentence' => ['please stop texting me', NULL],
      'with punctuation' => ['STOP.', NULL],
      'two words' => ['opt out', NULL],
      'contains a keyword' => ['send it at the end', NULL],
      'empty' => ['', NULL],
    ];
  }

  #[DataProvider('keywords')]
  public function testKeyword(string $body, ?string $expected): void {
    $this->assertSame($expected, OptOut::keyword($body));
  }

  public function testOptOutAndOptIn(): void {
    $this->assertTrue(OptOut::isOptOut(' stop '));
    $this->assertFalse(OptOut::isOptOut('start'));
    $this->assertTrue(OptOut::isOptIn('UNSTOP'));
    $this->assertFalse(OptOut::isOptIn('stop'));
  }

  public function testLatestOptOut(): void {
    $found = OptOut::latest([
      ['id' => 3, 'body' => 'thanks'],
      ['id' => 2, 'body' => 'Stop'],
      ['id' => 1, 'body' => 'start'],
    ]);
    $this->assertSame(['id' => 2, 'body' => 'Stop', 'keyword' => 'STOP'], $found);
  }

  public function testLaterOptInCancels(): void {
    $this->assertNull(OptOut::latest([
      ['id' => 3, 'body' => 'YES'],
      ['id' => 2, 'body' => 'STOP'],
    ]));
  }

  public function testNothingFound(): void {
    $this->assertNull(OptOut::latest([['id' => 1, 'body' => 'stop it']]));
    $this->assertNull(OptOut::latest([]));
  }

  public function testFirstKeywordTellsAnOptInFromNoKeyword(): void {
    $this->assertSame(
      ['id' => 2, 'body' => 'yes', 'keyword' => 'YES', 'optOut' => FALSE],
      OptOut::firstKeyword([['id' => 3, 'body' => 'yesterday'], ['id' => 2, 'body' => 'yes'], ['id' => 1, 'body' => 'STOP']])
    );
    $this->assertSame(
      ['id' => 1, 'body' => 'STOP', 'keyword' => 'STOP', 'optOut' => TRUE],
      OptOut::firstKeyword([['id' => 2, 'body' => 'stop it'], ['id' => 1, 'body' => 'STOP']])
    );
    $this->assertNull(OptOut::firstKeyword([['id' => 1, 'body' => 'see you this weekend']]));
  }

  public function testAStopBehindManyMessagesThatMatchTheFilterStillCounts(): void {
    $history = [['body' => 'STOP']];
    for ($i = 0; $i < 60; $i++) {
      $history[] = ['body' => self::FILLER[$i % count(self::FILLER)]];
    }
    $fetch = self::fetcher($history);

    $found = OptOut::scan($fetch);

    $this->assertNotNull($found);
    $this->assertSame('STOP', $found['keyword']);
    $this->assertSame(1, $found['id']);
    $this->assertArrayNotHasKey('optOut', $found);
    $this->assertCount(2, $fetch->calls, 'the second batch holds the STOP');
  }

  public function testAStartAfterAStopAcrossABatchBoundaryClearsIt(): void {
    // Newest first: 49 other messages, then START (the last of the first
    // batch), then STOP (the first of the second).
    $history = [['body' => 'STOP'], ['body' => 'Start']];
    for ($i = 0; $i < OptOut::SCAN_BATCH - 1; $i++) {
      $history[] = ['body' => self::FILLER[$i % count(self::FILLER)]];
    }
    $fetch = self::fetcher($history);
    $this->assertNull(OptOut::scan($fetch));
    $this->assertCount(1, $fetch->calls, 'the START decides; older messages are not read');

    // Newest first: 50 other messages, then START and STOP in the second batch.
    $history = [['body' => 'STOP'], ['body' => 'Start']];
    for ($i = 0; $i < OptOut::SCAN_BATCH; $i++) {
      $history[] = ['body' => self::FILLER[$i % count(self::FILLER)]];
    }
    $fetch = self::fetcher($history);
    $this->assertNull(OptOut::scan($fetch));
    $this->assertCount(2, $fetch->calls);
  }

  public function testAStopAfterAStartAcrossABatchBoundaryCounts(): void {
    $history = [['body' => 'START'], ['body' => 'cancel']];
    for ($i = 0; $i < OptOut::SCAN_BATCH + 5; $i++) {
      $history[] = ['body' => self::FILLER[$i % count(self::FILLER)]];
    }
    $found = OptOut::scan(self::fetcher($history));
    $this->assertSame('CANCEL', $found['keyword'] ?? NULL);
    $this->assertSame(2, $found['id']);
  }

  public function testBatchesFollowOnFromTheLastMessageRead(): void {
    // Two messages share a date, so the cursor needs the id as well.
    $history = [];
    for ($i = 0; $i < 2 * OptOut::SCAN_BATCH + 3; $i++) {
      $history[] = ['body' => self::FILLER[$i % count(self::FILLER)]];
    }
    $fetch = self::fetcher($history, sameDate: TRUE);

    $this->assertNull(OptOut::scan($fetch));

    $this->assertCount(3, $fetch->calls);
    $this->assertNull($fetch->calls[0]);
    $this->assertSame(['at' => '2026-01-01 00:00:00', 'id' => 54], $fetch->calls[1]);
    $this->assertSame(['at' => '2026-01-01 00:00:00', 'id' => 4], $fetch->calls[2]);
    $this->assertSame(range(2 * OptOut::SCAN_BATCH + 3, 1), array_merge(...array_map(fn(array $batch) => array_column($batch, 'id'), $fetch->batches)), 'every message read once, newest first');
  }

  public function testNoMessages(): void {
    $fetch = self::fetcher([]);
    $this->assertNull(OptOut::scan($fetch));
    $this->assertCount(1, $fetch->calls);
  }

  public function testAFetcherThatDoesNotMoveOnEnds(): void {
    $batch = array_fill(0, 3, ['id' => 1, 'at' => '2026-01-01 00:00:00', 'body' => 'weekend']);
    $calls = 0;
    $this->assertNull(OptOut::scan(function () use ($batch, &$calls): array {
      $calls++;
      return $batch;
    }, 3));
    $this->assertSame(2, $calls);
  }

  public function testSearchTermsCoverEveryKeyword(): void {
    foreach (array_merge(OptOut::OPT_OUT_KEYWORDS, OptOut::OPT_IN_KEYWORDS) as $keyword) {
      $covered = array_filter(OptOut::SEARCH_TERMS, fn(string $term): bool => str_contains(strtolower($keyword), $term));
      $this->assertNotEmpty($covered, $keyword);
    }
  }

  /**
   * A batch reader over $history (oldest first) that reads as Context's
   * query does: only short messages containing a search term, newest first
   * by date and id, strictly before the cursor, OptOut::SCAN_BATCH at a time.
   *
   * @param array<int, array{body: string}> $history
   */
  private static function fetcher(array $history, bool $sameDate = FALSE): object {
    $rows = [];
    foreach (array_values($history) as $i => $message) {
      $rows[] = [
        'id' => $i + 1,
        'at' => $sameDate ? '2026-01-01 00:00:00' : date('Y-m-d H:i:s', strtotime('2026-01-01 00:00:00') + 60 * $i),
        'body' => $message['body'],
      ];
    }
    return new class($rows) {

      /** @var array<int, ?array> the cursor of each call */
      public array $calls = [];

      /** @var array<int, array> what each call returned */
      public array $batches = [];

      public function __construct(private array $rows) {}

      public function __invoke(?array $after): array {
        $this->calls[] = $after;
        $matching = array_filter($this->rows, function (array $row) use ($after): bool {
          $body = strtolower($row['body']);
          $term = array_filter(OptOut::SEARCH_TERMS, fn(string $t): bool => str_contains($body, $t));
          $before = $after === NULL
            || $row['at'] < $after['at']
            || ($row['at'] === $after['at'] && $row['id'] < $after['id']);
          return $term !== [] && mb_strlen($row['body']) <= 400 && $before;
        });
        usort($matching, fn(array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);
        return $this->batches[] = array_slice($matching, 0, OptOut::SCAN_BATCH);
      }

    };
  }

}
