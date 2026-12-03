<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests;

use BlackBrickSoftware\CiviCRMSmsChat\Service\Config;
use BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeConfig;
use PHPUnit\Framework\TestCase;

/**
 * Setting names and env var names are part of the extension's public
 * interface: sites set them in their environment.
 */
final class SettingsMetadataTest extends TestCase {

  private static function metadata(): array {
    return require dirname(__DIR__, 2) . '/settings/sms_chat.setting.php';
  }

  public function testEverySettingIsDeclared(): void {
    $keys = array_keys(self::metadata());
    sort($keys);
    $expected = Config::SETTINGS;
    sort($expected);
    $this->assertSame($expected, $keys);
  }

  public function testEverySettingIsEnvLoadable(): void {
    foreach (self::metadata() as $key => $setting) {
      $this->assertSame($key, $setting['name'], $key);
      $this->assertTrue($setting['is_env_loadable'], $key);
      $this->assertSame('CIVICRM_SMSCHAT_' . strtoupper(substr($key, strlen('sms_chat_'))), $setting['global_name'], $key);
      $this->assertSame(Config::ENV[$key], $setting['global_name'], $key);
      $this->assertSame(1, $setting['is_domain'], $key);
      $this->assertNotSame('', trim((string) $setting['title']), $key);
      $this->assertNotSame('', trim((string) $setting['description']), $key);
    }
  }

  public function testTypes(): void {
    foreach (self::metadata() as $key => $setting) {
      if (in_array($key, Config::BOOLEAN_SETTINGS, TRUE)) {
        $this->assertSame('Boolean', $setting['type'], $key);
        $this->assertSame('checkbox', $setting['html_type'], $key);
        $this->assertIsBool($setting['default'], $key);
      }
      else {
        $this->assertSame('String', $setting['type'], $key);
        $this->assertSame('text', $setting['html_type'], $key);
      }
    }
  }

  public function testTestFakeUsesTheDeclaredDefaults(): void {
    foreach (self::metadata() as $key => $setting) {
      $this->assertSame($setting['default'], FakeConfig::DEFAULTS[$key], $key);
    }
  }

}
