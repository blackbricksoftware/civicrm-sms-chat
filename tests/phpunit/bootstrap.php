<?php
declare(strict_types = 1);

/**
 * Unit tests run without CiviCRM: they cover the classes under src/ that do
 * not touch the database, with fakes for those that do. CiviCRM's own
 * classes that src/ refers to are stubbed below only as far as the tests
 * need.
 */

// phpcs:disable

namespace {

  require dirname(__DIR__, 2) . '/vendor/autoload.php';

  if (!class_exists('CRM_SmsChat_ExtensionUtil')) {
    class CRM_SmsChat_ExtensionUtil {

      const SHORT_NAME = 'sms_chat';
      const LONG_NAME = 'sms_chat';

      public static function ts($text, $params = []): string {
        foreach ($params as $key => $value) {
          if (is_int($key)) {
            $text = str_replace('%' . $key, (string) $value, $text);
          }
        }
        return $text;
      }

      public static function path($file = NULL): string {
        $base = dirname(__DIR__, 2);
        return $file === NULL ? $base : $base . DIRECTORY_SEPARATOR . $file;
      }

    }
  }

  if (!class_exists('CRM_Core_Exception')) {
    class CRM_Core_Exception extends Exception {

      private array $errorData;

      public function __construct($message, $error_code = 0, $errorData = [], $previous = NULL) {
        parent::__construct($message, is_numeric($error_code) ? (int) $error_code : 0, $previous);
        $this->errorData = $errorData + ['error_code' => $error_code];
      }

      public function getErrorCode() {
        return $this->errorData['error_code'];
      }

      public function getErrorData(): array {
        return $this->errorData;
      }

    }
  }

  if (!class_exists('CRM_SMS_Message')) {
    #[\AllowDynamicProperties]
    class CRM_SMS_Message {

      public $from;
      public $to;
      public $body;
      public $trackID;
      public $fromContactID;
      public $toContactID;

    }
  }

  if (!class_exists('CRM_SMS_Provider')) {
    abstract class CRM_SMS_Provider {

      /** What singleton() returns (or throws), set by a test. */
      public static mixed $singleton = NULL;

      /** Request parameters retrieve() reads. */
      public array $request = [];

      /** retrieve() calls: [name, abort]. */
      public array $retrieved = [];

      public static function &singleton($providerParams = [], $force = FALSE) {
        if (self::$singleton instanceof \Throwable) {
          throw self::$singleton;
        }
        if (self::$singleton === NULL) {
          throw new CRM_Core_Exception('Provider not known or not provided.');
        }
        $provider = self::$singleton;
        return $provider;
      }

      public function retrieve($name, $type, $abort = TRUE, $default = NULL, $location = 'REQUEST') {
        $this->retrieved[] = [$name, $abort];
        return $this->request[$name] ?? $default;
      }

    }
  }

  if (!class_exists('com_blackbricksoftware_twiliosms')) {
    class com_blackbricksoftware_twiliosms extends CRM_SMS_Provider {}
  }

  if (!class_exists('org_civicrm_sms_twilio')) {
    class org_civicrm_sms_twilio extends CRM_SMS_Provider {}
  }

  if (!class_exists('CRM_Core_PseudoConstant')) {
    class CRM_Core_PseudoConstant {

      /** @var array<string, array<string, int>> field name => option name => value, set by a test */
      public static array $keys = [];

      public static function getKey($baoName, $fieldName, $value) {
        return self::$keys[$fieldName][$value] ?? NULL;
      }

    }
  }

  if (!class_exists('CRM_Core_DAO')) {
    /**
     * executeQuery() only: composes the SQL the way core does (strtr over
     * %n placeholders, strings quoted) and hands it, with the params, to a
     * test's handler, which returns the rows.
     */
    class CRM_Core_DAO {

      /** @var (\Closure(string, array): array)|null composed SQL, params => rows */
      public static ?\Closure $handler = NULL;

      /** @var string[] composed SQL of every call */
      public static array $queries = [];

      public static function executeQuery($sql, $params = []) {
        $replace = [];
        foreach ($params as $n => [$value, $type]) {
          $replace['%' . $n] = $type === 'String' ? "'" . addslashes((string) $value) . "'" : (string) (int) $value;
        }
        $composed = strtr($sql, $replace);
        self::$queries[] = $composed;
        $rows = self::$handler ? (self::$handler)($composed, $params) : [];
        return new class($rows) {

          public function __construct(private array $rows) {}

          public function fetch(): bool {
            $row = array_shift($this->rows);
            if ($row === NULL) {
              return FALSE;
            }
            foreach ($row as $key => $value) {
              $this->$key = $value;
            }
            return TRUE;
          }

        };
      }

      public static function reset(): void {
        self::$handler = NULL;
        self::$queries = [];
      }

    }
  }

  if (!interface_exists('CRM_Utils_Cache_Interface')) {
    /**
     * The part of CiviCRM's cache interface that src/ uses.
     */
    interface CRM_Utils_Cache_Interface {

      public function set($key, $value, $ttl = NULL);

      public function get($key, $default = NULL);

      public function delete($key);

    }
  }

  if (!class_exists('PEAR_Error')) {
    class PEAR_Error {

      public function __construct(private string $message = '') {}

      public function getMessage(): string {
        return $this->message;
      }

    }
  }

  if (!class_exists('CRM_Utils_Check_Message')) {
    class CRM_Utils_Check_Message {

      public function __construct(
        public string $name,
        public string $message,
        public string $title,
        public string $level = 'warning',
        public ?string $icon = NULL,
      ) {}

      public function getName(): string {
        return $this->name;
      }

      public function getLevel(): string {
        return $this->level;
      }

    }
  }

  if (!class_exists('Civi')) {
    /**
     * Only the parts of Civi that src/ uses outside the database: the log and
     * the event dispatcher.
     */
    class Civi {

      /** @var array<int, array{0: string, 1: string, 2: string}> channel, level, message */
      public static array $logged = [];

      public static ?\BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeDispatcher $dispatcher = NULL;

      public static function log($channel = 'default'): object {
        return new class((string) $channel) {

          public function __construct(private string $channel) {}

          public function __call($level, $args) {
            \Civi::$logged[] = [$this->channel, $level, (string) ($args[0] ?? '')];
          }

        };
      }

      public static function dispatcher(): \BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeDispatcher {
        return self::$dispatcher ??= new \BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeDispatcher();
      }

      public static function reset(): void {
        self::$logged = [];
        self::$dispatcher = NULL;
      }

    }
  }

}

namespace Civi\Api4\Generic {

  if (!class_exists(DAOGetAction::class)) {
    /**
     * An API4 get action that records how it was built; execute() returns
     * the rows FakeApi4 gives it.
     */
    class DAOGetAction {

      public array $select = [];

      public array $join = [];

      public array $where = [];

      /** @var array<string, string> */
      public array $orderBy = [];

      public ?int $limit = NULL;

      public function __construct(public readonly string $entity, public readonly bool $checkPermissions) {}

      public function addSelect(string ...$fieldNames): static {
        array_push($this->select, ...$fieldNames);
        return $this;
      }

      public function addJoin(string $entity, string|bool $type = 'LEFT', $bridge = NULL, ...$conditions): static {
        if ($bridge) {
          array_unshift($conditions, $bridge);
        }
        array_unshift($conditions, $entity, $type);
        $this->join[] = $conditions;
        return $this;
      }

      public function addWhere(string $fieldName, string $op, $value = NULL): static {
        $this->where[] = [$fieldName, $op, $value];
        return $this;
      }

      public function addClause(string $operator, $condition1): static {
        if (!is_array($condition1[0])) {
          $condition1 = array_slice(func_get_args(), 1);
        }
        $this->where[] = [$operator, $condition1];
        return $this;
      }

      public function addOrderBy(string $fieldName, $direction = 'ASC'): static {
        $this->orderBy[$fieldName] = $direction;
        return $this;
      }

      public function setLimit(int $limit): static {
        $this->limit = $limit;
        return $this;
      }

      public function getCheckPermissions(): bool {
        return $this->checkPermissions;
      }

      public function execute(): \ArrayObject {
        return new \ArrayObject(\BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeApi4::run($this));
      }

    }
  }

}

namespace Civi\Api4 {

  use Civi\Api4\Generic\DAOGetAction;

  if (!class_exists(Activity::class)) {
    class Activity {

      public static function get($checkPermissions = TRUE): DAOGetAction {
        return new DAOGetAction('Activity', (bool) $checkPermissions);
      }

    }
  }

  if (!class_exists(Contact::class)) {
    class Contact {

      public static function get($checkPermissions = TRUE): DAOGetAction {
        return new DAOGetAction('Contact', (bool) $checkPermissions);
      }

    }
  }

  if (!class_exists(CustomField::class)) {
    class CustomField {

      public static function get($checkPermissions = TRUE): DAOGetAction {
        return new DAOGetAction('CustomField', (bool) $checkPermissions);
      }

    }
  }

  if (!class_exists(SmsProvider::class)) {
    class SmsProvider {

      public static function get($checkPermissions = TRUE): DAOGetAction {
        return new DAOGetAction('SmsProvider', (bool) $checkPermissions);
      }

    }
  }

}

namespace Civi\API\Exception {

  if (!class_exists(UnauthorizedException::class)) {
    class UnauthorizedException extends \CRM_Core_Exception {}
  }

}

namespace Civi\Core\Lock {

  if (!interface_exists(LockInterface::class)) {
    interface LockInterface {

      public function acquire($timeout = NULL);

      public function release();

      public function isFree();

      public function isAcquired();

    }
  }

}

namespace Psr\Log {

  if (!class_exists(LogLevel::class)) {
    class LogLevel {

      const EMERGENCY = 'emergency';
      const ALERT = 'alert';
      const CRITICAL = 'critical';
      const ERROR = 'error';
      const WARNING = 'warning';
      const NOTICE = 'notice';
      const INFO = 'info';
      const DEBUG = 'debug';

    }
  }

}

namespace Symfony\Component\EventDispatcher {

  if (!interface_exists(EventSubscriberInterface::class)) {
    interface EventSubscriberInterface {

      public static function getSubscribedEvents();

    }
  }

}

namespace Civi\Core\Event {

  if (!class_exists(GenericHookEvent::class)) {
    /**
     * Hook values are kept by reference, as in CiviCRM.
     */
    class GenericHookEvent {

      private array $hookValues = [];

      public static function create(array $params): self {
        $event = new self();
        $event->hookValues = $params;
        return $event;
      }

      public function &__get($name) {
        return $this->hookValues[$name];
      }

      public function __set($name, $value): void {
        $this->hookValues[$name] = $value;
      }

      public function __isset($name): bool {
        return isset($this->hookValues[$name]);
      }

    }
  }

}
