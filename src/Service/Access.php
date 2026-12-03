<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Service;

use Civi\API\Exception\UnauthorizedException;
use CRM_SmsChat_ExtensionUtil as E;

/**
 * Contact visibility for the SmsChat API actions.
 */
final class Access {

  /**
   * Refuses unless the current user may view the contact. Skipped when the
   * API call does not check permissions.
   *
   * @param callable(int): bool|null $allow whether the contact may be viewed;
   *   CiviCRM's contact permission check when NULL
   * @throws \Civi\API\Exception\UnauthorizedException
   */
  public static function assertCanView(int $contactId, bool $checkPermissions, ?callable $allow = NULL): void {
    if (!$checkPermissions) {
      return;
    }
    $allow ??= static fn(int $id): bool => (bool) \CRM_Contact_BAO_Contact_Permission::allow($id, \CRM_Core_Permission::VIEW);
    if (!$allow($contactId)) {
      throw new UnauthorizedException(E::ts('You do not have permission to view this contact.'));
    }
  }

}
