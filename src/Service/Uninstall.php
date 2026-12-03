<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Service;

use Civi\Api4\CustomGroup;

/**
 * What uninstalling the extension removes: its settings (including rows
 * named smschat_*, from before the extension key was sms_chat).
 *
 * The SMS_Chat custom group and its data are kept. The group is released
 * (no longer reserved) so an administrator can delete it under Administer ›
 * Customize Data and Screens › Custom Fields. If it is kept, reinstalling the
 * extension makes the group and its fields active and reserved again, with
 * the data they held.
 */
class Uninstall {

  public function run(): void {
    $this->removeSettings();
    $this->releaseCustomGroup();
  }

  public function removeSettings(): void {
    \CRM_Core_DAO::executeQuery("DELETE FROM civicrm_setting WHERE name LIKE 'sms\\_chat\\_%' OR name LIKE 'smschat\\_%'");
  }

  public function releaseCustomGroup(): void {
    try {
      CustomGroup::update(FALSE)
        ->addWhere('name', '=', CustomData::GROUP)
        ->addValue('is_reserved', FALSE)
        ->execute();
    }
    catch (\Throwable $e) {
      (new Log())->warning('could not release the {group} custom group: {error}', ['group' => CustomData::GROUP, 'error' => $e->getMessage()]);
    }
  }

}
