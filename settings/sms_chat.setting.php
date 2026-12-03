<?php
declare(strict_types = 1);

use CRM_SmsChat_ExtensionUtil as E;

/**
 * Every setting here is both UI-editable (Administer › System Settings ›
 * SMS Chat) and env-overridable via the CIVICRM_SMSCHAT_* variable in
 * `global_name`. When the env var is set, CiviCRM's SettingsBag::getMandatory()
 * returns non-NULL and the settings form renders the field read-only
 * (BlackBrickSoftware\CiviCRMSmsChat\Subscriber\SettingsFormSubscriber).
 *
 * Booleans from the environment: "0", "false", "no" and "off" are off; an
 * empty value means the default; any other value is on, and a value other
 * than "1", "true", "yes" or "on" is logged as unrecognised.
 */
return [
  'sms_chat_details_preamble' => [
    'name' => 'sms_chat_details_preamble',
    'type' => 'Boolean',
    'default' => TRUE,
    'html_type' => 'checkbox',
    'title' => E::ts('Write From/To preamble into inbound SMS details'),
    'description' => E::ts('Prepends "From: … To: …" to the details of incoming messages whose line SMS Chat can identify (those from a provider with a line resolver, such as the Twilio providers), after other inbound SMS handlers have run, so the plain activity list shows which line a message arrived on. It is not added when another handler has already written the same block (one naming that line). The SMS Chat custom fields are written for those messages either way.'),
    'is_domain' => 1,
    'is_contact' => 0,
    'is_env_loadable' => TRUE,
    'global_name' => 'CIVICRM_SMSCHAT_DETAILS_PREAMBLE',
  ],
  'sms_chat_allowed_recipients' => [
    'name' => 'sms_chat_allowed_recipients',
    'type' => 'String',
    'default' => '',
    'html_type' => 'text',
    'title' => E::ts('Allowed SMS recipients'),
    'description' => E::ts('E.164 numbers and/or prefixes of at least 4 digits, separated by commas, semicolons or line breaks (e.g. +15005550006, +1500555). When the list is not empty, SMS Chat refuses to send to any other number, in every environment and in test mode; a value with no number in it allows none.'),
    'is_domain' => 1,
    'is_contact' => 0,
    'is_env_loadable' => TRUE,
    'global_name' => 'CIVICRM_SMSCHAT_ALLOWED_RECIPIENTS',
  ],
  'sms_chat_environment_lockdown' => [
    'name' => 'sms_chat_environment_lockdown',
    'type' => 'Boolean',
    'default' => TRUE,
    'html_type' => 'checkbox',
    'title' => E::ts('Lock down sending outside Production'),
    'description' => E::ts('When the CiviCRM environment (Administer › System Settings › Debugging and Error Handling) is not "Production", SMS Chat\'s own sends go only to numbers on the allowed-recipients list, and none go out while that list is empty (unless test mode is on). Other ways of sending SMS, such as core\'s Send SMS action, SMS mailings and scheduled reminders, are not covered.'),
    'is_domain' => 1,
    'is_contact' => 0,
    'is_env_loadable' => TRUE,
    'global_name' => 'CIVICRM_SMSCHAT_ENVIRONMENT_LOCKDOWN',
  ],
  'sms_chat_test_mode' => [
    'name' => 'sms_chat_test_mode',
    'type' => 'Boolean',
    'default' => FALSE,
    'html_type' => 'checkbox',
    'title' => E::ts('Test mode (record, do not deliver)'),
    'description' => E::ts('Messages sent from SMS Chat are recorded as SMS activities as a real send would be, but are never handed to the SMS provider. For exercising the full UI in development without any provider traffic. A non-empty allowed-recipients list still applies.'),
    'is_domain' => 1,
    'is_contact' => 0,
    'is_env_loadable' => TRUE,
    'global_name' => 'CIVICRM_SMSCHAT_TEST_MODE',
  ],
];
