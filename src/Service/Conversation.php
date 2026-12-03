<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Service;

use Civi\Api4\Activity;
use Civi\Api4\Contact;
use Civi\Api4\Generic\DAOGetAction;

/**
 * The per-contact SMS thread as normalized message DTOs.
 *
 * Renders `Inbound SMS` + `SMS delivery` activities targeting the contact,
 * NOT the parent `SMS` activity, which is one record per send JOB with N
 * targets (a mass blast is one activity with hundreds of targets). The
 * delivery activity is the per-recipient truth: rendered text, per-message
 * timestamp, provider message id, exactly one target. Direction comes from
 * the activity TYPE (core's inbound activities are self-referential:
 * source == target == sender, so source/target can't tell you).
 *
 * Which messages are shown is read through API4 WITH permission checks, so
 * activity ACLs apply to the chat exactly as they do to the activity list.
 * The SMS_Chat line values of those messages are read without (see
 * messages()).
 */
final class Conversation {

  public const TYPES = ['Inbound SMS', 'SMS delivery'];

  /**
   * Polls with changedSince also return rows modified up to this many
   * seconds before it (status changes, rows committed after a later id).
   */
  public const CHANGED_OVERLAP = 120;

  /**
   * Tags that activity details written as HTML contain: the preamble, and
   * what CiviCRM's rich-text editor produces when an activity is edited.
   * Only these are removed from HTML details; anything else that looks like
   * a tag ("<3", "x<y") is text.
   */
  private const KNOWN_TAGS = 'p|br|hr|div|span|a|ul|ol|li|blockquote|h[1-6]|strong|b|em|i|u|s|sub|sup|font|table|tbody|thead|tr|td|th';

  /**
   * Details written as HTML start with a block tag: the preamble and
   * rich-text edits start with <p>. Text that merely contains something
   * tag-like ("a<b and c>d") does not.
   */
  private const HTML_START = '~^\s*<(?:p|div|ul|ol|h[1-6]|blockquote|table|br|hr)\b[^>]*>~i';

  /**
   * A leading "From: … To: …" block, as written by this extension's preamble
   * option (Preamble::wrap) or by earlier inbound decoration. Greedy
   * captures on purpose: they are bounded by '<' / newline, and a lazy match
   * would stop at the first character since the tail is optional.
   */
  private const PREAMBLE = '~^\s*(?:<p>)?\s*From:\s*([^<\n]+)\s*(?:<br\s*/?>|\n)+\s*To:\s*([^<\n]+)\s*(?:</p>)?\s*(?:<hr\s*/?>)?\s*(.*)$~su';

  /** What the thread reads of each activity (see toDto()). */
  private const SELECT = ['id', 'activity_type_id:name', 'details', 'activity_date_time', 'result', 'source_contact_id', 'phone_number', 'status_id:name', 'subject', 'modified_date'];

  /** The SMS_Chat custom fields toDto() reads. */
  private const LINE_FIELDS = ['SMS_Chat.line_number', 'SMS_Chat.peer_number'];

  /** Zero-width and hair spaces; a joiner is kept between emoji. */
  private const INVISIBLE = '/[\x{200A}\x{200B}\x{200C}\x{FEFF}\x{2060}]|(?<![\p{Extended_Pictographic}\x{FE0F}\p{Emoji_Modifier}])\x{200D}|\x{200D}(?!\p{Extended_Pictographic})/u';

  /**
   * @param int $contactId
   * @param int|null $sinceId only messages with id > sinceId (poll cursor, oldest-first, uncapped)
   * @param array{at: string, id: int}|null $before history cursor: the oldest
   *   message the client holds; returns the newest $limit strictly before it
   * @param int $limit page size for the initial/history pages
   * @param bool $checkPermissions
   * @param int|null $lineId restrict to one line (SmsProvider id); 0 = messages
   *   attributable to no current line; NULL = every line. Ignored when the
   *   SMS_Chat custom fields are not available (CustomData::available()).
   * @param string|null $changedSince with $sinceId: also return rows modified
   *   since this time (less CHANGED_OVERLAP seconds)
   * @return array{messages: array, hasMore: bool}
   */
  public static function messages(int $contactId, ?int $sinceId, ?array $before, int $limit, bool $checkPermissions, ?int $lineId = NULL, ?string $changedSince = NULL): array {
    // The SMS_Chat values (line labels and the line filter) are read without
    // permission checks, so they work the same for viewers who may not view
    // that custom group: they repeat numbers the messages already show (the
    // From/To block of inbound details), and only this extension's display
    // uses them. Which messages are shown, in which pages, is decided by the
    // permission-checked query alone.
    $lineFields = CustomData::available();
    $lines = Lines::all();
    $threshold = ($sinceId && $changedSince !== NULL) ? self::changedThreshold($changedSince) : NULL;
    $cursor = static function (DAOGetAction $query) use ($sinceId, $before, $threshold): void {
      if ($sinceId) {
        // Incremental: everything newer than the cursor, plus rows already
        // held that changed recently.
        if ($threshold !== NULL) {
          $query->addClause('OR', ['id', '>', $sinceId], ['modified_date', '>=', $threshold]);
        }
        else {
          $query->addWhere('id', '>', $sinceId);
        }
      }
      elseif ($before && !empty($before['at']) && !empty($before['id'])) {
        // A history page. The cursor is the (date, id) tuple of the oldest
        // message the client holds, NOT the id alone: ids are not monotonic
        // with activity_date_time (imports, backdated sends, edited dates),
        // so an id-only cursor skips history.
        $query->addClause('OR',
          ['activity_date_time', '<', $before['at']],
          ['AND', [['activity_date_time', '=', $before['at']], ['id', '<', (int) $before['id']]]]
        );
      }
    };

    $query = self::thread($contactId, $checkPermissions)->addSelect(...self::SELECT);
    $cursor($query);

    // Line filter is applied SERVER-SIDE so a filtered view pages exactly like
    // the full thread (filtering client-side would leave near-empty pages and
    // walk the whole history to fill a screen).
    if ($lineId !== NULL && $lineFields) {
      $filter = self::lineFilter($lineId, $lines);
      if ($filter === FALSE) {
        return ['messages' => [], 'hasMore' => FALSE];
      }
      if (is_array($filter)) {
        $query->addWhere('id', 'IN', self::lineMessageIds($contactId, $filter, $cursor) ?: [0]);
      }
    }

    if ($sinceId) {
      // A poll: oldest first, uncapped.
      $rows = (array) $query
        ->addOrderBy('activity_date_time', 'ASC')->addOrderBy('id', 'ASC')
        ->execute();
      $hasMore = FALSE;
    }
    else {
      // Initial page (or a history page when $before is set): the newest
      // $limit, then flipped to chronological.
      $rows = (array) $query->setLimit($limit + 1)
        ->addOrderBy('activity_date_time', 'DESC')->addOrderBy('id', 'DESC')
        ->execute();
      $hasMore = count($rows) > $limit;
      $rows = array_reverse(array_slice($rows, 0, $limit));
    }

    if ($lineFields) {
      $rows = self::withLineFields($rows);
    }
    return ['messages' => self::toDtos($rows, $contactId, $lines), 'hasMore' => $hasMore];
  }

  /**
   * One message of the contact's thread by activity id, with its SMS_Chat
   * values, read without permission checks; NULL when it is not part of the
   * thread. (Send uses it for the message the user has just sent.)
   */
  public static function find(int $contactId, int $activityId): ?array {
    $query = self::thread($contactId, FALSE)
      ->addSelect(...self::SELECT)
      ->addWhere('id', '=', $activityId);
    if (CustomData::available()) {
      $query->addSelect(...self::LINE_FIELDS);
    }
    return self::toDtos((array) $query->execute(), $contactId, Lines::all())[0] ?? NULL;
  }

  /**
   * The DTO of a message just sent, built from what the sender knows (used
   * when the thread cannot read it back).
   *
   * @param array $sent as returned by Sender::send()
   */
  public static function sentDto(array $sent): array {
    $senderId = (int) ($sent['senderContactId'] ?? 0);
    try {
      $names = $senderId ? self::displayNames([$senderId]) : [];
    }
    catch (\Throwable $e) {
      $names = [];
    }
    $body = trim(self::removeInvisible((string) ($sent['text'] ?? '')));
    return [
      'id' => (int) $sent['id'],
      'direction' => 'out',
      'body' => $body,
      'line' => $sent['line'] ?? NULL,
      'lineId' => isset($sent['lineId']) ? (int) $sent['lineId'] : NULL,
      'lineTitle' => $sent['lineTitle'] ?? NULL,
      'peer' => $sent['peer'] ?? NULL,
      'at' => (string) ($sent['at'] ?? date('Y-m-d H:i:s')),
      'sid' => ($sent['sid'] ?? NULL) ?: NULL,
      'senderContactId' => $senderId ?: NULL,
      'senderName' => $names[$senderId] ?? NULL,
      'kind' => self::kind($body),
      'status' => 'Completed',
      'undelivered' => FALSE,
      'error' => NULL,
      'modified' => (string) ($sent['at'] ?? date('Y-m-d H:i:s')),
    ];
  }

  /**
   * One activity row as a message DTO.
   *
   * @param array $row Activity row (SELECT, plus LINE_FIELDS when available)
   * @param int $contactId the contact whose thread this is
   * @param array<int, string> $names contact id => display name
   * @param array $lines Lines::all()
   */
  public static function toDto(array $row, int $contactId, array $names, array $lines): array {
    $inbound = ($row['activity_type_id:name'] ?? NULL) === 'Inbound SMS';
    [$body, $preambleTo, $preambleFrom] = self::parseDetails((string) ($row['details'] ?? ''), $inbound);

    $line = $row['SMS_Chat.line_number'] ?? NULL;
    $peer = $row['SMS_Chat.peer_number'] ?? NULL;
    if ($inbound) {
      // Historical inbound may carry a From/To preamble instead of
      // structured fields: read it defensively, never assume it. Core also
      // stores the sender on every Inbound SMS activity (`phone_number`,
      // written by processInbound), which is what makes "which of the
      // contact's numbers sent this" answerable for all history.
      $line = $line ?: $preambleTo;
      $peer = $peer ?: $preambleFrom ?: ($row['phone_number'] ?? NULL);
    }
    $line = $line ? (Lines::normalize((string) $line) ?: NULL) : NULL;
    $peer = $peer ? (Lines::normalize((string) $peer) ?: NULL) : NULL;
    $lineInfo = Lines::findByNumber($lines, $line);

    $senderId = $inbound ? $contactId : (int) ($row['source_contact_id'] ?? 0);
    $status = isset($row['status_id:name']) && $row['status_id:name'] !== '' ? (string) $row['status_id:name'] : NULL;
    // com.blackbricksoftware.twiliosms marks a delivery Twilio reports as
    // undelivered or failed "Unreachable", with the reason as its subject.
    $undelivered = !$inbound && $status === 'Unreachable';
    $error = $undelivered ? (trim((string) ($row['subject'] ?? '')) ?: NULL) : NULL;

    return [
      'id' => (int) $row['id'],
      'direction' => $inbound ? 'in' : 'out',
      'body' => $body,
      'line' => $line,
      'lineId' => $lineInfo['id'] ?? NULL,
      'lineTitle' => $lineInfo['title'] ?? NULL,
      'peer' => $peer,
      'at' => $row['activity_date_time'] ?? NULL,
      'sid' => ($row['result'] ?? NULL) ?: NULL,
      'senderContactId' => $senderId ?: NULL,
      'senderName' => $names[$senderId] ?? NULL,
      'kind' => self::kind($body),
      'status' => $status,
      'undelivered' => $undelivered,
      'error' => $error,
      'modified' => ($row['modified_date'] ?? NULL) ?: NULL,
    ];
  }

  /**
   * The API4 clause selecting one line's messages.
   *
   * A row belongs to the line whose numbers include its SMS_Chat.line_number
   * or, for an inbound row without one, the To of its details preamble (the
   * same rule toDto() uses for lineId). Line 0 ("Unknown") is every row that
   * belongs to no line in $lines.
   *
   * @param array $lines Lines::all()
   * @return array|bool an API4 clause [operator, [conditions]]; TRUE when
   *   every row matches; FALSE when none can
   */
  public static function lineFilter(int $lineId, array $lines): array|bool {
    if ($lineId === 0) {
      $all = Lines::allNumbers($lines);
      if ($all === []) {
        return TRUE;
      }
      return ['OR', [
        ['AND', [
          ['SMS_Chat.line_number', 'IS NOT EMPTY'],
          ['SMS_Chat.line_number', 'NOT IN', $all],
        ]],
        ['AND', [
          ['SMS_Chat.line_number', 'IS EMPTY'],
          ['OR', [
            ['activity_type_id:name', '!=', 'Inbound SMS'],
            ['details', 'IS NULL'],
            ['details', 'NOT REGEXP', self::preamblePattern($all)],
          ]],
        ]],
      ]];
    }
    $numbers = $lines[$lineId]['numbers'] ?? [];
    if ($numbers === []) {
      return FALSE;
    }
    return ['OR', [
      ['SMS_Chat.line_number', 'IN', $numbers],
      ['AND', [
        ['SMS_Chat.line_number', 'IS EMPTY'],
        ['activity_type_id:name', '=', 'Inbound SMS'],
        ['details', 'REGEXP', self::preamblePattern($numbers)],
      ]],
    ]];
  }

  /**
   * A MySQL regular expression matching details whose leading preamble
   * (the shape parseDetails() strips) has one of $numbers as its To.
   *
   * @param string[] $numbers normalized "+digits" numbers, at least one
   */
  public static function preamblePattern(array $numbers): string {
    $digits = [];
    foreach ($numbers as $number) {
      $d = preg_replace('/\D+/', '', (string) $number) ?? '';
      if ($d !== '') {
        $digits[$d] = $d;
      }
    }
    if ($digits === []) {
      throw new \InvalidArgumentException('A preamble pattern needs at least one number.');
    }
    return "^[[:space:]]*(<p>)?[[:space:]]*From:[^<\n]*(<br ?/?>|[[:space:]])+To:[[:space:]]*[+]?(" . implode('|', $digits) . ')([^0-9]|$)';
  }

  /**
   * Activity `details` -> [body as text, preamble To, preamble From].
   *
   * - Inbound rows: a leading "From: … To: …" block is removed and its
   *   numbers returned. Outbound rows are never searched for one.
   * - HTML rows (starting with a block tag such as <p>, or an inbound
   *   preamble written with tags): line-ending tags become line breaks, the
   *   known tags are removed, and entities are decoded. Nothing else is
   *   treated as a tag, so "I <3 you" survives.
   * - Plain rows (outbound text, inbound without a preamble, a preamble
   *   written with line breaks only) are returned as typed.
   *
   * Zero-width characters are dropped from every row.
   */
  public static function parseDetails(string $details, bool $inbound = TRUE): array {
    $to = $from = NULL;
    $text = $details;
    $html = (bool) preg_match(self::HTML_START, $details);
    if ($inbound && preg_match(self::PREAMBLE, $details, $m, PREG_OFFSET_CAPTURE)) {
      $from = trim($m[1][0]) ?: NULL;
      $to = trim($m[2][0]) ?: NULL;
      $text = $m[3][0];
      // A preamble written with tags, or a body that starts with one, makes
      // the row HTML; tag-like text later in the body does not.
      $html = $html
        || self::containsKnownTags(substr($details, 0, $m[3][1]))
        || preg_match(self::HTML_START, $text);
    }
    if ($html) {
      $text = self::htmlToText($text);
    }
    return [trim(self::removeInvisible($text)), $to, $from];
  }

  /**
   * iOS "tapback" reactions arrive as ordinary SMS text: an emoji plus
   * "to «original»" (localized: "a «…»" in Spanish), or "Removed 👍 from
   * «…»", or the older word forms ("Liked “…”"). The whole message must
   * have that shape, quote closed at the end. Cosmetic classification.
   */
  public static function isTapback(string $body): bool {
    $s = trim(self::removeInvisible($body));
    return (bool) (
      preg_match('/^(Removed\s+)?(?:\p{Extended_Pictographic}|\p{Regional_Indicator}{2})[\x{FE0F}\x{200D}\x{20E3}\p{Extended_Pictographic}\p{Emoji_Modifier}]*\s+(to|from|a|de|para)\s+[“"«].*[”"»]\s*$/us', $s)
      || preg_match('/^(Liked|Loved|Laughed at|Emphasized|Disliked|Questioned)\s+[“"«].*[”"»]\s*$/us', $s)
    );
  }

  /**
   * Drops zero-width and hair spaces (iOS wraps tapback reactions in them),
   * keeping a zero-width joiner that joins two emoji (🏳️‍🌈).
   */
  public static function removeInvisible(string $text): string {
    return preg_replace(self::INVISIBLE, '', $text) ?? $text;
  }

  /**
   * The id of the "Activity Targets" record type of ActivityContact.
   */
  public static function targetRecordTypeId(): int {
    return (int) \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_ActivityContact', 'record_type_id', 'Activity Targets');
  }

  private static function kind(string $body): string {
    if ($body === '') {
      // e.g. a picture-only message: the provider recorded no text.
      return 'empty';
    }
    return self::isTapback($body) ? 'tapback' : 'message';
  }

  private static function containsKnownTags(string $details): bool {
    return (bool) preg_match('~<(?:' . self::KNOWN_TAGS . ')\b[^>]*>|</(?:' . self::KNOWN_TAGS . ')\s*>~i', $details);
  }

  private static function htmlToText(string $html): string {
    $text = str_replace(["\r\n", "\r"], "\n", $html);
    // A line break in the source right after a line-ending tag is the same
    // break, not a second one.
    $text = preg_replace('~(?:<br\b[^>]*>|<hr\b[^>]*>|</(?:p|div|li|h[1-6]|blockquote|tr)\s*>)[ \t]*\n?~i', "\n", $text) ?? $text;
    $text = preg_replace('~</?(?:' . self::KNOWN_TAGS . ')\b[^>]*>~i', '', $text) ?? $text;
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // Rich-text editors write runs of spaces as &nbsp;.
    $text = str_replace("\u{00A0}", ' ', $text);
    return preg_replace("~\n{3,}~", "\n\n", $text) ?? $text;
  }

  /**
   * The contact's thread: Inbound SMS and SMS delivery activities that
   * target the contact and are not deleted. Nothing is selected yet.
   */
  private static function thread(int $contactId, bool $checkPermissions): DAOGetAction {
    return Activity::get($checkPermissions)
      ->addJoin('ActivityContact AS sms_target', 'INNER', ['sms_target.activity_id', '=', 'id'])
      // In WHERE rather than ON: a join the API declines to make then fails
      // the query instead of dropping the contact condition.
      ->addWhere('sms_target.contact_id', '=', $contactId)
      ->addWhere('sms_target.record_type_id', '=', self::targetRecordTypeId())
      ->addWhere('activity_type_id:name', 'IN', self::TYPES)
      ->addWhere('is_deleted', '=', FALSE);
  }

  /**
   * Ids of the contact's messages that belong to a line ($filter, from
   * lineFilter()) and pass $cursor, read without permission checks (see
   * messages()). The permission-checked query then chooses among them.
   *
   * @param \Closure(DAOGetAction): void $cursor
   * @return int[]
   */
  private static function lineMessageIds(int $contactId, array $filter, \Closure $cursor): array {
    $query = self::thread($contactId, FALSE)
      ->addSelect('id')
      ->addClause($filter[0], ...$filter[1]);
    $cursor($query);
    $ids = [];
    foreach ($query->execute() as $row) {
      $ids[] = (int) $row['id'];
    }
    return $ids;
  }

  /**
   * $rows with their SMS_Chat values, read without permission checks for
   * exactly these activities (see messages()).
   */
  private static function withLineFields(array $rows): array {
    $ids = [];
    foreach ($rows as $row) {
      $ids[] = (int) $row['id'];
    }
    if ($ids === []) {
      return $rows;
    }
    $values = [];
    $found = Activity::get(FALSE)
      ->addSelect('id', ...self::LINE_FIELDS)
      ->addWhere('id', 'IN', $ids)
      ->execute();
    foreach ($found as $value) {
      $values[(int) $value['id']] = $value;
    }
    foreach ($rows as $i => $row) {
      foreach (self::LINE_FIELDS as $field) {
        $rows[$i][$field] = $values[(int) $row['id']][$field] ?? NULL;
      }
    }
    return $rows;
  }

  /**
   * @return array[] DTOs
   */
  private static function toDtos(array $rows, int $contactId, array $lines): array {
    $senderIds = [];
    foreach ($rows as $row) {
      if (!empty($row['source_contact_id'])) {
        $senderIds[] = (int) $row['source_contact_id'];
      }
    }
    $names = self::displayNames(array_merge($senderIds, [$contactId]));
    $messages = [];
    foreach ($rows as $row) {
      $messages[] = self::toDto($row, $contactId, $names, $lines);
    }
    return $messages;
  }

  /**
   * The threshold for changedSince, or NULL when it is not a date and time.
   */
  private static function changedThreshold(string $changedSince): ?string {
    $time = strtotime($changedSince);
    return $time === FALSE ? NULL : date('Y-m-d H:i:s', $time - self::CHANGED_OVERLAP);
  }

  /**
   * @param int[] $contactIds
   * @return array<int, string>
   */
  private static function displayNames(array $contactIds): array {
    $ids = array_values(array_unique(array_filter($contactIds)));
    if ($ids === []) {
      return [];
    }
    $names = [];
    // FALSE: names of the staff who sent messages must show even when the
    // viewer can't otherwise see those contacts.
    foreach (Contact::get(FALSE)->addSelect('id', 'display_name')->addWhere('id', 'IN', $ids)->execute() as $c) {
      $names[(int) $c['id']] = (string) $c['display_name'];
    }
    return $names;
  }

}
