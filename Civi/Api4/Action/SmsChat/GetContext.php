<?php
declare(strict_types = 1);

namespace Civi\Api4\Action\SmsChat;

use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Context;

/**
 * Header/composer state for one contact: identity, mobile numbers, the
 * number a send goes to, consent, lines, send capability and blockers.
 */
class GetContext extends AbstractAction {

  /**
   * @var int
   * @required
   */
  protected $contactId;

  public function _run(Result $result): void {
    $result[] = Context::build((int) $this->contactId, $this->getCheckPermissions());
  }

}
