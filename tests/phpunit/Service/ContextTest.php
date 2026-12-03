<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Service;

use BlackBrickSoftware\CiviCRMSmsChat\Service\Context;
use BlackBrickSoftware\CiviCRMSmsChat\Service\CustomData;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Lines;
use BlackBrickSoftware\CiviCRMSmsChat\Service\OptOut;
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
    Lines::reset();
    \CRM_Core_DAO::reset();
    \CRM_Core_PseudoConstant::$keys = [];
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

  /**
   * The opt-out scan's SQL pages past a full batch with a (date, id) keyset,
   * so a STOP older than 50 filter-matching replies still blocks.
   */
  public function testOptOutQueryPagesPastAFullBatch(): void {
    \CRM_Core_PseudoConstant::$keys = [
      'activity_type_id' => ['Inbound SMS' => 5],
      'record_type_id' => ['Activity Targets' => 3],
    ];
    $rows = [['id' => 100, 'activity_date_time' => '2026-01-01 09:00:00', 'details' => 'STOP']];
    for ($i = 1; $i <= 50; $i++) {
      // Newest last; two share a time, so the id tie-break matters.
      $rows[] = ['id' => 100 + $i, 'activity_date_time' => sprintf('2026-01-02 10:%02d:00', min($i, 49)), 'details' => 'great weekend'];
    }
    $cursorAt = 3 + count(OptOut::SEARCH_TERMS) + 1;
    \CRM_Core_DAO::$handler = function (string $sql, array $params) use ($rows, $cursorAt): array {
      $this->assertMatchesRegularExpression('/LIMIT (\d+)$/', trim($sql));
      preg_match('/LIMIT (\d+)$/', trim($sql), $m);
      $after = isset($params[$cursorAt]) ? ['at' => $params[$cursorAt][0], 'id' => $params[$cursorAt + 1][0]] : NULL;
      $rows = array_filter($rows, fn(array $r): bool => $after === NULL
        || $r['activity_date_time'] < $after['at']
        || ($r['activity_date_time'] === $after['at'] && $r['id'] < $after['id']));
      usort($rows, fn(array $a, array $b): int => [$b['activity_date_time'], $b['id']] <=> [$a['activity_date_time'], $a['id']]);
      return array_slice($rows, 0, (int) $m[1]);
    };

    $optOut = (new \ReflectionMethod(Context::class, 'optOut'))->invoke(NULL, 7);

    $this->assertSame(['at' => '2026-01-01 09:00:00', 'keyword' => 'STOP', 'lineTitle' => NULL], $optOut);
    $this->assertCount(2, \CRM_Core_DAO::$queries);
    [$first, $second] = \CRM_Core_DAO::$queries;
    $this->assertStringNotContainsString('a.activity_date_time <', $first);
    $this->assertStringEndsWith('LIMIT ' . OptOut::SCAN_BATCH, trim($first));
    // The 50th row of the first batch is the oldest "great weekend": id 101.
    $this->assertStringContainsString("AND (a.activity_date_time < '2026-01-02 10:01:00' OR (a.activity_date_time = '2026-01-02 10:01:00' AND a.id < 101))", $second);
    $this->assertStringContainsString('ORDER BY a.activity_date_time DESC, a.id DESC', $second);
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
    $this->assertSame([], Context::blockers([], '+15005550001', TRUE, TRUE, NULL, FALSE));
  }

  public function testEveryBlockerInOrder(): void {
    $contact = ['is_deceased' => 1, 'do_not_sms' => 1, 'is_deleted' => 1];
    $this->assertSame(
      ['no_permission', 'no_provider', 'deceased', 'do_not_sms', 'no_mobile', 'deleted', 'not_allowed', 'opted_out'],
      Context::blockers($contact, NULL, FALSE, FALSE, RecipientGuard::NOT_ALLOWED, TRUE)
    );
    $this->assertSame(['locked_down'], Context::blockers([], '+15005550001', TRUE, TRUE, RecipientGuard::LOCKED_DOWN, FALSE));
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
