<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Service;

use BlackBrickSoftware\CiviCRMSmsChat\Service\Sender;
use BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeConfig;
use BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeProvider;
use BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeSender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SenderTest extends TestCase {

  private const LINE = ['id' => 7, 'title' => 'Main line', 'numbers' => ['+15005550006', '+15005550007'], 'isDefault' => TRUE];

  private const CONTACT = 5;

  private const STAFF = 2;

  private FakeProvider $provider;

  protected function setUp(): void {
    $this->provider = new FakeProvider();
    \CRM_SMS_Provider::$singleton = $this->provider;
  }

  protected function tearDown(): void {
    \CRM_SMS_Provider::$singleton = NULL;
  }

  public function testSendRecordsTheParentAndTagsTheProvidersDelivery(): void {
    $sender = new FakeSender();
    $this->provider->onSend = function () use ($sender): void {
      $sender->providerDelivery = 150;
    };
    $sent = $sender->send(self::CONTACT, 7, ' Hello ', self::STAFF, 'ref-1');

    $this->assertSame(150, $sent['id']);
    $this->assertSame(101, $sent['parentId']);
    $this->assertSame('SM0001', $sent['sid']);
    $this->assertSame('Hello', $sent['text']);
    $this->assertSame('+15005550006', $sent['line']);
    $this->assertSame('+15005550001', $sent['peer']);
    $this->assertFalse($sent['test']);
    $this->assertSame(['SMS'], $sender->recordedTypes());
    $this->assertSame('SMS Chat via Main line', $sender->activities[101]['subject']);
    $this->assertSame([[150, '+15005550006', '+15005550001']], $sender->lineData);

    $this->assertCount(1, $this->provider->sent);
    $this->assertSame('+15005550001', $this->provider->sent[0]['to']);
    $this->assertSame(['To' => '+15005550001', 'contact_id' => self::CONTACT, 'parent_activity_id' => 101, 'provider_id' => 7, 'activity_subject' => 'SMS Chat via Main line'], $this->provider->sent[0]['header']);

    $key = Sender::refKey(self::CONTACT, 'ref-1');
    $this->assertSame($sent, $sender->cache->values[$key]);
    $this->assertSame(Sender::REF_TTL, $sender->cache->ttls[$key]);
    $this->assertSame(['data.sms_chat.send.' . sha1($key)], $sender->lockNames);
    $this->assertFalse($sender->locks[0]->held, 'the lock is released');
  }

  public function testADeliveryIsRecordedWhenTheProviderRecordsNone(): void {
    $sender = new FakeSender();
    $sent = $sender->send(self::CONTACT, 7, 'Hello', self::STAFF);
    $this->assertSame(['SMS', 'SMS delivery'], $sender->recordedTypes());
    $this->assertSame(102, $sent['id']);
    $this->assertSame('SM0001', $sender->activities[102]['result']);
    $this->assertSame([], $sender->lineData);
    $this->assertSame([], $sender->lockNames, 'no client reference, no lock');
    $this->assertSame([], $sender->cache->values);
  }

  public function testARepeatedClientReferenceReturnsTheFirstResult(): void {
    $sender = new FakeSender();
    $first = $sender->send(self::CONTACT, 7, 'Hello', self::STAFF, 'ref-1');
    $again = $sender->send(self::CONTACT, 7, 'Hello', self::STAFF, 'ref-1');
    $this->assertSame($first, $again);
    $this->assertCount(1, $this->provider->sent);
    $this->assertSame(1, $sender->sendableCalls);
    $this->assertSame(['SMS', 'SMS delivery'], $sender->recordedTypes());
  }

  public function testTheClientReferenceIsPerContact(): void {
    $sender = new FakeSender();
    $sender->send(self::CONTACT, 7, 'Hello', self::STAFF, 'ref-1');
    $sender->send(self::CONTACT + 1, 7, 'Hello', self::STAFF, 'ref-1');
    $this->assertCount(2, $this->provider->sent);
  }

  public function testAClientReferenceBeingSentIsInProgress(): void {
    $sender = new FakeSender();
    $key = Sender::refKey(self::CONTACT, 'ref-1');
    $sender->cache->set($key, Sender::PENDING);
    $this->assertInProgress(fn() => $sender->send(self::CONTACT, 7, 'Hello', self::STAFF, 'ref-1'));
    $this->assertSame(Sender::PENDING, $sender->cache->values[$key], 'the other request keeps its marker');
    $this->assertSame([], $this->provider->sent);
    $this->assertSame([], $sender->activities);
    $this->assertSame(0, $sender->sendableCalls);
    $this->assertFalse($sender->locks[0]->held);
  }

  public function testALockHeldByAnotherRequestIsInProgress(): void {
    $sender = new FakeSender();
    $sender->lockTaken = TRUE;
    $this->assertInProgress(fn() => $sender->send(self::CONTACT, 7, 'Hello', self::STAFF, 'ref-1'));
    $this->assertSame([], $sender->cache->values);
    $this->assertSame([], $this->provider->sent);
    $this->assertSame(0, $sender->sendableCalls);
  }

  public function testTheClientReferenceIsMarkedBeforeAnythingIsLookedUp(): void {
    $sender = new FakeSender();
    $key = Sender::refKey(self::CONTACT, 'ref-1');
    $seen = $ttl = NULL;
    $sender->onSendable = function () use ($sender, $key, &$seen, &$ttl): void {
      $seen = $sender->cache->values[$key] ?? NULL;
      $ttl = $sender->cache->ttls[$key] ?? NULL;
    };
    $sender->send(self::CONTACT, 7, 'Hello', self::STAFF, 'ref-1');
    $this->assertSame(Sender::PENDING, $seen);
    $this->assertSame(Sender::PENDING_TTL, $ttl);
    $this->assertFalse($sender->locks[0]->held, 'the lock is not held while sending');
  }

  public function testARefusalRecordsNothingAndCanBeRetried(): void {
    $sender = new FakeSender();
    $sender->context['blockers'] = ['do_not_sms'];
    $this->assertRefused('This contact cannot be texted: the contact is set to "Do not SMS".', fn() => $sender->send(self::CONTACT, 7, 'Hello', self::STAFF, 'ref-1'));
    $this->assertSame([], $sender->activities);
    $this->assertSame([], $this->provider->sent);
    $this->assertSame([], $sender->cache->values);

    $sender->context['blockers'] = [];
    $sender->send(self::CONTACT, 7, 'Hello', self::STAFF, 'ref-1');
    $this->assertCount(1, $this->provider->sent);
  }

  public function testPermissionAndGuardBlockersAreLeftToTheirOwnChecks(): void {
    $sender = new FakeSender();
    $sender->context['blockers'] = ['no_permission', 'not_allowed', 'locked_down'];
    $sender->send(self::CONTACT, 7, 'Hello', self::STAFF);
    $this->assertCount(1, $this->provider->sent);
  }

  public function testANumberNotOnTheListIsRefused(): void {
    $sender = new FakeSender(new FakeConfig(['sms_chat_allowed_recipients' => '+15005550006']));
    $this->assertRefused('+15005550001 is not on the allowed-recipients list, so this message was not sent.', fn() => $sender->send(self::CONTACT, 7, 'Hello', self::STAFF, 'ref-1'));
    $this->assertSame([], $sender->activities);
    $this->assertSame([], $this->provider->sent);
    $this->assertSame([], $sender->cache->values);
  }

  public function testTheLockdownRefuses(): void {
    $sender = new FakeSender(new FakeConfig([], 'Staging'));
    $this->assertRefused('Sending is locked down in the "Staging" environment and no allowed recipients are configured (Administer › System Settings › SMS Chat).', fn() => $sender->send(self::CONTACT, 7, 'Hello', self::STAFF));
    $this->assertSame([], $sender->activities);
  }

  public function testAnUnknownLineIsRefused(): void {
    $sender = new FakeSender();
    $this->assertRefused('That SMS line is not available.', fn() => $sender->send(self::CONTACT, 99, 'Hello', self::STAFF, 'ref-1'));
    $this->assertSame([], $sender->cache->values);
    $this->assertSame(0, $sender->sendableCalls);
  }

  public function testEmptyAndOverlongMessagesAreRefusedFirst(): void {
    $sender = new FakeSender();
    $this->assertRefused('Message is empty.', fn() => $sender->send(self::CONTACT, 7, '  ', self::STAFF, 'ref-1'));
    $this->assertRefused('Message exceeds 460 characters.', fn() => $sender->send(self::CONTACT, 7, str_repeat('x', 461), self::STAFF, 'ref-1'));
    $this->assertSame([], $sender->lockNames);
  }

  public static function rejections(): array {
    return [
      'error object' => [new \PEAR_Error('invalid number'), 'invalid number'],
      'exception' => [new \RuntimeException('timeout'), 'timeout'],
    ];
  }

  #[DataProvider('rejections')]
  public function testAProviderRejectionDeletesTheParentAndClearsTheReference(object $result, string $message): void {
    $sender = new FakeSender();
    $this->provider->result = $result;
    $this->assertRefused('The SMS provider rejected the message: ' . $message, fn() => $sender->send(self::CONTACT, 7, 'Hello', self::STAFF, 'ref-1'));
    $this->assertSame([101], $sender->deleted);
    $this->assertSame([], $sender->recordedTypes());
    $this->assertSame([], $sender->cache->values);
    $this->assertSame(['error'], $sender->fakeLog->levels());

    $this->provider->result = 'SM0002';
    $this->assertSame('SM0002', $sender->send(self::CONTACT, 7, 'Hello', self::STAFF, 'ref-1')['sid'], 'the reference can be retried');
  }

  public function testAProviderThatCannotLoadFailsTheSend(): void {
    \CRM_SMS_Provider::$singleton = new \RuntimeException('Provider not known or not provided.');
    $sender = new FakeSender();
    $this->assertRefused('The SMS provider rejected the message: Provider not known or not provided.', fn() => $sender->send(self::CONTACT, 7, 'Hello', self::STAFF, 'ref-1'));
    $this->assertSame([101], $sender->deleted);
    $this->assertSame([], $sender->cache->values);
  }

  public function testABookkeepingFailureAfterSendingReturnsTheParent(): void {
    $sender = new FakeSender();
    $sender->findFailure = new \RuntimeException('connection lost');
    $sent = $sender->send(self::CONTACT, 7, 'Hello', self::STAFF, 'ref-1');
    $this->assertSame(101, $sent['id']);
    $this->assertSame('SM0001', $sent['sid']);
    $this->assertSame([], $sender->deleted);
    $this->assertSame(['error'], $sender->fakeLog->levels());
    $this->assertSame($sent, $sender->cache->values[Sender::refKey(self::CONTACT, 'ref-1')], 'a retry gets this result, not a second message');
  }

  public function testTestModeNeverCallsTheProvider(): void {
    $sender = new FakeSender(new FakeConfig(['sms_chat_test_mode' => TRUE]));
    $sent = $sender->send(self::CONTACT, 7, 'Hello', self::STAFF, 'ref-1');
    $this->assertSame([], $this->provider->sent);
    $this->assertTrue($sent['test']);
    $this->assertMatchesRegularExpression('/^TEST-[0-9A-F]{12}$/', (string) $sent['sid']);
    $this->assertSame(['SMS', 'SMS delivery'], $sender->recordedTypes());
    $this->assertSame('SMS Chat via Main line (test mode, not sent)', $sender->activities[101]['subject']);
    $this->assertSame($sent['sid'], $sender->activities[102]['result']);
    $this->assertSame(102, $sent['id']);
  }

  public function testTestModeWorksUnderLockdownWithoutAList(): void {
    $sender = new FakeSender(new FakeConfig(['sms_chat_test_mode' => TRUE], 'Staging'));
    $this->assertTrue($sender->send(self::CONTACT, 7, 'Hello', self::STAFF)['test']);
  }

  public function testTestModeStillHonoursTheList(): void {
    $sender = new FakeSender(new FakeConfig(['sms_chat_test_mode' => TRUE, 'sms_chat_allowed_recipients' => '+15005550006']));
    $this->assertRefused('+15005550001 is not on the allowed-recipients list, so this message was not sent.', fn() => $sender->send(self::CONTACT, 7, 'Hello', self::STAFF));
    $this->assertSame([], $sender->activities);
  }

  private function assertInProgress(callable $send): void {
    try {
      $send();
      $this->fail('Expected the send to be refused as in progress.');
    }
    catch (\CRM_Core_Exception $e) {
      $this->assertSame('in_progress', $e->getErrorCode());
      $this->assertSame('This message is already being sent.', $e->getMessage());
    }
  }

  private function assertRefused(string $message, callable $send): void {
    try {
      $send();
      $this->fail('Expected the send to be refused.');
    }
    catch (\CRM_Core_Exception $e) {
      $this->assertSame($message, $e->getMessage());
    }
  }

  public function testProviderSaysWhichNumber(): void {
    $provider = new class() {

      public ?string $askedFor = NULL;

      public function fromNumberFor(string $to): ?string {
        $this->askedFor = $to;
        return '+1 500 555 0007';
      }

    };
    $this->assertSame('+15005550007', Sender::fromNumber($provider, self::LINE, '+15005550001'));
    $this->assertSame('+15005550001', $provider->askedFor);
  }

  public function testProviderWithoutANumberUsesTheFirst(): void {
    $provider = new class() {

      public function fromNumberFor(string $to): ?string {
        return NULL;
      }

    };
    $this->assertSame('+15005550006', Sender::fromNumber($provider, self::LINE, '+15005550001'));
  }

  public function testAlphanumericSenderUsesTheFirst(): void {
    $provider = new class() {

      public function fromNumberFor(string $to): string {
        return 'MyOrg';
      }

    };
    $this->assertSame('+15005550006', Sender::fromNumber($provider, self::LINE, '+15005550001'));
  }

  public function testThrowingProviderUsesTheFirst(): void {
    $provider = new class() {

      public function fromNumberFor(string $to): string {
        throw new \RuntimeException('no');
      }

    };
    $this->assertSame('+15005550006', Sender::fromNumber($provider, self::LINE, '+15005550001'));
  }

  public function testProviderThatCannotSayUsesTheFirst(): void {
    $this->assertSame('+15005550006', Sender::fromNumber(new \stdClass(), self::LINE, '+15005550001'));
    $this->assertSame('+15005550006', Sender::fromNumber(NULL, self::LINE, '+15005550001'));
  }

  public function testLineWithoutNumbers(): void {
    $this->assertNull(Sender::fromNumber(NULL, ['numbers' => []] + self::LINE, '+15005550001'));
  }

  public function testBlockerReasons(): void {
    $this->assertSame(
      ['the contact is deceased', 'the contact replied STOPALL to opt out and has not replied START'],
      Sender::blockerReasons(['deceased', 'opted_out'], ['keyword' => 'STOPALL'])
    );
    $this->assertSame(['the contact is in the trash'], Sender::blockerReasons(['deleted']));
    $this->assertSame([], Sender::blockerReasons([]));
  }

  public function testRefKeyIsPerContactAndHidesTheReference(): void {
    $key = Sender::refKey(5, 'abc');
    $this->assertSame('sms_chat_send_5_' . sha1('abc'), $key);
    $this->assertNotSame($key, Sender::refKey(6, 'abc'));
    $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.]+$/', Sender::refKey(5, '{weird}/ref:@'), 'valid cache key characters only');
  }

}
