<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Subscriber;

use BlackBrickSoftware\CiviCRMSmsChat\Service\Config;
use BlackBrickSoftware\CiviCRMSmsChat\Subscriber\SystemCheckSubscriber;
use BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeConfig;
use Civi\Core\Event\GenericHookEvent;
use PHPUnit\Framework\TestCase;

final class SystemCheckSubscriberTest extends TestCase {

  public function testAllWell(): void {
    $this->assertSame([], $this->levels(new FakeConfig()));
  }

  public function testTestModeOutsideProduction(): void {
    $this->assertSame(['sms_chat_test_mode' => 'warning'], $this->levels(new FakeConfig(['sms_chat_test_mode' => TRUE], 'Development')));
  }

  public function testTestModeInProduction(): void {
    $this->assertSame(['sms_chat_test_mode' => 'error'], $this->levels(new FakeConfig(['sms_chat_test_mode' => '1'], 'Production')));
  }

  public function testLockdownWithAnEmptyList(): void {
    $this->assertSame(['sms_chat_lockdown' => 'notice'], $this->levels(new FakeConfig([], 'Staging')));
  }

  public function testLockdownWithAList(): void {
    $this->assertSame([], $this->levels(new FakeConfig(['sms_chat_allowed_recipients' => '+15005550006'], 'Staging')));
  }

  public function testTestModeUnderLockdownIsOneMessage(): void {
    $this->assertSame(['sms_chat_test_mode' => 'warning'], $this->levels(new FakeConfig(['sms_chat_test_mode' => TRUE], 'Staging')));
  }

  public function testCustomDataUnavailable(): void {
    $this->assertSame(['sms_chat_custom_data' => 'warning'], $this->levels(new FakeConfig(), customData: FALSE));
    $message = $this->subscriber(new FakeConfig(), customData: FALSE)->messages()[0];
    $this->assertStringContainsString('Disabling and re-enabling the SMS Chat extension re-activates the group and its fields.', $message->message);
    $this->assertStringNotContainsString('Re-enable them', $message->message);
  }

  public function testBundleMissing(): void {
    $this->assertSame(['sms_chat_bundle' => 'error'], $this->levels(new FakeConfig(), bundle: '/nonexistent/smschat.js'));
  }

  public function testShortAllowedRecipients(): void {
    $subscriber = $this->subscriber(new FakeConfig(['sms_chat_allowed_recipients' => '+1, +15005550006, <b>44</b>']));
    $messages = $subscriber->messages();
    $this->assertSame(['sms_chat_allowed_recipients'], array_map(fn($m) => $m->name, $messages));
    $this->assertSame('warning', $messages[0]->level);
    $this->assertStringContainsString('+1, &lt;b&gt;44&lt;/b&gt;', $messages[0]->message, 'entries are escaped');
  }

  public function testUnrecognisedTestModeValueIsNamed(): void {
    $messages = $this->subscriber(new FakeConfig(['sms_chat_test_mode' => 'fasle'], 'Production'))->messages();
    $this->assertSame(['sms_chat_test_mode'], array_map(fn($m) => $m->name, $messages));
    $this->assertStringContainsString('The value "fasle" is not recognised and is read as on', $messages[0]->message);

    $messages = $this->subscriber(new FakeConfig(['sms_chat_test_mode' => 'on'], 'Production'))->messages();
    $this->assertStringNotContainsString('not recognised', $messages[0]->message);
  }

  public function testEntriesTooLongToMatch(): void {
    $messages = $this->subscriber(new FakeConfig(['sms_chat_allowed_recipients' => '+15005550006 +15005550007']))->messages();
    $this->assertSame(['sms_chat_allowed_recipients_unmatchable'], array_map(fn($m) => $m->name, $messages));
    $this->assertSame('warning', $messages[0]->level);
    $this->assertStringContainsString('more than 15 digits, so they never match a number: +15005550006 +15005550007', $messages[0]->message);
  }

  public function testListWithoutDigitsMatchesNothing(): void {
    $messages = $this->subscriber(new FakeConfig(['sms_chat_allowed_recipients' => 'none'], 'Staging'))->messages();
    $this->assertSame(['sms_chat_allowed_recipients_unmatchable'], array_map(fn($m) => $m->name, $messages), 'not reported as an empty list');
    $this->assertStringContainsString('no entry in it contains a number', $messages[0]->message);
  }

  public function testMessagesAreAddedToTheEvent(): void {
    $existing = new \CRM_Utils_Check_Message('other', 'body', 'title');
    $messages = [$existing];
    $event = GenericHookEvent::create(['messages' => &$messages]);
    $this->subscriber(new FakeConfig(['sms_chat_test_mode' => TRUE]))->onCheck($event);
    $this->assertSame(['other', 'sms_chat_test_mode'], array_map(fn($m) => $m->name, $messages));
  }

  public function testSubscribesToTheCheckHook(): void {
    $this->assertSame(['hook_civicrm_check' => 'onCheck'], SystemCheckSubscriber::getSubscribedEvents());
  }

  /**
   * @return array<string, string> check name => level
   */
  private function levels(Config $config, bool $customData = TRUE, string $bundle = __FILE__): array {
    $levels = [];
    foreach ($this->subscriber($config, $customData, $bundle)->messages() as $message) {
      $levels[$message->name] = $message->level;
    }
    return $levels;
  }

  private function subscriber(Config $config, bool $customData = TRUE, string $bundle = __FILE__): SystemCheckSubscriber {
    return new class($config, $customData, $bundle) extends SystemCheckSubscriber {

      public function __construct(Config $config, private bool $customData, private string $bundle) {
        parent::__construct($config);
      }

      protected function customDataAvailable(): bool {
        return $this->customData;
      }

      protected function bundlePath(): string {
        return $this->bundle;
      }

      protected function settingsUrl(): string {
        return '/civicrm/admin/sms_chat?reset=1';
      }

    };
  }

}
