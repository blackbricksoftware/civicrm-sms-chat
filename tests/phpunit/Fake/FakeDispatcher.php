<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake;

/**
 * Calls listeners added with addListener(), in the order added.
 */
class FakeDispatcher {

  /** @var array<string, callable[]> */
  public array $listeners = [];

  public function addListener(string $eventName, callable $listener): void {
    $this->listeners[$eventName][] = $listener;
  }

  public function dispatch(string $eventName, object $event): object {
    foreach ($this->listeners[$eventName] ?? [] as $listener) {
      $listener($event);
    }
    return $event;
  }

}
