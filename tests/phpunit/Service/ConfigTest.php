<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Service;

use BlackBrickSoftware\CiviCRMSmsChat\Service\Config;
use BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeConfig;
use BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeLog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase {

  public static function booleans(): array {
    return [
      'bool true' => [TRUE, TRUE],
      'bool false' => [FALSE, FALSE],
      'int 1' => [1, TRUE],
      'int 0' => [0, FALSE],
      '"1"' => ['1', TRUE],
      '"0"' => ['0', FALSE],
      '" 1"' => [' 1', TRUE],
      '"1" with CRLF' => ["1\r\n", TRUE],
      '"true"' => ['true', TRUE],
      '"FALSE"' => ['FALSE', FALSE],
      '"yes"' => ['yes', TRUE],
      '"no"' => ['no', FALSE],
      '"On"' => ['On', TRUE],
      '" off "' => [' off ', FALSE],
      'unrecognised value is on' => ['enabled', TRUE],
      'misspelling is on' => ['ture', TRUE],
    ];
  }

  #[DataProvider('booleans')]
  public function testBooleanValues(mixed $value, bool $expected): void {
    foreach (['sms_chat_environment_lockdown' => 'environmentLockdown', 'sms_chat_test_mode' => 'testMode', 'sms_chat_details_preamble' => 'detailsPreamble'] as $setting => $method) {
      $config = new FakeConfig([$setting => $value]);
      $this->assertSame($expected, $config->$method(), $setting);
      $this->assertSame($expected, $config->boolValue($setting), $setting);
    }
  }

  public function testBlankBooleanMeansDefault(): void {
    $config = new FakeConfig([
      'sms_chat_environment_lockdown' => '',
      'sms_chat_details_preamble' => ' ',
      'sms_chat_test_mode' => '',
    ]);
    $this->assertTrue($config->environmentLockdown());
    $this->assertTrue($config->detailsPreamble());
    $this->assertFalse($config->testMode());
  }

  public function testLockdownOnlyOutsideProduction(): void {
    $this->assertFalse((new FakeConfig([], 'Production'))->lockdownActive());
    $this->assertTrue((new FakeConfig([], 'Staging'))->lockdownActive());
    $this->assertTrue((new FakeConfig(['sms_chat_environment_lockdown' => ''], 'Development'))->lockdownActive());
    $this->assertFalse((new FakeConfig(['sms_chat_environment_lockdown' => 'off'], 'Staging'))->lockdownActive());
    $this->assertFalse((new FakeConfig(['sms_chat_environment_lockdown' => FALSE], 'Development'))->lockdownActive());
  }

  public function testAllowedRecipientsKeepSpacesWithinAnEntry(): void {
    $config = new FakeConfig(['sms_chat_allowed_recipients' => "+1 500 555 0006; +1 (500) 555-0007\n+1500555001,\r\n , +1500-555-0006"]);
    $this->assertSame(['+15005550006', '+15005550007', '+1500555001'], $config->allowedRecipients());
  }

  public function testAllowedRecipientsDropEntriesWithoutDigits(): void {
    $config = new FakeConfig(['sms_chat_allowed_recipients' => 'none, +15005550006']);
    $this->assertSame(['+15005550006'], $config->allowedRecipients());
    $this->assertSame([], (new FakeConfig())->allowedRecipients());
  }

  public static function restrictions(): array {
    return [
      'empty' => ['', NULL],
      'blank' => ['  ', NULL],
      'separators only' => [' , ;', NULL],
      'numbers' => ['+15005550006, +1500555', ['+15005550006', '+1500555']],
      'no entry has digits' => ['none', []],
      'several entries without digits' => ['TBD; n/a', []],
      'some entries without digits' => ['none, +15005550006', ['+15005550006']],
    ];
  }

  #[DataProvider('restrictions')]
  public function testRecipientRestriction(string $value, ?array $expected): void {
    $config = new FakeConfig(['sms_chat_allowed_recipients' => $value]);
    $this->assertSame($expected, $config->recipientRestriction());
    $this->assertSame($expected ?? [], $config->allowedRecipients());
    $this->assertSame($expected === [], $config->allowedRecipientsMatchNothing());
  }

  public function testLongEntries(): void {
    $this->assertSame(['+15005550006 +15005550007', '1234567890123456'], Config::longEntries(['+15005550006 +15005550007', '+15005550006', '123456789012345', '1234567890123456']));
    $config = new FakeConfig(['sms_chat_allowed_recipients' => '+15005550006 +15005550007, +15005550008']);
    $this->assertSame(['+15005550006 +15005550007'], $config->longAllowedRecipients());
    $this->assertSame(['+1500555000615005550007', '+15005550008'], $config->allowedRecipients());
  }

  public function testNoEntryHasDigits(): void {
    $this->assertTrue(Config::noEntryHasDigits(['none']));
    $this->assertFalse(Config::noEntryHasDigits(['none', '+15005550006']));
    $this->assertFalse(Config::noEntryHasDigits([]));
  }

  public function testUnmatchableEntriesFromTheEnvironmentAreLoggedOnce(): void {
    $log = new FakeLog();
    $config = new FakeConfig(['sms_chat_allowed_recipients' => '+15005550006 +15005550007'], 'Production', ['sms_chat_allowed_recipients'], $log);
    $config->allowedRecipients();
    $config->recipientRestriction();
    $this->assertSame(['warning'], $log->levels());
    $this->assertSame('+15005550006 +15005550007', $log->entries[0][2]['entries']);

    $log = new FakeLog();
    $config = new FakeConfig(['sms_chat_allowed_recipients' => 'none'], 'Production', ['sms_chat_allowed_recipients'], $log);
    $config->allowedRecipients();
    $config->allowedRecipients();
    $this->assertSame(['warning'], $log->levels());
    $this->assertStringContainsString('no entry contains a digit', $log->entries[0][1]);
  }

  public function testUnrecognisedBooleanIsLoggedOncePerSetting(): void {
    $log = new FakeLog();
    $config = new FakeConfig(['sms_chat_test_mode' => ' fasle ', 'sms_chat_environment_lockdown' => 'enabled'], 'Production', [], $log);
    $this->assertTrue($config->testMode());
    $this->assertTrue($config->testMode());
    $this->assertTrue($config->environmentLockdown());
    $this->assertSame(['warning', 'warning'], $log->levels());
    $this->assertSame('CIVICRM_SMSCHAT_TEST_MODE', $log->entries[0][2]['env']);
    $this->assertSame('fasle', $log->entries[0][2]['value']);
    $this->assertSame('CIVICRM_SMSCHAT_ENVIRONMENT_LOCKDOWN', $log->entries[1][2]['env']);
  }

  public function testRecognisedBooleansAreNotLogged(): void {
    $log = new FakeLog();
    $config = new FakeConfig(['sms_chat_test_mode' => 'Off', 'sms_chat_environment_lockdown' => ' YES ', 'sms_chat_details_preamble' => ''], 'Production', [], $log);
    $config->testMode();
    $config->environmentLockdown();
    $config->detailsPreamble();
    $this->assertSame([], $log->entries);
  }

  public static function unrecognisedBooleans(): array {
    return [
      'misspelling' => [' fasle ', 'fasle'],
      'other word' => ['enabled', 'enabled'],
      'recognised on' => ['TRUE', NULL],
      'recognised off' => ['no', NULL],
      'blank' => [' ', NULL],
      'bool' => [TRUE, NULL],
      'int' => [2, NULL],
      'missing' => [NULL, NULL],
    ];
  }

  #[DataProvider('unrecognisedBooleans')]
  public function testUnrecognisedBoolean(mixed $value, ?string $expected): void {
    $config = new FakeConfig(['sms_chat_test_mode' => $value]);
    if ($value === NULL) {
      unset($config->values['sms_chat_test_mode']);
    }
    $this->assertSame($expected, $config->unrecognisedBoolean('sms_chat_test_mode'));
  }

  public function testSplitRecipients(): void {
    $this->assertSame(['+1 500 555 0006', '+1500555'], Config::splitRecipients(" +1 500 555 0006 ;;\n+1500555 "));
    $this->assertSame([], Config::splitRecipients(''));
  }

  public function testShortEntries(): void {
    $this->assertSame(['+1', '+44', '123'], Config::shortEntries(['+1', '+15005550006', '+44', 'x', '123', '+1 500']));
  }

  public function testShortEntriesFromTheEnvironmentAreLoggedOnce(): void {
    $log = new FakeLog();
    $config = new FakeConfig(['sms_chat_allowed_recipients' => '+1, +15005550006'], 'Production', ['sms_chat_allowed_recipients'], $log);
    $this->assertSame(['+1', '+15005550006'], $config->allowedRecipients());
    $config->allowedRecipients();
    $this->assertSame(['warning'], $log->levels());
    $this->assertSame('+1', $log->entries[0][2]['entries']);
    $this->assertSame(['+1'], $config->shortAllowedRecipients());
  }

  public function testShortEntriesFromTheDatabaseAreNotLogged(): void {
    $log = new FakeLog();
    $config = new FakeConfig(['sms_chat_allowed_recipients' => '+1'], 'Production', [], $log);
    $config->allowedRecipients();
    $this->assertSame([], $log->entries);
  }

}
