<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Service;

use BlackBrickSoftware\CiviCRMSmsChat\Service\RecipientGuard;
use BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecipientGuardTest extends TestCase {

  /**
   * environment, lockdown, test mode, list, number => blocker
   */
  public static function matrix(): array {
    $list = '+15005550006, +1 500 555 001';
    return [
      'production, no list' => ['Production', TRUE, FALSE, '', '+15005550010', NULL],
      'production, test mode, no list' => ['Production', TRUE, TRUE, '', '+15005550010', NULL],
      'staging, no list' => ['Staging', TRUE, FALSE, '', '+15005550010', RecipientGuard::LOCKED_DOWN],
      'staging, lockdown off, no list' => ['Staging', FALSE, FALSE, '', '+15005550010', NULL],
      'staging, test mode, no list' => ['Staging', TRUE, TRUE, '', '+15005550010', NULL],
      'production, on the list' => ['Production', TRUE, FALSE, $list, '+15005550006', NULL],
      'production, prefix on the list' => ['Production', TRUE, FALSE, $list, '+15005550012', NULL],
      'production, not on the list' => ['Production', TRUE, FALSE, $list, '+15005550020', RecipientGuard::NOT_ALLOWED],
      'staging, not on the list' => ['Staging', TRUE, FALSE, $list, '+15005550020', RecipientGuard::NOT_ALLOWED],
      'staging, test mode, on the list' => ['Staging', TRUE, TRUE, $list, '+15005550006', NULL],
      'test mode still honours the list' => ['Staging', TRUE, TRUE, $list, '+15005550020', RecipientGuard::NOT_ALLOWED],
      'production, test mode, not on the list' => ['Production', FALSE, TRUE, $list, '+15005550020', RecipientGuard::NOT_ALLOWED],
      'production, a list without digits allows no number' => ['Production', TRUE, FALSE, 'none', '+15005550006', RecipientGuard::NOT_ALLOWED],
      'staging, test mode, a list without digits allows no number' => ['Staging', TRUE, TRUE, 'TBD; n/a', '+15005550006', RecipientGuard::NOT_ALLOWED],
      'production, separators only are no list' => ['Production', TRUE, FALSE, ' , ; ', '+15005550006', NULL],
      'staging, separators only are no list' => ['Staging', TRUE, FALSE, ',', '+15005550006', RecipientGuard::LOCKED_DOWN],
      'numbers separated by a space match nothing' => ['Production', TRUE, FALSE, '+15005550006 +15005550007', '+15005550006', RecipientGuard::NOT_ALLOWED],
    ];
  }

  #[DataProvider('matrix')]
  public function testBlocker(string $env, bool $lockdown, bool $testMode, string $list, string $to, ?string $expected): void {
    $guard = new RecipientGuard(new FakeConfig([
      'sms_chat_environment_lockdown' => $lockdown,
      'sms_chat_test_mode' => $testMode,
      'sms_chat_allowed_recipients' => $list,
    ], $env));
    $this->assertSame($expected, $guard->blocker($to));
    $this->assertSame($expected === NULL, $guard->refusal($to) === NULL);
  }

  public function testWithoutRecipientOnlyTheLockdownBlocks(): void {
    $this->assertNull((new RecipientGuard(new FakeConfig(['sms_chat_allowed_recipients' => '+15005550006'], 'Staging')))->blocker(NULL));
    $this->assertSame(RecipientGuard::LOCKED_DOWN, (new RecipientGuard(new FakeConfig([], 'Staging')))->blocker(NULL));
  }

  public function testRefusalMessages(): void {
    $this->assertStringContainsString('locked down in the "Staging" environment', (string) (new RecipientGuard(new FakeConfig([], 'Staging')))->refusal('+15005550010'));
    $this->assertStringContainsString('+15005550010 is not on the allowed-recipients list', (string) (new RecipientGuard(new FakeConfig(['sms_chat_allowed_recipients' => '+15005550006'])))->refusal('+15005550010'));
  }

  public function testSpacedEntryIsNotReducedToItsCountryCode(): void {
    $guard = new RecipientGuard(new FakeConfig(['sms_chat_allowed_recipients' => '+1 500 555 0006']));
    $this->assertNull($guard->blocker('+15005550006'));
    $this->assertSame(RecipientGuard::NOT_ALLOWED, $guard->blocker('+15005550007'));
  }

  public static function numbers(): array {
    return [
      'exact' => ['+15005550006', ['+15005550006'], TRUE],
      'prefix' => ['+15005550006', ['+1500555'], TRUE],
      'formatted entry' => ['+15005550006', ['+1 (500) 555-0006'], TRUE],
      'formatted number' => ['+1 500-555-0006', ['+15005550006'], TRUE],
      'other number' => ['+15005550007', ['+15005550006'], FALSE],
      'entry longer than the number' => ['+1500555', ['+15005550006'], FALSE],
      'other country' => ['+445005550006', ['+1500'], FALSE],
      'empty entry ignored' => ['+15005550006', ['', 'x'], FALSE],
      'no digits' => ['', ['+1500'], FALSE],
    ];
  }

  #[DataProvider('numbers')]
  public function testMatches(string $number, array $allowed, bool $expected): void {
    $this->assertSame($expected, RecipientGuard::matches($number, $allowed));
  }

}
