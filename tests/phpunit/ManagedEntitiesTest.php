<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests;

use BlackBrickSoftware\CiviCRMSmsChat\Service\CustomData;
use PHPUnit\Framework\TestCase;

/**
 * The managed declarations of the SMS_Chat custom group and its fields.
 */
final class ManagedEntitiesTest extends TestCase {

  private static function declarations(): array {
    return require dirname(__DIR__, 2) . '/managed/CustomGroup_SMS_Chat.mgd.php';
  }

  /**
   * Disabling the extension deactivates its managed records, and an APIv4
   * update writes only the declared values: is_active must be declared for
   * enabling (or reinstalling) the extension to activate them again.
   */
  public function testEveryDeclarationIsActive(): void {
    $declarations = self::declarations();
    $this->assertCount(3, $declarations);
    foreach ($declarations as $declaration) {
      $this->assertSame(4, $declaration['params']['version'], $declaration['name']);
      $this->assertArrayHasKey('is_active', $declaration['params']['values'], $declaration['name']);
      $this->assertTrue($declaration['params']['values']['is_active'], $declaration['name']);
    }
  }

  public function testTheGroupAndFieldsCustomDataLooksFor(): void {
    $byEntity = [];
    foreach (self::declarations() as $declaration) {
      $byEntity[$declaration['entity']][] = $declaration['params']['values'];
    }
    $this->assertSame([CustomData::GROUP], array_column($byEntity['CustomGroup'], 'name'));
    $this->assertSame(CustomData::FIELDS, array_column($byEntity['CustomField'], 'name'));
    foreach ($byEntity['CustomField'] as $field) {
      $this->assertSame(CustomData::GROUP, $field['custom_group_id.name']);
    }
  }

  public function testDataIsKeptOnUninstall(): void {
    foreach (self::declarations() as $declaration) {
      $this->assertSame('never', $declaration['cleanup'], $declaration['name']);
      $this->assertSame('always', $declaration['update'], $declaration['name']);
    }
  }

}
