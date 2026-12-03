<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Subscriber;

use Civi\Core\Event\GenericHookEvent;
use BlackBrickSoftware\CiviCRMSmsChat\Line\LineResolvers;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Config;
use BlackBrickSoftware\CiviCRMSmsChat\Service\CustomData;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Lines;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Log;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Preamble;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Structured line attribution for inbound SMS (DESIGN.md, Line attribution).
 *
 * Three listeners, one inbound message:
 *  1. hook_civicrm_inboundSMS (priority 10) fires BEFORE the activity exists
 *     (no id), with the CRM_SMS_Message in hand. Recover To/From through the
 *     provider's LineResolver and stash them. The message is not changed.
 *  2. hook_civicrm_inboundSMS (priority -1000, after every other handler,
 *     hook functions included): note the message's sender as it now stands,
 *     which processInbound() records as the activity's phone_number, and
 *     optionally (setting sms_chat_details_preamble) prepend a
 *     human-readable "From/To" preamble to the body, which processInbound()
 *     stores as activity details.
 *  3. hook_civicrm_post on the Inbound SMS activity whose phone_number is
 *     that sender consumes the stash and writes the numbers into the
 *     SMS_Chat custom fields. Any other activity is left alone.
 *
 * Tagging is decoration: no failure in it may stop the message from being
 * recorded.
 */
class InboundLineTaggerSubscriber implements EventSubscriberInterface {

  /**
   * @var array{to: ?string, from: ?string, sender?: string}|null stashed
   *   between the hooks; sender is the message's from after every handler
   */
  private static ?array $pending = NULL;

  private readonly Log $log;

  public function __construct(private readonly Config $config, ?Log $log = NULL) {
    $this->log = $log ?? new Log();
  }

  public static function getSubscribedEvents(): array {
    return [
      'hook_civicrm_inboundSMS' => [
        ['onInboundSms', 10],
        ['writePreamble', -1000],
      ],
      'hook_civicrm_post' => 'onPost',
    ];
  }

  public function onInboundSms(GenericHookEvent $event): void {
    self::$pending = NULL;
    try {
      $this->stash($event);
    }
    catch (\Throwable $e) {
      self::$pending = NULL;
      $this->log->warning('inbound message left untagged: {error}', ['error' => $e->getMessage(), 'exception' => $e]);
    }
  }

  public function writePreamble(GenericHookEvent $event): void {
    if (self::$pending === NULL) {
      return;
    }
    try {
      /** @var \CRM_SMS_Message $message */
      $message = $event->message;
      self::$pending['sender'] = self::phone($message->from ?? NULL);
      $pending = self::$pending;
      if (($pending['to'] ?? '') === '' || !$this->config->detailsPreamble()) {
        return;
      }
      // Another handler already wrote the same block: keep one.
      if (Preamble::present((string) $message->body, (string) $pending['to'])) {
        return;
      }
      // The body is text: escaped, so "I <3 you" survives
      // Conversation::parseDetails() (same shape it strips back out), with
      // line breaks as <br />.
      $message->body = Preamble::wrap($pending['from'], (string) $pending['to'], (string) $message->body);
    }
    catch (\Throwable $e) {
      $this->log->warning('could not write the inbound details preamble: {error}', ['error' => $e->getMessage(), 'exception' => $e]);
    }
  }

  public function onPost(GenericHookEvent $event): void {
    if (!isset(self::$pending['sender']) || $event->action !== 'create' || $event->entity !== 'Activity') {
      return;
    }
    try {
      $inboundTypeId = \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_type_id', 'Inbound SMS');
      if ((int) ($event->object->activity_type_id ?? 0) !== (int) $inboundTypeId) {
        return;
      }
      if (self::phone($event->object->phone_number ?? NULL) !== self::$pending['sender']) {
        // Not the activity recorded for the stashed message.
        return;
      }
      $pending = self::$pending;
      self::$pending = NULL;
      $activityId = (int) $event->id;
      if (!CustomData::available()) {
        $this->log->warning('SMS_Chat custom fields are not active; inbound activity {id} left untagged', ['id' => $activityId]);
        return;
      }
      CustomData::write(
        $activityId,
        $pending['to'] ? Lines::normalize($pending['to']) : NULL,
        $pending['from'] ? Lines::normalize($pending['from']) : NULL,
      );
    }
    catch (\Throwable $e) {
      self::$pending = NULL;
      $this->log->warning('could not tag inbound activity {id}: {error}', ['id' => $event->id ?? '', 'error' => $e->getMessage(), 'exception' => $e]);
    }
  }

  /**
   * @internal Clears the stash (tests, long-running processes).
   */
  public static function reset(): void {
    self::$pending = NULL;
  }

  /**
   * A sender number for comparison: trimmed, as the activity record stores
   * it; '' when empty (the record holds 'null' for an empty value).
   */
  private static function phone(mixed $value): string {
    $value = is_scalar($value) ? trim((string) $value) : '';
    return $value === 'null' ? '' : $value;
  }

  private function stash(GenericHookEvent $event): void {
    /** @var \CRM_SMS_Message $message */
    $message = $event->message;

    // Resolve the provider exactly as core's callback page does
    // (CRM_SMS_Page_Callback): from the request, which may carry
    // provider_id=N, provider=<extension key>, or mailing_id=N — webhooks are
    // registered in all three shapes in the wild. Each resolver then decides
    // by the provider OBJECT whether it can read To/From for it.
    try {
      $providerObj = \CRM_SMS_Provider::singleton($_REQUEST);
    }
    catch (\Throwable $e) {
      \Civi::log()->debug('sms_chat: could not resolve inbound provider from request: ' . $e->getMessage());
      return;
    }
    $numbers = NULL;
    foreach (LineResolvers::all() as $resolver) {
      $numbers = $resolver->inboundNumbers($providerObj, $message);
      if ($numbers) {
        break;
      }
    }
    if (!$numbers) {
      return;
    }
    $to = isset($numbers['to']) && is_scalar($numbers['to']) ? trim((string) $numbers['to']) : '';
    $from = isset($numbers['from']) && is_scalar($numbers['from']) ? trim((string) $numbers['from']) : '';
    self::$pending = ['to' => $to !== '' ? $to : NULL, 'from' => $from !== '' ? $from : NULL];
  }

}
