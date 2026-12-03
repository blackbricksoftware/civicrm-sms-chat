<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Service;

use Civi\Api4\Activity;
use Civi\Api4\Contact;
use Civi\Api4\Phone;

/**
 * Everything the chat header/composer needs to render its state in one call:
 * who the contact is, which mobile numbers they have, whether they can be
 * texted (and if not, exactly why), which lines exist, and what the viewer
 * may do. No new permission model: `send SMS` governs sending, contact
 * visibility governs the rest.
 */
final class Context {

  public const MAX_CHARS = 460; // CRM_SMS_Provider::MAX_SMS_CHAR

  /** Every blocker, in the order they are reported. */
  public const BLOCKERS = ['no_permission', 'no_provider', 'deceased', 'do_not_sms', 'no_mobile', 'deleted', 'not_allowed', 'locked_down', 'opted_out'];

  /** At most this many other contacts sharing the number are named. */
  public const SHARED_VISIBLE_LIMIT = 25;

  /** Longer details cannot hold a keyword message, even with a preamble. */
  private const OPT_OUT_MAX_LENGTH = 400;

  /**
   * The getContext result (see SmsChat.getContext).
   */
  public static function build(int $contactId, bool $checkPermissions): array {
    $state = self::state($contactId, $checkPermissions);
    $config = \Civi::service(Config::class);
    $allowed = $config->allowedRecipients();
    $me = \CRM_Core_Session::getLoggedInContactID();

    return [
      'contact' => [
        'id' => (int) $state['contact']['id'],
        'displayName' => $state['contact']['display_name'],
        'contactType' => $state['contact']['contact_type'],
      ],
      'phones' => array_map(fn($p) => [
        'id' => (int) $p['id'],
        'phone' => $p['phone'],
        'numeric' => $p['phone_numeric'],
        'isPrimary' => (bool) $p['is_primary'],
      ], $state['usable']),
      'recipient' => $state['recipient'],
      'allPhones' => array_map(fn($p) => [
        'id' => (int) $p['id'],
        'phone' => $p['phone'],
        'type' => $p['phone_type_id:label'],
        'location' => $p['location_type_id:label'],
        'isPrimary' => (bool) $p['is_primary'],
        'isMobile' => $p['phone_type_id:name'] === 'Mobile',
      ], $state['phones']),
      'lines' => array_values($state['lines']),
      'canSms' => $state['blockers'] === [],
      'blockers' => $state['blockers'],
      'optOut' => $state['optOut'],
      'sharedWith' => self::sharedWith($contactId, $state['recipient'], $checkPermissions),
      'maxChars' => self::MAX_CHARS,
      // Safety posture, so the UI can say what will actually happen on Send.
      'sendMode' => $config->testMode() ? 'test' : 'live',
      'lockdown' => self::lockdown($allowed, $state['canSendPermission'], $config->lockdownActive(), $config->environment()),
      'canFilter' => self::canFilter(),
      // Same clock as the activities' dates (both written by PHP).
      'now' => date('Y-m-d H:i:s'),
      'viewer' => [
        'contactId' => $me ? (int) $me : NULL,
        'displayName' => $me ? (\CRM_Core_Session::singleton()->getLoggedInContactDisplayName() ?: NULL) : NULL,
      ],
    ];
  }

  /**
   * Whether the line filter (and line labels) work: the SMS_Chat custom
   * fields exist and are active. The same for every viewer, whether or not
   * they may view that custom group: the thread reads the fields without
   * permission checks (see Conversation::messages()).
   */
  public static function canFilter(): bool {
    return CustomData::available();
  }

  /**
   * The lockdown part of the getContext result. The allowed list holds
   * staff and testers' numbers, so only users who may send see it; its
   * length is reported to everyone.
   *
   * @param string[] $allowed Config::allowedRecipients()
   * @return array{active: bool, environment: string, allowed: string[], allowedCount: int}
   */
  public static function lockdown(array $allowed, bool $canSend, bool $active, string $environment): array {
    return [
      'active' => $active,
      'environment' => $environment,
      'allowed' => $canSend ? array_values($allowed) : [],
      'allowedCount' => count($allowed),
    ];
  }

  /**
   * What a send needs: the recipient number and the blockers, read without
   * permission checks (sending permission is the API layer's job).
   *
   * @return array{recipient: ?string, blockers: string[], optOut: ?array}
   */
  public static function sendable(int $contactId): array {
    $state = self::state($contactId, FALSE);
    return [
      'recipient' => $state['recipient'],
      'blockers' => $state['blockers'],
      'optOut' => $state['optOut'],
    ];
  }

  /**
   * Phones that can be texted: typed Mobile, with a numeric value. Core's
   * SMS send (which we mirror, never bypass) only texts numbers typed
   * Mobile.
   */
  public static function usablePhones(array $phones): array {
    return array_values(array_filter($phones, fn($p) => !empty($p['phone_numeric']) && ($p['phone_type_id:name'] ?? NULL) === 'Mobile'));
  }

  /**
   * The number a send goes to: the first usable phone, as E.164.
   */
  public static function recipientOf(array $usable): ?string {
    $first = $usable[0] ?? NULL;
    if ($first === NULL) {
      return NULL;
    }
    $phone = trim((string) ($first['phone'] ?? ''));
    return PhoneNumber::recipient($phone !== '' ? $phone : (string) ($first['phone_numeric'] ?? ''));
  }

  /**
   * @param array $contact Contact row (do_not_sms, is_deceased, is_deleted)
   * @param string|null $guardBlocker RecipientGuard::blocker() for the recipient
   * @return string[] in BLOCKERS order
   */
  public static function blockers(array $contact, ?string $recipient, bool $canSendPermission, bool $hasLines, ?string $guardBlocker, bool $optedOut): array {
    $found = [
      'no_permission' => !$canSendPermission,
      'no_provider' => !$hasLines,
      'deceased' => !empty($contact['is_deceased']),
      'do_not_sms' => !empty($contact['do_not_sms']),
      'no_mobile' => $recipient === NULL,
      'deleted' => !empty($contact['is_deleted']),
      'not_allowed' => $guardBlocker === RecipientGuard::NOT_ALLOWED,
      'locked_down' => $guardBlocker === RecipientGuard::LOCKED_DOWN,
      'opted_out' => $optedOut,
    ];
    return array_values(array_filter(self::BLOCKERS, fn(string $blocker): bool => $found[$blocker]));
  }

  private static function state(int $contactId, bool $checkPermissions): array {
    $contact = Contact::get($checkPermissions)
      ->addSelect('id', 'display_name', 'contact_type', 'do_not_sms', 'is_deceased', 'is_deleted')
      ->addWhere('id', '=', $contactId)
      ->execute()->first();
    if (!$contact) {
      throw new \CRM_Core_Exception('Contact not found or not visible');
    }

    // ALL phones, so the UI can explain "no_mobile" precisely: plenty of
    // contacts who text in have their number typed "Phone".
    $phones = (array) Phone::get($checkPermissions)
      ->addSelect('id', 'phone', 'phone_numeric', 'is_primary', 'phone_type_id:label', 'phone_type_id:name', 'location_type_id:label')
      ->addWhere('contact_id', '=', $contactId)
      ->addOrderBy('is_primary', 'DESC')
      ->addOrderBy('id', 'ASC')
      ->execute();
    $usable = self::usablePhones($phones);
    $recipient = self::recipientOf($usable);

    $lines = Lines::all();
    $canSendPermission = \CRM_Core_Permission::check('send SMS');
    $guardBlocker = \Civi::service(RecipientGuard::class)->blocker($recipient);
    $optOut = self::optOut($contactId);

    return [
      'contact' => $contact,
      'phones' => $phones,
      'usable' => $usable,
      'recipient' => $recipient,
      'lines' => $lines,
      'canSendPermission' => $canSendPermission,
      'optOut' => $optOut,
      'blockers' => self::blockers($contact, $recipient, $canSendPermission, $lines !== [], $guardBlocker, $optOut !== NULL),
    ];
  }

  /**
   * The contact's latest opt-out keyword reply with no later opt-in, however
   * old (OptOut::scan()).
   *
   * Only short incoming messages containing one of the keywords are read,
   * newest first, in batches; the exact check is OptOut's. The SMS_Chat line
   * of the reply is read without permission checks: it only names the line
   * of a message in a thread the viewer can already see.
   *
   * @return array{at: string, keyword: string, lineTitle: ?string}|null
   */
  private static function optOut(int $contactId): ?array {
    $typeId = (int) \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_type_id', 'Inbound SMS');
    if (!$typeId) {
      return NULL;
    }
    $found = OptOut::scan(
      fn(?array $after): array => self::optOutCandidates($contactId, $typeId, $after, OptOut::SCAN_BATCH),
      OptOut::SCAN_BATCH
    );
    if ($found === NULL) {
      return NULL;
    }
    $line = NULL;
    if (CustomData::available()) {
      $line = Activity::get(FALSE)
        ->addSelect('SMS_Chat.line_number')
        ->addWhere('id', '=', $found['id'])
        ->execute()->first()['SMS_Chat.line_number'] ?? NULL;
    }
    $lineInfo = Lines::byNumber($line ?: $found['preambleTo']);
    return [
      'at' => $found['at'],
      'keyword' => $found['keyword'],
      'lineTitle' => $lineInfo['title'] ?? NULL,
    ];
  }

  /**
   * One batch of the contact's short incoming messages that contain an
   * OptOut::SEARCH_TERMS substring, newest first, strictly before $after
   * (the date and id of the last message of the previous batch).
   *
   * @param array{at: string, id: int}|null $after
   * @return array<int, array{id: int, at: string, body: string, preambleTo: ?string}>
   */
  private static function optOutCandidates(int $contactId, int $typeId, ?array $after, int $limit): array {
    $params = [
      1 => [$contactId, 'Integer'],
      2 => [Conversation::targetRecordTypeId(), 'Integer'],
      3 => [$typeId, 'Integer'],
    ];
    $likes = [];
    foreach (OptOut::SEARCH_TERMS as $term) {
      $n = count($params) + 1;
      $params[$n] = ['%' . $term . '%', 'String'];
      $likes[] = "a.details LIKE %{$n}";
    }
    $before = '';
    if ($after !== NULL) {
      $at = count($params) + 1;
      $id = $at + 1;
      $params[$at] = [$after['at'], 'String'];
      $params[$id] = [$after['id'], 'Integer'];
      $before = "AND (a.activity_date_time < %{$at} OR (a.activity_date_time = %{$at} AND a.id < %{$id}))";
    }
    $dao = \CRM_Core_DAO::executeQuery(
      'SELECT a.id, a.activity_date_time, a.details
        FROM civicrm_activity a
        INNER JOIN civicrm_activity_contact ac ON ac.activity_id = a.id
        WHERE ac.contact_id = %1 AND ac.record_type_id = %2
          AND a.activity_type_id = %3 AND a.is_deleted = 0
          AND CHAR_LENGTH(a.details) <= ' . self::OPT_OUT_MAX_LENGTH . '
          AND (' . implode(' OR ', $likes) . ')
          ' . $before . '
        ORDER BY a.activity_date_time DESC, a.id DESC
        LIMIT ' . $limit,
      $params
    );
    $messages = [];
    while ($dao->fetch()) {
      [$body, $preambleTo] = Conversation::parseDetails((string) $dao->details, TRUE);
      $messages[] = [
        'id' => (int) $dao->id,
        'at' => (string) $dao->activity_date_time,
        'body' => $body,
        'preambleTo' => $preambleTo,
      ];
    }
    return $messages;
  }

  /**
   * Other contacts (not in the trash) with a phone ending in the same last
   * 10 digits as the recipient: core files a reply from that number on one
   * of them. The count covers all of them; only those the viewer may see
   * are named.
   *
   * @return array{count: int, visible: array<int, array{id: int, displayName: string}>}
   */
  private static function sharedWith(int $contactId, ?string $recipient, bool $checkPermissions): array {
    $none = ['count' => 0, 'visible' => []];
    $suffix = substr(preg_replace('/\D+/', '', (string) $recipient) ?? '', -10);
    if (strlen($suffix) < 7) {
      return $none;
    }
    try {
      $count = (int) \CRM_Core_DAO::singleValueQuery(
        'SELECT COUNT(DISTINCT p.contact_id)
          FROM civicrm_phone p
          INNER JOIN civicrm_contact c ON c.id = p.contact_id
          WHERE p.phone_numeric LIKE %1 AND p.contact_id <> %2 AND c.is_deleted = 0',
        [1 => ['%' . $suffix, 'String'], 2 => [$contactId, 'Integer']]
      );
      if ($count === 0) {
        return $none;
      }
      $visible = [];
      $phones = Phone::get($checkPermissions)
        ->addSelect('contact_id', 'contact_id.display_name')
        ->addWhere('phone_numeric', 'LIKE', '%' . $suffix)
        ->addWhere('contact_id', '!=', $contactId)
        ->addWhere('contact_id.is_deleted', '=', FALSE)
        ->addOrderBy('contact_id', 'ASC')
        ->setLimit(self::SHARED_VISIBLE_LIMIT * 4)
        ->execute();
      foreach ($phones as $phone) {
        $id = (int) $phone['contact_id'];
        if (!isset($visible[$id]) && count($visible) < self::SHARED_VISIBLE_LIMIT) {
          $visible[$id] = ['id' => $id, 'displayName' => (string) ($phone['contact_id.display_name'] ?? '')];
        }
      }
      return ['count' => $count, 'visible' => array_values($visible)];
    }
    catch (\Throwable $e) {
      // Advisory only: never let it break the chat.
      (new Log())->warning('could not look up other contacts sharing a number with contact {cid}: {error}', [
        'cid' => $contactId,
        'error' => $e->getMessage(),
        'exception' => $e,
      ]);
      return $none;
    }
  }

}
