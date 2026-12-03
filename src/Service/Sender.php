<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Service;

use Civi\Api4\Activity;
use CRM_SmsChat_ExtensionUtil as E;

/**
 * Sends one chat message and records it the way CiviCRM's own SMS send does.
 *
 * Why not CRM_Activity_BAO_Activity::sendSMSMessage()? It swallows provider
 * failures: some providers (org.civicrm.sms.twilio) return a PEAR_Error
 * instead of throwing, so core reports success on API rejects. A chat UI
 * must surface real failures, so this talks to the provider directly and
 * replicates the three things core does around it (recipient resolution,
 * provider params contact_id / parent_activity_id / To, and the target
 * ActivityContact row) while checking the provider's return value.
 *
 * Records, mirroring core: one parent `SMS` activity (source = sender,
 * target = contact, subject naming the line), plus the per-recipient
 * `SMS delivery` activity the provider creates (which is what the thread
 * renders). Both get SMS_Chat line/peer attribution.
 *
 * Safety (before anything reaches a provider): RecipientGuard (allowed
 * recipients, lockdown). Test mode records the delivery activity itself and
 * never calls the provider.
 *
 * A client reference (one per message typed) makes a repeated request
 * return the first one's result instead of sending again.
 */
class Sender {

  /** Cache entry of a send that has not finished. */
  public const PENDING = 'pending';

  /** How long a finished send answers repeats of its client reference. */
  public const REF_TTL = 86400;

  /** How long an unfinished send blocks repeats (a request that died). */
  public const PENDING_TTL = 600;

  public const MAX_CLIENT_REF_LENGTH = 64;

  /**
   * Seconds to wait for the lock under which a client reference is checked
   * and marked as being sent.
   */
  public const LOCK_WAIT = 3;

  public function __construct(
    private readonly Config $config,
    private readonly RecipientGuard $guard,
    private readonly Log $log,
  ) {}

  /**
   * @param string|null $clientRef the caller's reference for this message
   * @return array{id: int, parentId: int, sid: ?string, text: string, line: ?string, lineId: int, lineTitle: string, peer: string, at: string, senderContactId: int, test: bool}
   *   id is the `SMS delivery` activity representing the sent message (the
   *   parent `SMS` activity when the delivery could not be recorded)
   * @throws \CRM_Core_Exception with a user-facing message on any refusal or
   *   provider failure; error_code 'in_progress' while the same client
   *   reference is still being sent
   */
  public function send(int $contactId, int $providerId, string $text, int $senderContactId, ?string $clientRef = NULL): array {
    $text = trim($text);
    if ($text === '') {
      throw self::userError(E::ts('Message is empty.'));
    }
    if (mb_strlen($text) > Context::MAX_CHARS) {
      throw self::userError(E::ts('Message exceeds %1 characters.', [1 => Context::MAX_CHARS]));
    }

    $refKey = ($clientRef !== NULL && $clientRef !== '') ? self::refKey($contactId, $clientRef) : NULL;
    if ($refKey !== NULL) {
      $previous = $this->claim($refKey);
      if ($previous !== NULL) {
        return $previous;
      }
    }

    // Until the provider has accepted the message, any failure removes what
    // was recorded and clears the client reference, so the send can be
    // tried again.
    $parentId = NULL;
    try {
      $line = $this->lines()[$providerId] ?? NULL;
      if (!$line) {
        throw self::userError(E::ts('That SMS line is not available.'));
      }

      // Recipient: the contact's primary Mobile, resolved with the same rules
      // as core (Mobile type, numeric, not do_not_sms, not deceased). Never an
      // arbitrary "To": that path would bypass consent. Sending permission is
      // the API layer's job, and the guard below gives its own reason.
      $context = $this->sendable($contactId);
      $reasons = self::blockerReasons(array_diff($context['blockers'], ['no_permission', RecipientGuard::NOT_ALLOWED, RecipientGuard::LOCKED_DOWN]), $context['optOut']);
      if ($reasons !== []) {
        throw self::userError(E::ts('This contact cannot be texted: %1.', [1 => implode('; ', $reasons)]));
      }
      $to = (string) $context['recipient'];

      $refusal = $this->guard->refusal($to);
      if ($refusal !== NULL) {
        throw self::userError($refusal);
      }

      // Loaded before anything is recorded: it is asked which number the
      // message leaves from, and a provider that cannot load fails the send.
      $provider = NULL;
      $providerError = NULL;
      try {
        $provider = \CRM_SMS_Provider::singleton(['provider_id' => $providerId]);
      }
      catch (\Throwable $e) {
        $providerError = $e;
      }
      $lineNumber = self::fromNumber($provider, $line, $to);
      $testMode = $this->config->testMode();
      $subject = $testMode
        ? E::ts('SMS Chat via %1 (test mode, not sent)', [1 => $line['title']])
        : E::ts('SMS Chat via %1', [1 => $line['title']]);

      $parentId = $this->createParent($contactId, $senderContactId, $subject, $text, $lineNumber, $to);
      $maxBefore = $this->maxActivityId();

      $sid = $testMode
        ? 'TEST-' . strtoupper(bin2hex(random_bytes(6)))
        : $this->providerSend($provider, $providerError, $to, $contactId, $parentId, $providerId, $subject, $text, $senderContactId);
    }
    catch (\Throwable $e) {
      if ($parentId !== NULL) {
        // No phantom "sent" record for a message that did not go.
        try {
          $this->deleteActivity($parentId);
        }
        catch (\Throwable $deleteError) {
          $this->log->error('could not delete SMS activity {parent} of a failed send: {error}', ['parent' => $parentId, 'error' => $deleteError->getMessage(), 'exception' => $deleteError]);
        }
      }
      $this->forget($refKey);
      throw $e;
    }

    // The message has gone (or, in test mode, is being recorded as if it
    // had): from here on nothing may report a failure, or a retry would text
    // the person again.
    $sent = [
      'id' => $parentId,
      'parentId' => $parentId,
      'sid' => $sid,
      'text' => $text,
      'line' => $lineNumber,
      'lineId' => $providerId,
      'lineTitle' => (string) $line['title'],
      'peer' => $to,
      'at' => date('Y-m-d H:i:s'),
      'senderContactId' => $senderContactId,
      'test' => $testMode,
    ];
    try {
      // The provider (Twilio at least) creates the per-recipient `SMS
      // delivery` activity itself, with the message id it returned as the
      // result; providers that don't get one recorded here so the thread
      // still shows the message.
      $deliveryId = $testMode ? 0 : $this->findDelivery($contactId, $maxBefore, $sid);
      if ($deliveryId) {
        $this->writeLineData($deliveryId, $lineNumber, $to);
      }
      else {
        $deliveryId = $this->recordDelivery($contactId, $senderContactId, $text, $sid, $lineNumber, $to);
      }
      $sent['id'] = $deliveryId;
    }
    catch (\Throwable $e) {
      $this->log->error('message {sid} to contact {cid} was sent, but recording it failed (SMS activity {parent}): {error}', [
        'sid' => $sid ?? 'without id',
        'cid' => $contactId,
        'parent' => $parentId,
        'error' => $e->getMessage(),
        'exception' => $e,
      ]);
    }

    if ($refKey !== NULL) {
      try {
        $this->cache()->set($refKey, $sent, self::REF_TTL);
      }
      catch (\Throwable $e) {
        $this->log->warning('could not remember the result of message {sid}: {error}', ['sid' => $sid ?? $sent['id'], 'error' => $e->getMessage()]);
      }
    }
    return $sent;
  }

  /**
   * The line number the message leaves from. A provider that can say
   * (fromNumberFor(), as com_blackbricksoftware_twiliosms has) is asked;
   * otherwise the line's first number, which is exact for a one-number line.
   */
  public static function fromNumber(?object $provider, array $line, string $to): ?string {
    if ($provider !== NULL && method_exists($provider, 'fromNumberFor')) {
      try {
        $from = $provider->fromNumberFor($to);
      }
      catch (\Throwable $e) {
        $from = NULL;
      }
      $from = is_string($from) ? Lines::normalize($from) : '';
      if ($from !== '') {
        return $from;
      }
    }
    // NULL (Messaging Service, or no numbers): record the line's first
    // number; the actual sender is chosen by the provider.
    return $line['numbers'][0] ?? NULL;
  }

  /**
   * Human reasons for the blockers that refuse a send.
   *
   * @param string[] $blockers
   * @return string[]
   */
  public static function blockerReasons(array $blockers, ?array $optOut = NULL): array {
    $reasons = [];
    foreach ($blockers as $blocker) {
      $reasons[] = match ($blocker) {
        'no_permission' => E::ts('you do not have permission to send SMS'),
        'no_provider' => E::ts('no SMS provider is active'),
        'deceased' => E::ts('the contact is deceased'),
        'do_not_sms' => E::ts('the contact is set to "Do not SMS"'),
        'no_mobile' => E::ts('the contact has no mobile number'),
        'deleted' => E::ts('the contact is in the trash'),
        'opted_out' => E::ts('the contact replied %1 to opt out and has not replied START', [1 => $optOut['keyword'] ?? 'STOP']),
        RecipientGuard::NOT_ALLOWED => E::ts('the number is not on the allowed-recipients list'),
        RecipientGuard::LOCKED_DOWN => E::ts('sending is locked down in this environment'),
        default => (string) $blocker,
      };
    }
    return $reasons;
  }

  /**
   * The cache key of a client reference: per contact, the reference hashed.
   */
  public static function refKey(int $contactId, string $clientRef): string {
    return 'sms_chat_send_' . $contactId . '_' . sha1($clientRef);
  }

  protected function cache(): \CRM_Utils_Cache_Interface {
    return \Civi::cache('long');
  }

  /**
   * The named lock, held; NULL when another request holds it.
   */
  protected function acquireLock(string $name): ?\Civi\Core\Lock\LockInterface {
    $lock = \Civi::lockManager()->acquire($name, self::LOCK_WAIT);
    return $lock->isAcquired() ? $lock : NULL;
  }

  /**
   * @return array<int, array> Lines::all()
   */
  protected function lines(): array {
    return Lines::all();
  }

  /**
   * @return array{recipient: ?string, blockers: string[], optOut: ?array}
   */
  protected function sendable(int $contactId): array {
    return Context::sendable($contactId);
  }

  /**
   * Records the parent `SMS` activity of a send.
   */
  protected function createParent(int $contactId, int $senderContactId, string $subject, string $text, ?string $lineNumber, string $to): int {
    $parent = Activity::create(FALSE)
      ->addValue('activity_type_id:name', 'SMS')
      ->addValue('source_contact_id', $senderContactId)
      ->addValue('target_contact_id', [$contactId])
      ->addValue('activity_date_time', 'now')
      ->addValue('status_id:name', 'Completed')
      ->addValue('subject', $subject)
      ->addValue('details', $text);
    if (CustomData::available()) {
      $parent->addValue('SMS_Chat.line_number', $lineNumber)->addValue('SMS_Chat.peer_number', $to);
    }
    return (int) $parent->execute()->first()['id'];
  }

  protected function maxActivityId(): int {
    return (int) \CRM_Core_DAO::singleValueQuery('SELECT MAX(id) FROM civicrm_activity');
  }

  protected function deleteActivity(int $activityId): void {
    Activity::delete(FALSE)->addWhere('id', '=', $activityId)->execute();
  }

  /**
   * The `SMS delivery` activity the provider recorded for this message:
   * created after $maxBefore, targeting the contact, with the message id as
   * its result when there is one.
   */
  protected function findDelivery(int $contactId, int $maxBefore, ?string $sid): int {
    $find = Activity::get(FALSE)
      ->addSelect('id')
      ->addJoin('ActivityContact AS sms_target', 'INNER', ['sms_target.activity_id', '=', 'id'])
      ->addWhere('sms_target.contact_id', '=', $contactId)
      ->addWhere('sms_target.record_type_id', '=', Conversation::targetRecordTypeId())
      ->addWhere('activity_type_id:name', '=', 'SMS delivery')
      ->addWhere('id', '>', $maxBefore)
      ->addOrderBy('id', 'DESC')
      ->setLimit(1);
    if ($sid !== NULL) {
      $find->addWhere('result', '=', $sid);
    }
    return (int) ($find->execute()->first()['id'] ?? 0);
  }

  protected function writeLineData(int $activityId, ?string $lineNumber, string $to): void {
    CustomData::write($activityId, $lineNumber, $to);
  }

  protected function recordDelivery(int $contactId, int $senderContactId, string $text, ?string $result, ?string $lineNumber, string $to): int {
    $create = Activity::create(FALSE)
      ->addValue('activity_type_id:name', 'SMS delivery')
      ->addValue('source_contact_id', $senderContactId)
      ->addValue('target_contact_id', [$contactId])
      ->addValue('activity_date_time', 'now')
      ->addValue('status_id:name', 'Completed')
      ->addValue('details', $text)
      ->addValue('result', $result);
    if (CustomData::available()) {
      $create->addValue('SMS_Chat.line_number', $lineNumber)->addValue('SMS_Chat.peer_number', $to);
    }
    return (int) $create->execute()->first()['id'];
  }

  /**
   * A refusal whose message is shown to the user as written.
   */
  private static function userError(string $message): \CRM_Core_Exception {
    return new \CRM_Core_Exception($message, 0, ['show_detailed_error' => TRUE]);
  }

  /**
   * error_code reaches CRM.api4 callers through the 'validation' data, which
   * core's AJAX endpoint returns as error_code and error_message.
   */
  private static function inProgress(): \CRM_Core_Exception {
    return new \CRM_Core_Exception(E::ts('This message is already being sent.'), 'in_progress', [
      'show_detailed_error' => TRUE,
      'validation' => [E::ts('This message is already being sent.')],
    ]);
  }

  /**
   * Marks a client reference as being sent, under a lock so that two
   * requests with the same reference cannot both pass. Returns the result
   * of the send that already used it, if that one finished.
   *
   * @throws \CRM_Core_Exception error_code 'in_progress' while another
   *   request is sending it
   */
  private function claim(string $refKey): ?array {
    $lock = $this->acquireLock('data.sms_chat.send.' . sha1($refKey));
    if ($lock === NULL) {
      throw self::inProgress();
    }
    try {
      $previous = $this->cache()->get($refKey);
      if ($previous === self::PENDING) {
        throw self::inProgress();
      }
      if (is_array($previous) && !empty($previous['id'])) {
        return $previous;
      }
      $this->cache()->set($refKey, self::PENDING, self::PENDING_TTL);
      return NULL;
    }
    finally {
      $lock->release();
    }
  }

  /**
   * Hands the message to the provider.
   *
   * @return string|null the provider's message id
   * @throws \CRM_Core_Exception when the provider could not be loaded or
   *   rejected the message
   */
  private function providerSend(?object $provider, ?\Throwable $providerError, string $to, int $contactId, int $parentId, int $providerId, string $subject, string $text, int $senderContactId): ?string {
    try {
      if ($provider === NULL) {
        throw $providerError ?? new \CRM_Core_Exception(E::ts('The SMS provider for this line could not be loaded.'));
      }
      $result = $provider->send($to, [
        'To' => $to,
        'contact_id' => $contactId,
        'parent_activity_id' => $parentId,
        'provider_id' => $providerId,
        'activity_subject' => $subject,
      ], $text, NULL, $senderContactId);
    }
    catch (\Throwable $e) {
      $result = $e;
    }
    if ($result instanceof \Throwable || is_a($result, 'PEAR_Error')) {
      $message = (string) $result->getMessage();
      $this->log->error('send failed for contact {cid} via provider {pid}: {error}', ['cid' => $contactId, 'pid' => $providerId, 'error' => $message]);
      throw self::userError(E::ts('The SMS provider rejected the message: %1', [1 => $message]));
    }
    return is_string($result) && $result !== '' ? $result : NULL;
  }

  private function forget(?string $refKey): void {
    if ($refKey === NULL) {
      return;
    }
    try {
      $this->cache()->delete($refKey);
    }
    catch (\Throwable $e) {
      $this->log->warning('could not clear a pending send marker: {error}', ['error' => $e->getMessage()]);
    }
  }

}
