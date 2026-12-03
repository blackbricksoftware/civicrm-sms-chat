<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake;

use BlackBrickSoftware\CiviCRMSmsChat\Service\Config;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Log;

/**
 * Settings from an array instead of Civi::settings(); defaults as in
 * settings/sms_chat.setting.php.
 */
class FakeConfig extends Config {

  public const DEFAULTS = [
    'sms_chat_environment_lockdown' => TRUE,
    'sms_chat_allowed_recipients' => '',
    'sms_chat_test_mode' => FALSE,
    'sms_chat_details_preamble' => TRUE,
  ];

  /**
   * @param array $values setting name => value
   * @param string[] $overridden setting names supplied by the environment
   */
  public function __construct(
    public array $values = [],
    public string $env = 'Production',
    public array $overridden = [],
    ?Log $log = NULL,
  ) {
    parent::__construct($log ?? new FakeLog());
    $this->values += self::DEFAULTS;
  }

  public function get(string $key): mixed {
    return $this->values[$key] ?? NULL;
  }

  public function defaultValue(string $key): mixed {
    return self::DEFAULTS[$key] ?? NULL;
  }

  public function isOverridden(string $key): bool {
    return in_array($key, $this->overridden, TRUE);
  }

  public function environment(): string {
    return $this->env;
  }

}
