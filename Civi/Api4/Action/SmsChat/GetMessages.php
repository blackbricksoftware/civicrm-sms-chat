<?php
declare(strict_types = 1);

namespace Civi\Api4\Action\SmsChat;

use BlackBrickSoftware\CiviCRMSmsChat\Service\Access;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Conversation;
use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;

/**
 * The thread for one contact, oldest-first, as normalized message DTOs.
 *
 * - No cursor: the newest `limit` messages.
 * - beforeId and beforeAt (the oldest message already displayed): the newest
 *   `limit` messages before it, to page back through history.
 * - sinceId (the newest id already displayed): every newer message, to poll;
 *   with changedSince, also messages already displayed whose record changed
 *   since then (less two minutes), e.g. a delivery reported as failed.
 *
 * countMatched is the number of messages returned, plus one when older
 * history exists.
 */
class GetMessages extends AbstractAction {

  /**
   * @var int
   * @required
   */
  protected $contactId;

  /**
   * Poll cursor: only messages with id greater than this.
   * @var int
   */
  protected $sinceId;

  /**
   * History cursor, with beforeAt: the id of the oldest message already
   * displayed (infinite scroll upward).
   * @var int
   */
  protected $beforeId;

  /**
   * History cursor, with beforeId: the activity_date_time of the oldest
   * message already displayed. Both are required for a page back in time.
   * @var string
   */
  protected $beforeAt;

  /**
   * Page size for the initial load and history pages (1 to 500).
   * @var int
   */
  protected $limit = 50;

  /**
   * Restrict to one line (SmsProvider id). 0 = messages attributable to no
   * current line; omit for all lines.
   * @var int
   */
  protected $lineId;

  /**
   * With sinceId: also return messages modified at or after this time
   * (YYYY-MM-DD HH:MM:SS, less two minutes).
   * @var string
   */
  protected $changedSince;

  public function _run(Result $result): void {
    $contactId = (int) $this->contactId;
    Access::assertCanView($contactId, $this->getCheckPermissions());

    $sinceId = self::optionalInt($this->sinceId);
    $beforeId = self::optionalInt($this->beforeId);
    $beforeAt = trim((string) $this->beforeAt);
    $before = ($beforeId && $beforeAt !== '') ? ['id' => $beforeId, 'at' => $beforeAt] : NULL;
    $limit = max(1, min((int) ($this->limit ?? 50), 500));

    $changedSince = trim((string) $this->changedSince);
    if ($changedSince === '') {
      $changedSince = NULL;
    }
    elseif (strtotime($changedSince) === FALSE) {
      throw new \CRM_Core_Exception('Parameter "changedSince" is not a valid date and time.');
    }

    $page = Conversation::messages($contactId, $sinceId, $before, $limit, $this->getCheckPermissions(), self::optionalInt($this->lineId), $changedSince);
    foreach ($page['messages'] as $message) {
      $result[] = $message;
    }
    // Older history is signalled by one more than the rows returned.
    $result->setCountMatched(count($page['messages']) + ($page['hasMore'] ? 1 : 0));
  }

  private static function optionalInt(mixed $value): ?int {
    return ($value === NULL || $value === '') ? NULL : (int) $value;
  }

}
