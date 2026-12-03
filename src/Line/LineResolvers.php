<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Line;

use BlackBrickSoftware\CiviCRMSmsChat\Service\Log;
use Civi\Core\Event\GenericHookEvent;

/**
 * Registry of LineResolverInterface implementations.
 *
 * Built-in: Twilio. Extension point: listen to the `sms_chat.resolvers`
 * event and append to $event->resolvers, e.g.
 *
 *   Civi::dispatcher()->addListener('sms_chat.resolvers', function ($e) {
 *     $e->resolvers[] = new MyProviderLineResolver();
 *   });
 */
final class LineResolvers {

  public const EVENT = 'sms_chat.resolvers';

  /** @var LineResolverInterface[]|null */
  private static ?array $resolvers = NULL;

  /** @return LineResolverInterface[] */
  public static function all(): array {
    if (self::$resolvers === NULL) {
      $resolvers = [new TwilioLineResolver()];
      try {
        $event = GenericHookEvent::create(['resolvers' => &$resolvers]);
        \Civi::dispatcher()->dispatch(self::EVENT, $event);
      }
      catch (\Throwable $e) {
        // Keep what was registered before the failing listener, including
        // the built-in resolver.
        (new Log())->warning('a {event} listener failed: {error}', [
          'event' => self::EVENT,
          'error' => $e->getMessage(),
          'exception' => $e,
        ]);
      }
      self::$resolvers = array_values(array_filter((array) $resolvers, fn($r) => $r instanceof LineResolverInterface));
    }
    return self::$resolvers;
  }

  public static function for(array $provider): ?LineResolverInterface {
    foreach (self::all() as $resolver) {
      if ($resolver->supports($provider)) {
        return $resolver;
      }
    }
    return NULL;
  }

  /**
   * @internal Clears the registered resolvers (tests, long-running processes).
   */
  public static function reset(): void {
    self::$resolvers = NULL;
  }

}
