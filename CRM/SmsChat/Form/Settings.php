<?php
declare(strict_types = 1);

use BlackBrickSoftware\CiviCRMSmsChat\Service\Config;
use CRM_SmsChat_ExtensionUtil as E;

/**
 * Admin UI for sms_chat_* settings (Administer › System Settings › SMS Chat).
 *
 * All fields are backed by settings/sms_chat.setting.php, whose titles and
 * descriptions are shown here. Fields whose env var (CIVICRM_SMSCHAT_*) is
 * set are frozen by
 * BlackBrickSoftware\CiviCRMSmsChat\Subscriber\SettingsFormSubscriber.
 */
class CRM_SmsChat_Form_Settings extends CRM_Core_Form {

  public function buildQuickForm(): void {
    $this->setTitle(E::ts('SMS Chat Settings'));

    $config = \Civi::service(Config::class);
    // Filled in by SettingsFormSubscriber when env-managed fields exist.
    $this->assign('smschatOverridden', []);
    $this->assign('smschatEnvironment', $config->environment());
    $this->assign('smschatLockdownActive', $config->lockdownActive());
    $this->assign('smschatRecipientsRestricted', $config->recipientRestriction() !== NULL);

    $metadata = \Civi\Core\SettingsMetadata::getMetadata(['name' => Config::SETTINGS]);
    $title = fn(string $name): string => (string) ($metadata[$name]['title'] ?? $name);

    $this->add('checkbox', 'sms_chat_environment_lockdown', $title('sms_chat_environment_lockdown'));
    $this->add('text', 'sms_chat_allowed_recipients', $title('sms_chat_allowed_recipients'),
      ['size' => 60, 'placeholder' => '+15005550006, +1500555']);
    $this->add('checkbox', 'sms_chat_test_mode', $title('sms_chat_test_mode'));
    $this->add('checkbox', 'sms_chat_details_preamble', $title('sms_chat_details_preamble'));

    $this->addButtons([
      ['type' => 'submit', 'name' => E::ts('Save'), 'isDefault' => TRUE],
      ['type' => 'cancel', 'name' => E::ts('Cancel')],
    ]);

    $defaults = [];
    foreach (Config::SETTINGS as $name) {
      // Booleans as the extension reads them, e.g. an env value of "off" is
      // unchecked.
      $defaults[$name] = in_array($name, Config::BOOLEAN_SETTINGS, TRUE)
        ? ($config->boolValue($name) ? 1 : 0)
        : \Civi::settings()->get($name);
    }
    $this->setDefaults($defaults);

    $descriptions = [];
    foreach ($metadata as $name => $meta) {
      $descriptions[$name] = (string) ($meta['description'] ?? '');
    }
    $this->assign('smschatDescriptions', $descriptions);

    $this->addFormRule([self::class, 'formRule']);
    $this->assign('elementNames', $this->getRenderableElementNames());
    parent::buildQuickForm();
  }

  /**
   * Refuses allowed-recipient entries that match too much (a stray "+1"
   * would allow every number with that country code) or nothing (more
   * digits than any number has, or no digits at all).
   *
   * @return array|bool
   */
  public static function formRule(array $values) {
    if (\Civi::service(Config::class)->isOverridden('sms_chat_allowed_recipients')) {
      return TRUE;
    }
    $entries = Config::splitRecipients((string) ($values['sms_chat_allowed_recipients'] ?? ''));
    $problems = [];
    $short = Config::shortEntries($entries);
    if ($short !== []) {
      $problems[] = E::ts('Each entry needs at least %1 digits. These would match too many numbers: %2', [
        1 => Config::MIN_ENTRY_DIGITS,
        2 => implode(', ', $short),
      ]);
    }
    $long = Config::longEntries($entries);
    if ($long !== []) {
      $problems[] = E::ts('Entries with more than %1 digits never match a number; separate numbers with commas: %2', [
        1 => Config::MAX_ENTRY_DIGITS,
        2 => implode(', ', $long),
      ]);
    }
    if (Config::noEntryHasDigits($entries)) {
      $problems[] = E::ts('Enter phone numbers or prefixes, or leave this empty.');
    }
    return $problems === [] ? TRUE : ['sms_chat_allowed_recipients' => implode(' ', $problems)];
  }

  public function postProcess(): void {
    $values = $this->exportValues();
    $config = \Civi::service(Config::class);
    $settings = \Civi::settings();
    $ignored = 0;

    foreach (Config::SETTINGS as $name) {
      if ($config->isOverridden($name)) {
        $ignored++;
        continue;
      }
      $value = $values[$name] ?? NULL;
      if (in_array($name, Config::BOOLEAN_SETTINGS, TRUE)) {
        $value = !empty($value);
      }
      elseif (is_string($value)) {
        $value = trim($value);
      }
      $settings->set($name, $value);
    }

    if ($ignored) {
      \CRM_Core_Session::setStatus(E::ts('%1 environment-managed setting(s) were left unchanged.', [1 => $ignored]), E::ts('Note'), 'info');
    }
    \CRM_Core_Session::setStatus(E::ts('SMS Chat settings have been saved.'), E::ts('Saved'), 'success');
    parent::postProcess();
  }

  /**
   * @return string[]
   */
  public function getRenderableElementNames(): array {
    $names = [];
    foreach ($this->_elements as $element) {
      if (!empty($element->getLabel())) {
        $names[] = $element->getName();
      }
    }
    return $names;
  }

}
