<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake;

use Civi\Api4\Generic\DAOGetAction;

/**
 * What the stubbed API4 get actions (tests/phpunit/bootstrap.php) return:
 * every executed action is recorded, and a test's handler for the entity
 * gives its rows (none without one).
 */
final class FakeApi4 {

  /** @var DAOGetAction[] executed actions, in order */
  public static array $executed = [];

  /** @var array<string, \Closure(DAOGetAction): array> entity => rows */
  public static array $handlers = [];

  public static function run(DAOGetAction $action): array {
    self::$executed[] = $action;
    $handler = self::$handlers[$action->entity] ?? NULL;
    return $handler ? array_values($handler($action)) : [];
  }

  /**
   * @return DAOGetAction[] the executed actions on one entity
   */
  public static function executed(string $entity): array {
    return array_values(array_filter(self::$executed, fn(DAOGetAction $action): bool => $action->entity === $entity));
  }

  public static function reset(): void {
    self::$executed = [];
    self::$handlers = [];
  }

}
