<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Service;

use BlackBrickSoftware\CiviCRMSmsChat\Service\Context;
use BlackBrickSoftware\CiviCRMSmsChat\Service\CustomData;
use BlackBrickSoftware\CiviCRMSmsChat\Service\RecipientGuard;
use BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeApi4;
use Civi\Api4\Generic\DAOGetAction;
use PHPUnit\Framework\TestCase;

final class ContextTest extends TestCase {

  private const PHONES = [
    ['id' => 1, 'phone' => '500-555-0001', 'phone_numeric' => '5005550001', 'is_primary' => TRUE, 'phone_type_id:name' => 'Phone'],
    ['id' => 2, 'phone' => '+1 (500) 555-0002', 'phone_numeric' => '15005550002', 'is_primary' => FALSE, 'phone_type_id:name' => 'Mobile'],
    ['id' => 3, 'phone' => '', 'phone_numeric' => '', 'is_primary' => FALSE, 'phone_type_id:name' => 'Mobile'],
    ['id' => 4, 'phone' => '+44 7700 900123', 'phone_numeric' => '447700900123', 'is_primary' => FALSE, 'phone_type_id:name' => 'Mobile'],
  ];

  protected function tearDown(): void {
    FakeApi4::reset();
    CustomData::reset();
  }

  /**
   * The custom fields are looked up without permission checks; a viewer who
   * may not view the SMS_Chat group (whose permission-checked lookup finds
   * nothing here) still gets the line filter.
   */
  public function testCanFilterDoesNotDependOnViewingTheCustomGroup(): void {
    FakeApi4::$handlers['CustomField'] = fn(DAOGetAction $action): array => $action->checkPermissions
      ? []
      : [['id' => 31, 'name' => 'line_number'], ['id' => 32, 'name' => 'peer_number']];
    CustomData::reset();
    $this->assertTrue(Context::canFilter());
  }

  public function testNoFilterWithoutBothFields(): void {
    FakeApi4::$handlers['CustomField'] = fn(): array => [['id' => 31, 'name' => 'line_number']];
    CustomData::reset();
    $this->assertFalse(Context::canFilter());
  }

  public function testUsablePhonesAreMobilesWithANumber(): void {
    $this->assertSame([2, 4], array_column(Context::usablePhones(self::PHONES), 'id'));
    $this->assertSame([], Context::usablePhones([]));
  }

  public function testRecipientIsTheFirstUsablePhone(): void {
    $this->assertSame('+15005550002', Context::recipientOf(Context::usablePhones(self::PHONES)));
    $this->assertSame('+15005550003', Context::recipientOf([['phone' => '', 'phone_numeric' => '5005550003']]));
    $this->assertNull(Context::recipientOf([]));
  }

  public function testNoBlockers(): void {
    $this->assertSame([], Context::blockers([], '+15005550001', TRUE, TRUE, NULL));
  }

  public function testEveryBlockerInOrder(): void {
    $contact = ['is_deceased' => 1, 'do_not_sms' => 1, 'is_deleted' => 1];
    $this->assertSame(
      ['no_permission', 'no_provider', 'deceased', 'do_not_sms', 'no_mobile', 'deleted', 'not_allowed'],
      Context::blockers($contact, NULL, FALSE, FALSE, RecipientGuard::NOT_ALLOWED)
    );
    $this->assertSame(['locked_down'], Context::blockers([], '+15005550001', TRUE, TRUE, RecipientGuard::LOCKED_DOWN));
    $this->assertSame(Context::BLOCKERS, array_values(array_unique(Context::BLOCKERS)));
  }

  public function testTheAllowedListIsOnlyForThoseWhoSend(): void {
    $allowed = ['+15005550006', '+1500555'];
    $this->assertSame(
      ['active' => TRUE, 'environment' => 'Staging', 'allowed' => $allowed, 'allowedCount' => 2],
      Context::lockdown($allowed, TRUE, TRUE, 'Staging')
    );
    $this->assertSame(
      ['active' => FALSE, 'environment' => 'Production', 'allowed' => [], 'allowedCount' => 2],
      Context::lockdown($allowed, FALSE, FALSE, 'Production')
    );
    $this->assertSame(0, Context::lockdown([], TRUE, FALSE, 'Production')['allowedCount']);
  }

}
