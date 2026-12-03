<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Line;

use BlackBrickSoftware\CiviCRMSmsChat\Line\LineResolverInterface;
use BlackBrickSoftware\CiviCRMSmsChat\Line\LineResolvers;
use BlackBrickSoftware\CiviCRMSmsChat\Line\TwilioLineResolver;
use PHPUnit\Framework\TestCase;

final class LineResolversTest extends TestCase {

  protected function setUp(): void {
    \Civi::reset();
    LineResolvers::reset();
  }

  protected function tearDown(): void {
    \Civi::reset();
    LineResolvers::reset();
  }

  public function testBuiltInResolver(): void {
    $resolvers = LineResolvers::all();
    $this->assertCount(1, $resolvers);
    $this->assertInstanceOf(TwilioLineResolver::class, $resolvers[0]);
    $this->assertInstanceOf(TwilioLineResolver::class, LineResolvers::for(['name' => 'org.civicrm.sms.twilio']));
    $this->assertNull(LineResolvers::for(['name' => 'other']));
  }

  public function testListenersAddResolversAndOtherValuesAreDropped(): void {
    $custom = self::resolver('custom.provider');
    \Civi::dispatcher()->addListener(LineResolvers::EVENT, function ($event) use ($custom): void {
      $event->resolvers[] = $custom;
      $event->resolvers[] = 'not a resolver';
    });
    $this->assertSame($custom, LineResolvers::for(['name' => 'custom.provider']));
    $this->assertCount(2, LineResolvers::all());
  }

  public function testAFailingListenerKeepsTheResolversSoFar(): void {
    $custom = self::resolver('custom.provider');
    \Civi::dispatcher()->addListener(LineResolvers::EVENT, function ($event) use ($custom): void {
      $event->resolvers[] = $custom;
    });
    \Civi::dispatcher()->addListener(LineResolvers::EVENT, function (): void {
      throw new \RuntimeException('listener failed');
    });
    $this->assertCount(2, LineResolvers::all());
    $this->assertInstanceOf(TwilioLineResolver::class, LineResolvers::for(['name' => 'com.blackbricksoftware.twiliosms']));
    $this->assertSame([['sms_chat', 'warning', 'sms_chat: a sms_chat.resolvers listener failed: listener failed']], \Civi::$logged);
  }

  public function testResolversAreCachedUntilReset(): void {
    $first = LineResolvers::all();
    \Civi::dispatcher()->addListener(LineResolvers::EVENT, function ($event): void {
      $event->resolvers[] = self::resolver('late');
    });
    $this->assertSame($first, LineResolvers::all());
    LineResolvers::reset();
    $this->assertCount(2, LineResolvers::all());
  }

  private static function resolver(string $name): LineResolverInterface {
    return new class($name) implements LineResolverInterface {

      public function __construct(private string $name) {}

      public function supports(array $provider): bool {
        return ($provider['name'] ?? '') === $this->name;
      }

      public function providerNumbers(array $provider): array {
        return [];
      }

      public function inboundNumbers(\CRM_SMS_Provider $provider, \CRM_SMS_Message $message): ?array {
        return NULL;
      }

    };
  }

}
