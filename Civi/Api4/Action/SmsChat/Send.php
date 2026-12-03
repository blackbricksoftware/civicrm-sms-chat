<?php
declare(strict_types = 1);

namespace Civi\Api4\Action\SmsChat;

use BlackBrickSoftware\CiviCRMSmsChat\Service\Access;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Conversation;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Sender;
use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;

/**
 * Send one text message to a contact from one of the organisation's lines.
 * Requires the `send SMS` permission (see SmsChat::permissions()). Returns
 * the sent message as a thread DTO so the UI can reconcile its optimistic
 * bubble.
 *
 * A repeated clientRef for the same contact (within 24 hours) returns the
 * first message instead of sending again.
 */
class Send extends AbstractAction {

  /**
   * @var int
   * @required
   */
  protected $contactId;

  /**
   * SmsProvider id of the line to send from.
   * @var int
   * @required
   */
  protected $providerId;

  /**
   * @var string
   * @required
   */
  protected $text;

  /**
   * The caller's reference for this message (at most 64 characters), so a
   * retry of a request whose outcome was unclear does not send it twice.
   * @var string
   */
  protected $clientRef;

  public function _run(Result $result): void {
    $contactId = (int) $this->contactId;
    // Before anything else, so no refusal (which may name the number)
    // reaches a caller who cannot see the contact.
    Access::assertCanView($contactId, $this->getCheckPermissions());
    $me = (int) \CRM_Core_Session::getLoggedInContactID();
    if (!$me) {
      throw new \CRM_Core_Exception('No logged-in contact to send as.');
    }
    $clientRef = trim((string) $this->clientRef);
    if (mb_strlen($clientRef) > Sender::MAX_CLIENT_REF_LENGTH) {
      throw new \CRM_Core_Exception(sprintf('Parameter "clientRef" must be at most %d characters.', Sender::MAX_CLIENT_REF_LENGTH));
    }

    $sent = \Civi::service(Sender::class)->send($contactId, (int) $this->providerId, (string) $this->text, $me, $clientRef !== '' ? $clientRef : NULL);
    try {
      $result[] = Conversation::find($contactId, (int) $sent['id']) ?? Conversation::sentDto($sent);
    }
    catch (\Throwable $e) {
      // The message has gone: report it from what is known.
      $result[] = Conversation::sentDto($sent);
    }
  }

}
