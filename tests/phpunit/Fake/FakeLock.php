<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake;

use Civi\Core\Lock\LockInterface;

class FakeLock implements LockInterface {

  public bool $held = TRUE;

  public function acquire($timeout = NULL) {
    $this->held = TRUE;
    return TRUE;
  }

  public function release() {
    $this->held = FALSE;
    return TRUE;
  }

  public function isFree() {
    return !$this->held;
  }

  public function isAcquired() {
    return $this->held;
  }

}
