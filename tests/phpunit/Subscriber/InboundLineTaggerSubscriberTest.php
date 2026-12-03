<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Subscriber;

use BlackBrickSoftware\CiviCRMSmsChat\Line\LineResolverInterface;
use BlackBrickSoftware\CiviCRMSmsChat\Line\LineResolvers;
use BlackBrickSoftware\CiviCRMSmsChat\Service\CustomData;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Preamble;
use BlackBrickSoftware\CiviCRMSmsChat\Subscriber\InboundLineTaggerSubscriber;
use BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeConfig;
use Civi\Core\Event\GenericHookEvent;
use PHPUnit\Framework\TestCase;

final class InboundLineTaggerSubscriberTest extends TestCase {

  private const INBOUND_TYPE = 5;

  protected function setUp(): void {
    $this->resetState();
  }

  protected function tearDown(): void {
    $this->resetState();
  }

  public function testSubscribedEvents(): void {
    $this->assertSame([
      'hook_civicrm_inboundSMS' => [
        ['onInboundSms', 10],
        ['writePreamble', -1000],
      ],
      'hook_civicrm_post' => 'onPost',
    ], InboundLineTaggerSubscriber::getSubscribedEvents());
  }

  public function testWritesThePreamble(): void {
    $provider = self::twilio(['To' => ' +15005550006 ', 'From' => '+15005550001']);
    $message = self::message("I <3 you\nsee you soon");
    $this->receive($provider, $message);
    $this->assertSame(Preamble::wrap('+15005550001', '+15005550006', "I <3 you\nsee you soon"), $message->body);
    $this->assertSame([['To', FALSE], ['From', FALSE]], $provider->retrieved, 'missing parameters never abort the request');
  }

  public function testNumbersOnTheMessageWin(): void {
    $provider = self::twilio(['To' => '+15005550007', 'From' => '+15005550002']);
    $message = self::message('hi');
    $message->to = '+15005550006';
    $message->from = '+15005550001';
    $this->receive($provider, $message);
    $this->assertSame(Preamble::wrap('+15005550001', '+15005550006', 'hi'), $message->body);
  }

  public function testWithoutToTheBodyIsUntouched(): void {
    $message = self::message('hi');
    $this->receive(self::twilio(['From' => '+15005550001']), $message);
    $this->assertSame('hi', $message->body);
  }

  public function testUnknownSenderStillGetsAPreamble(): void {
    $message = self::message('hi');
    $this->receive(self::twilio(['To' => '+15005550006']), $message);
    $this->assertSame(Preamble::wrap(NULL, '+15005550006', 'hi'), $message->body);
  }

  public function testABodyThatAlreadyHasTheBlockKeepsOne(): void {
    $body = "<p>From: +15005550001<br />\nTo: +15005550006</p>\n<hr />\n<p>I <3 you</p>";
    $message = self::message($body);
    $this->receive(self::twilio(['To' => '+15005550006', 'From' => '+15005550001']), $message);
    $this->assertSame($body, $message->body);
  }

  public function testABlockNamingAnotherLineIsWrappedLikeAnyText(): void {
    $body = '<p>From: +15005550002<br />To: +15005550007</p><hr />hi';
    $message = self::message($body);
    $this->receive(self::twilio(['To' => '+15005550006', 'From' => '+15005550001']), $message);
    $this->assertSame(Preamble::wrap('+15005550001', '+15005550006', $body), $message->body);
  }

  public function testPreambleSettingOff(): void {
    $message = self::message('hi');
    $this->receive(self::twilio(['To' => '+15005550006']), $message, new FakeConfig(['sms_chat_details_preamble' => FALSE]));
    $this->assertSame('hi', $message->body);
  }

  public function testProviderWithoutAResolverIsUntouched(): void {
    $message = self::message('hi');
    $this->receive(new class() extends \CRM_SMS_Provider {}, $message);
    $this->assertSame('hi', $message->body);
    $this->assertSame([], \Civi::$logged);
  }

  public function testUnresolvedProviderIsLoggedAtDebugLevel(): void {
    $message = self::message('hi');
    $this->receive(new \RuntimeException('not found'), $message);
    $this->assertSame('hi', $message->body);
    $this->assertSame([['default', 'debug', 'sms_chat: could not resolve inbound provider from request: not found']], \Civi::$logged);
  }

  public function testAFailingResolverLeavesTheMessageAlone(): void {
    \Civi::dispatcher()->addListener(LineResolvers::EVENT, function ($event): void {
      $event->resolvers[] = new class() implements LineResolverInterface {

        public function supports(array $provider): bool {
          return TRUE;
        }

        public function providerNumbers(array $provider): array {
          return [];
        }

        public function inboundNumbers(\CRM_SMS_Provider $provider, \CRM_SMS_Message $message): ?array {
          throw new \RuntimeException('boom');
        }

      };
    });
    $message = self::message('hi');
    $this->receive(new class() extends \CRM_SMS_Provider {}, $message);
    $this->assertSame('hi', $message->body);
    $this->assertSame([['sms_chat', 'warning', 'sms_chat: inbound message left untagged: boom']], \Civi::$logged);
  }

  public function testEachMessageStartsAfresh(): void {
    $first = self::message('first');
    $this->receive(self::twilio(['To' => '+15005550006']), $first);
    $second = self::message('second');
    $this->receive(self::twilio([]), $second);
    $this->assertSame('second', $second->body);
  }

  public function testPostWithoutAStashIsIgnored(): void {
    $event = GenericHookEvent::create(['action' => 'create', 'entity' => 'Activity', 'id' => 1, 'object' => new \stdClass()]);
    (new InboundLineTaggerSubscriber(new FakeConfig()))->onPost($event);
    $this->assertSame([], \Civi::$logged);
  }

  /**
   * Without the SMS_Chat fields (as in these tests), the activity that would
   * be tagged is named in a warning instead, and the stash is used up.
   */
  public function testOnlyTheMessagesOwnActivityIsTagged(): void {
    $message = self::message('hi');
    $message->from = '+15005550001';
    $this->receive(self::twilio(['To' => '+15005550006']), $message);
    $subscriber = new InboundLineTaggerSubscriber(new FakeConfig());

    $subscriber->onPost(self::post(7, '+15005550099'));
    $subscriber->onPost(self::post(8, NULL));
    $this->assertSame([], \Civi::$logged, 'other numbers are left alone');

    $subscriber->onPost(self::post(9, ' +15005550001 '));
    $this->assertSame([['sms_chat', 'warning', 'sms_chat: SMS_Chat custom fields are not active; inbound activity 9 left untagged']], \Civi::$logged);

    $subscriber->onPost(self::post(10, '+15005550001'));
    $this->assertCount(1, \Civi::$logged, 'the stash is used once');
  }

  public function testTheSenderIsTakenAfterOtherHandlers(): void {
    $message = self::message('hi');
    $message->from = '+15005550001';
    \CRM_SMS_Provider::$singleton = self::twilio(['To' => '+15005550006']);
    $subscriber = new InboundLineTaggerSubscriber(new FakeConfig());
    $event = GenericHookEvent::create(['message' => $message]);
    $subscriber->onInboundSms($event);
    // Another inboundSMS handler rewrites the sender.
    $message->from = '+15005550002';
    $subscriber->writePreamble($event);

    $subscriber->onPost(self::post(7, '+15005550001'));
    $this->assertSame([], \Civi::$logged);
    $subscriber->onPost(self::post(8, '+15005550002'));
    $this->assertCount(1, \Civi::$logged);
  }

  public function testAStashFromAnUnfinishedDispatchIsNotUsed(): void {
    $message = self::message('hi');
    $message->from = '+15005550001';
    \CRM_SMS_Provider::$singleton = self::twilio(['To' => '+15005550006']);
    $subscriber = new InboundLineTaggerSubscriber(new FakeConfig());
    // A later handler failed, so the last listener never ran.
    $subscriber->onInboundSms(GenericHookEvent::create(['message' => $message]));
    $subscriber->onPost(self::post(7, '+15005550001'));
    $this->assertSame([], \Civi::$logged);
  }

  public function testOtherActivitiesAreIgnored(): void {
    $message = self::message('hi');
    $message->from = '+15005550001';
    $this->receive(self::twilio(['To' => '+15005550006']), $message);
    $subscriber = new InboundLineTaggerSubscriber(new FakeConfig());
    $subscriber->onPost(GenericHookEvent::create(['action' => 'create', 'entity' => 'Activity', 'id' => 7, 'object' => (object) ['activity_type_id' => 3, 'phone_number' => '+15005550001']]));
    $subscriber->onPost(GenericHookEvent::create(['action' => 'edit', 'entity' => 'Activity', 'id' => 8, 'object' => (object) ['activity_type_id' => self::INBOUND_TYPE, 'phone_number' => '+15005550001']]));
    $this->assertSame([], \Civi::$logged);
    $subscriber->onPost(self::post(9, '+15005550001'));
    $this->assertCount(1, \Civi::$logged);
  }

  /**
   * Runs both inboundSMS listeners, in the order the dispatcher would.
   */
  private function receive(\CRM_SMS_Provider|\Throwable $provider, \CRM_SMS_Message $message, ?FakeConfig $config = NULL): void {
    \CRM_SMS_Provider::$singleton = $provider;
    $subscriber = new InboundLineTaggerSubscriber($config ?? new FakeConfig());
    $event = GenericHookEvent::create(['message' => $message]);
    $subscriber->onInboundSms($event);
    $subscriber->writePreamble($event);
  }

  private static function post(int $id, ?string $phoneNumber): GenericHookEvent {
    return GenericHookEvent::create([
      'action' => 'create',
      'entity' => 'Activity',
      'id' => $id,
      'object' => (object) ['activity_type_id' => self::INBOUND_TYPE, 'phone_number' => $phoneNumber],
    ]);
  }

  private static function twilio(array $request): \com_blackbricksoftware_twiliosms {
    $provider = new \com_blackbricksoftware_twiliosms();
    $provider->request = $request;
    return $provider;
  }

  private static function message(string $body): \CRM_SMS_Message {
    $message = new \CRM_SMS_Message();
    $message->body = $body;
    return $message;
  }

  private function resetState(): void {
    \Civi::reset();
    LineResolvers::reset();
    CustomData::reset();
    InboundLineTaggerSubscriber::reset();
    \CRM_SMS_Provider::$singleton = NULL;
    \CRM_Core_PseudoConstant::$keys = ['activity_type_id' => ['Inbound SMS' => self::INBOUND_TYPE]];
  }

}
