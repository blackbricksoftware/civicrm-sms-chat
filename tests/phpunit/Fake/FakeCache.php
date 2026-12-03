<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake;

/**
 * An in-memory cache that remembers the time-to-live of each entry.
 */
class FakeCache implements \CRM_Utils_Cache_Interface {

  /** @var array<string, mixed> */
  public array $values = [];

  /** @var array<string, int|null> */
  public array $ttls = [];

  public function set($key, $value, $ttl = NULL) {
    $this->values[$key] = $value;
    $this->ttls[$key] = $ttl;
    return TRUE;
  }

  public function get($key, $default = NULL) {
    return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
  }

  public function delete($key) {
    unset($this->values[$key], $this->ttls[$key]);
    return TRUE;
  }

}
