<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Subscriber;

use BlackBrickSoftware\CiviCRMSmsChat\Service\Config;
use BlackBrickSoftware\CiviCRMSmsChat\Service\CustomData;
use Civi\Core\Event\GenericHookEvent;
use CRM_SmsChat_ExtensionUtil as E;
use Psr\Log\LogLevel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * System status checks (Administer › Administration Console › System Status)
 * for states in which SMS Chat does not do what staff expect: test mode,
 * the lockdown refusing every send, line attribution switched off, a missing
 * interface bundle, and allowed-recipient entries that match too much or
 * nothing.
 */
class SystemCheckSubscriber implements EventSubscriberInterface {

  public function __construct(private readonly Config $config) {}

  public static function getSubscribedEvents(): array {
    return ['hook_civicrm_check' => 'onCheck'];
  }

  public function onCheck(GenericHookEvent $event): void {
    $eventMessages = &$event->messages;
    foreach ($this->messages() as $message) {
      $eventMessages[] = $message;
    }
  }

  /**
   * @return \CRM_Utils_Check_Message[]
   */
  public function messages(): array {
    $messages = [];
    $environment = $this->config->environment();
    $settings = E::ts('<a href="%1">SMS Chat settings</a>', [1 => $this->settingsUrl()]);

    if ($this->config->testMode()) {
      $production = $environment === 'Production';
      $messages[] = $this->message('sms_chat_test_mode', $production ? LogLevel::ERROR : LogLevel::WARNING,
        E::ts('SMS Chat test mode is on'),
        ($production
          ? E::ts('This is the Production environment, and messages sent from SMS Chat are recorded but never delivered.')
          : E::ts('Messages sent from SMS Chat are recorded but not delivered.'))
        . ' ' . E::ts('Test mode is set on the %1 page or by %2.', [1 => $settings, 2 => Config::ENV['sms_chat_test_mode']])
        . $this->unrecognisedNote('sms_chat_test_mode'));
    }
    elseif ($this->config->lockdownActive() && $this->config->recipientRestriction() === NULL) {
      $messages[] = $this->message('sms_chat_lockdown', LogLevel::NOTICE,
        E::ts('SMS Chat sending is locked down'),
        E::ts('This is the "%1" environment and no allowed recipients are configured, so SMS Chat sends no messages. Add test numbers to the allowed recipients on the %2 page or in %3.', [
          1 => htmlspecialchars($environment, ENT_QUOTES),
          2 => $settings,
          3 => Config::ENV['sms_chat_allowed_recipients'],
        ]));
    }

    if (!$this->customDataAvailable()) {
      $messages[] = $this->message('sms_chat_custom_data', LogLevel::WARNING,
        E::ts('SMS Chat line attribution is off'),
        E::ts('The "SMS Chat" custom field group, or its Line Number or Contact Number field, is missing or disabled. New messages are not attributed to a line, and the line filter is not available. Disabling and re-enabling the SMS Chat extension re-activates the group and its fields.'));
    }

    if (!is_file($this->bundlePath())) {
      $messages[] = $this->message('sms_chat_bundle', LogLevel::ERROR,
        E::ts('SMS Chat interface file is missing'),
        E::ts('The file dist/smschat.js is missing from the SMS Chat extension, so the SMS Chat tab cannot load. Reinstall the extension from a release, or build the interface from ui/.'));
    }

    $short = $this->config->shortAllowedRecipients();
    if ($short !== []) {
      $messages[] = $this->message('sms_chat_allowed_recipients', LogLevel::WARNING,
        E::ts('SMS Chat allowed recipients include very short entries'),
        E::ts('These allowed-recipient entries have fewer than %1 digits and match a very large range of numbers: %2. Use full numbers or longer prefixes, separated by commas.', [
          1 => Config::MIN_ENTRY_DIGITS,
          2 => htmlspecialchars(implode(', ', $short), ENT_QUOTES),
        ]));
    }

    $unmatchable = [];
    $long = $this->config->longAllowedRecipients();
    if ($long !== []) {
      $unmatchable[] = E::ts('These allowed-recipient entries have more than %1 digits, so they never match a number: %2. Separate numbers with commas.', [
        1 => Config::MAX_ENTRY_DIGITS,
        2 => htmlspecialchars(implode(', ', $long), ENT_QUOTES),
      ]);
    }
    if ($this->config->allowedRecipientsMatchNothing()) {
      $unmatchable[] = E::ts('The allowed recipients setting has a value, but no entry in it contains a number, so SMS Chat sends no messages. Enter numbers separated by commas, or clear the setting.');
    }
    if ($unmatchable !== []) {
      $messages[] = $this->message('sms_chat_allowed_recipients_unmatchable', LogLevel::WARNING,
        E::ts('SMS Chat allowed recipients include entries that match no number'),
        implode(' ', $unmatchable) . ' ' . E::ts('The list is set on the %1 page or by %2.', [1 => $settings, 2 => Config::ENV['sms_chat_allowed_recipients']]));
    }

    return $messages;
  }

  /**
   * A sentence naming a boolean setting's unrecognised value, or ''.
   */
  private function unrecognisedNote(string $key): string {
    $value = $this->config->unrecognisedBoolean($key);
    if ($value === NULL) {
      return '';
    }
    return ' ' . E::ts('The value "%1" is not recognised and is read as on; use 1 or 0.', [1 => htmlspecialchars($value, ENT_QUOTES)]);
  }

  protected function customDataAvailable(): bool {
    return CustomData::available();
  }

  protected function bundlePath(): string {
    return E::path('dist/smschat.js');
  }

  protected function settingsUrl(): string {
    return \CRM_Utils_System::url('civicrm/admin/sms_chat', 'reset=1');
  }

  private function message(string $name, string $level, string $title, string $body): \CRM_Utils_Check_Message {
    return new \CRM_Utils_Check_Message($name, $body, $title, $level, 'fa-comments');
  }

}
