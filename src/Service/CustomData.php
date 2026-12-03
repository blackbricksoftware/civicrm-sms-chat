<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Service;

use Civi\Api4\CustomField;

/**
 * The SMS_Chat custom group (managed/CustomGroup_SMS_Chat.mgd.php).
 *
 * "Usable" means an ACTIVE group with both fields active: API4 only
 * publishes active custom fields, so querying an inactive one fails with
 * "Invalid field", and a DB-level existence check is not enough. (The group
 * or a field can be deactivated, for example through the API, so this state
 * is reachable.)
 */
final class CustomData {

  public const GROUP = 'SMS_Chat';

  public const FIELDS = ['line_number', 'peer_number'];

  /** @var array<string, int>|null field name => custom field id; [] when not usable */
  private static ?array $fieldIds = NULL;

  public static function available(): bool {
    return self::fieldIds() !== [];
  }

  /**
   * @return array<string, int> field name => custom field id, or [] when the
   *   group is not usable
   */
  public static function fieldIds(): array {
    if (self::$fieldIds === NULL) {
      $ids = [];
      try {
        $fields = CustomField::get(FALSE)
          ->addSelect('id', 'name')
          ->addWhere('name', 'IN', self::FIELDS)
          ->addWhere('is_active', '=', TRUE)
          ->addWhere('custom_group_id:name', '=', self::GROUP)
          ->addWhere('custom_group_id.is_active', '=', TRUE)
          ->execute();
        foreach ($fields as $field) {
          $ids[(string) $field['name']] = (int) $field['id'];
        }
      }
      catch (\Throwable $e) {
        $ids = [];
      }
      self::$fieldIds = count($ids) === count(self::FIELDS) ? $ids : [];
    }
    return self::$fieldIds;
  }

  /**
   * Writes the line and contact numbers of an existing activity straight to
   * the custom value table, without saving the activity again (so no second
   * round of activity hooks). NULL values are left as they are.
   */
  public static function write(int $activityId, ?string $lineNumber, ?string $peerNumber): void {
    $ids = self::fieldIds();
    if ($ids === []) {
      return;
    }
    $params = ['entityID' => $activityId];
    if ($lineNumber !== NULL && $lineNumber !== '') {
      $params['custom_' . $ids['line_number']] = $lineNumber;
    }
    if ($peerNumber !== NULL && $peerNumber !== '') {
      $params['custom_' . $ids['peer_number']] = $peerNumber;
    }
    if (count($params) > 1) {
      \CRM_Core_BAO_CustomValueTable::setValues($params);
    }
  }

  /**
   * @internal Clears the cached state (tests, long-running processes).
   */
  public static function reset(): void {
    self::$fieldIds = NULL;
  }

}
