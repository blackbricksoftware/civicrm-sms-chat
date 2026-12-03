<?php
declare(strict_types = 1);

// phpcs:disable PSR1.Files.SideEffects
require_once 'sms_chat.civix.php';
// phpcs:enable

use BlackBrickSoftware\CiviCRMSmsChat\Service;
use BlackBrickSoftware\CiviCRMSmsChat\Subscriber;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Implements hook_civicrm_container().
 *
 * Each feature is a single EventSubscriber class under
 * BlackBrickSoftware\CiviCRMSmsChat\Subscriber\. Toggle a feature by
 * commenting its addSubscriber line (then `cv flush`).
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_container/
 */
function sms_chat_civicrm_container(ContainerBuilder $container): void {
  foreach ([
    Service\Log::class,
    Service\Config::class,
    Service\RecipientGuard::class,
    Service\Sender::class,
  ] as $class) {
    $container->autowire($class)->setPublic(TRUE);
  }

  $config = new Reference(Service\Config::class);
  $log = new Reference(Service\Log::class);
  $container->findDefinition('dispatcher')
    // Comment any line to disable the feature.
    ->addMethodCall('addSubscriber', [new Definition(Subscriber\ChatTabSubscriber::class)])                               // SMS Chat tab on contact records
    ->addMethodCall('addSubscriber', [new Definition(Subscriber\InboundLineTaggerSubscriber::class, [$config, $log])])    // inbound SMS: line attribution (+ optional details preamble)
    ->addMethodCall('addSubscriber', [new Definition(Subscriber\SettingsFormSubscriber::class, [$config])])               // freeze env-managed fields on the settings form
    ->addMethodCall('addSubscriber', [new Definition(Subscriber\NavigationMenuSubscriber::class)])                        // Administer › System Settings › SMS Chat
    ->addMethodCall('addSubscriber', [new Definition(Subscriber\SystemCheckSubscriber::class, [$config])])                // status checks: test mode, lockdown, custom fields, bundle, allowed list
  ;
}

/**
 * Implements hook_civicrm_config().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_config/
 */
function sms_chat_civicrm_config(\CRM_Core_Config $config): void {
  _sms_chat_civix_civicrm_config($config);
}

/**
 * Implements hook_civicrm_install().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_install
 */
function sms_chat_civicrm_install(): void {
  _sms_chat_civix_civicrm_install();
}

/**
 * Implements hook_civicrm_enable().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_enable
 */
function sms_chat_civicrm_enable(): void {
  _sms_chat_civix_civicrm_enable();
}

/**
 * Implements hook_civicrm_uninstall().
 *
 * Removes the extension's settings and releases the SMS Chat custom group;
 * the group and its data are kept. Built directly rather than taken from
 * the container: CiviCRM calls this hook while the extension is inactive,
 * when its services are not registered.
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_uninstall
 */
function sms_chat_civicrm_uninstall(): void {
  (new Service\Uninstall())->run();
}
