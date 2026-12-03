<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake;

use BlackBrickSoftware\CiviCRMSmsChat\Service\RecipientGuard;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Sender;
use Civi\Core\Lock\LockInterface;

/**
 * Sender with its lines, contact state, cache, lock and activity records
 * held in memory.
 */
class FakeSender extends Sender {

  public array $lines = [
    7 => ['id' => 7, 'title' => 'Main line', 'numbers' => ['+15005550006'], 'isDefault' => TRUE],
  ];

  /** @var array{recipient: ?string, blockers: string[], optOut: ?array} */
  public array $context = ['recipient' => '+15005550001', 'blockers' => [], 'optOut' => NULL];

  public FakeCache $cache;

  /** Whether another request holds the lock. */
  public bool $lockTaken = FALSE;

  /** @var FakeLock[] locks handed out */
  public array $locks = [];

  /** @var string[] names of the locks asked for */
  public array $lockNames = [];

  /** @var array<int, array> activity id => what was recorded */
  public array $activities = [];

  /** @var int[] */
  public array $deleted = [];

  /** @var array<int, array{0: int, 1: ?string, 2: string}> line data written to existing activities */
  public array $lineData = [];

  /** The delivery the provider is taken to have recorded (0: none). */
  public int $providerDelivery = 0;

  /** Thrown when the delivery is looked up. */
  public ?\Throwable $findFailure = NULL;

  /** Called when the contact's state is read. */
  public ?\Closure $onSendable = NULL;

  public int $sendableCalls = 0;

  private int $nextId = 100;

  public function __construct(public FakeConfig $fakeConfig = new FakeConfig(), public FakeLog $fakeLog = new FakeLog()) {
    parent::__construct($fakeConfig, new RecipientGuard($fakeConfig), $fakeLog);
    $this->cache = new FakeCache();
  }

  /**
   * @return string[] activity types recorded and not deleted
   */
  public function recordedTypes(): array {
    $types = [];
    foreach ($this->activities as $id => $activity) {
      if (!in_array($id, $this->deleted, TRUE)) {
        $types[] = $activity['type'];
      }
    }
    return $types;
  }

  protected function cache(): \CRM_Utils_Cache_Interface {
    return $this->cache;
  }

  protected function acquireLock(string $name): ?LockInterface {
    $this->lockNames[] = $name;
    if ($this->lockTaken) {
      return NULL;
    }
    return $this->locks[] = new FakeLock();
  }

  protected function lines(): array {
    return $this->lines;
  }

  protected function sendable(int $contactId): array {
    $this->sendableCalls++;
    if ($this->onSendable) {
      ($this->onSendable)($contactId);
    }
    return $this->context;
  }

  protected function createParent(int $contactId, int $senderContactId, string $subject, string $text, ?string $lineNumber, string $to): int {
    $id = ++$this->nextId;
    $this->activities[$id] = ['type' => 'SMS', 'contact' => $contactId, 'source' => $senderContactId, 'subject' => $subject, 'details' => $text, 'line' => $lineNumber, 'peer' => $to];
    return $id;
  }

  protected function maxActivityId(): int {
    return $this->nextId;
  }

  protected function deleteActivity(int $activityId): void {
    $this->deleted[] = $activityId;
  }

  protected function findDelivery(int $contactId, int $maxBefore, ?string $sid): int {
    if ($this->findFailure) {
      throw $this->findFailure;
    }
    return $this->providerDelivery > $maxBefore ? $this->providerDelivery : 0;
  }

  protected function writeLineData(int $activityId, ?string $lineNumber, string $to): void {
    $this->lineData[] = [$activityId, $lineNumber, $to];
  }

  protected function recordDelivery(int $contactId, int $senderContactId, string $text, ?string $result, ?string $lineNumber, string $to): int {
    $id = ++$this->nextId;
    $this->activities[$id] = ['type' => 'SMS delivery', 'contact' => $contactId, 'source' => $senderContactId, 'details' => $text, 'result' => $result, 'line' => $lineNumber, 'peer' => $to];
    return $id;
  }

}
