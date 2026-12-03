<?php
declare(strict_types = 1);

// phpcs:disable PSR1.Files.SideEffects
require_once 'twiliosms.civix.php';
// phpcs:enable

use BlackBrickSoftware\CiviCRMTwilioSms\Service;
use BlackBrickSoftware\CiviCRMTwilioSms\Subscriber;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio;
use BlackBrickSoftware\CiviCRMTwilioSms\Webhook;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Implements hook_civicrm_container().
 *
 * Each feature is a single EventSubscriber class under
 * BlackBrickSoftware\CiviCRMTwilioSms\Subscriber\. Toggle a feature by
 * commenting its addSubscriber line (then `cv flush`). Sending and the
 * webhooks are the SMS provider itself (com_blackbricksoftware_twiliosms.php)
 * and are not subscribers.
 *
 * CiviCRM compiles the container and caches it. This file is registered as
 * one of its resources, so that a site checking them
 * (CIVICRM_CONTAINER_CACHE=auto, the default) rebuilds it when the file
 * changes. A container cached before the file was registered, or on a site
 * that never checks, is rebuilt only by clearing CiviCRM's caches, which the
 * README says to do after every deploy.
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_container/
 */
function twiliosms_civicrm_container(ContainerBuilder $container): void {
  $container->addResource(new FileResource(__FILE__));
  foreach ([
    Service\Crypto::class,
    Service\Config::class,
    Service\SettingsStore::class,
    Service\ProviderRows::class,
    Service\StoredSecrets::class,
    Service\CredentialResolver::class,
    Service\RecipientGuard::class,
    Service\CallbackUrls::class,
    Service\MessageSender::class,
    Service\ActivityRepository::class,
    Service\ProviderLifecycle::class,
    Service\Log::class,
    Service\SystemStatus::class,
    Webhook\WebhookVerifier::class,
    Webhook\WebhookHandler::class,
  ] as $class) {
    $container->autowire($class)->setPublic(TRUE);
  }
  // No arguments: the client builds its own Guzzle instance.
  $container->register(Twilio\Client::class, Twilio\Client::class)->setPublic(TRUE);

  $config = new Reference(Service\Config::class);
  $container->findDefinition('dispatcher')
    // Comment any line to disable the feature.
    ->addMethodCall('addSubscriber', [new Definition(Subscriber\SettingsFormSubscriber::class, [$config])])                                                                          // freeze env-managed fields, mask secrets
    ->addMethodCall('addSubscriber', [new Definition(Subscriber\NavigationMenuSubscriber::class)])                                                                                   // Administer › System Settings › Twilio SMS
    ->addMethodCall('addSubscriber', [new Definition(Subscriber\SystemCheckSubscriber::class, [new Reference(Service\SystemStatus::class)])])                                        // status checks: credentials, senders, webhook SharedKey, stored secrets, lockdown
    ->addMethodCall('addSubscriber', [new Definition(Subscriber\SecretEncryptionSubscriber::class, [new Reference(Service\StoredSecrets::class)])])                                  // encrypt provider passwords, show them decrypted on the provider form, re-key (keep on once any is encrypted)
  ;
}

/**
 * Implements hook_civicrm_config().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_config/
 */
function twiliosms_civicrm_config(\CRM_Core_Config $config): void {
  _twiliosms_civix_civicrm_config($config);
}

/**
 * Implements hook_civicrm_install().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_install
 */
function twiliosms_civicrm_install(): void {
  _twiliosms_civix_civicrm_install();
}

/**
 * Implements hook_civicrm_enable().
 *
 * Reactivates the provider rows that disabling the extension deactivated.
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_enable
 */
function twiliosms_civicrm_enable(): void {
  _twiliosms_civix_civicrm_enable();
  _twiliosms_lifecycle()->resume();
}

/**
 * Implements hook_civicrm_disable().
 *
 * Deactivates this provider's active rows while its class is unavailable.
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_disable
 */
function twiliosms_civicrm_disable(): void {
  _twiliosms_lifecycle()->suspend();
}

/**
 * Implements hook_civicrm_uninstall().
 *
 * Removes the extension's settings. Provider rows are left alone.
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_uninstall
 */
function twiliosms_civicrm_uninstall(): void {
  _twiliosms_lifecycle()->removeSettings();
}

/**
 * Built directly rather than taken from the container: CiviCRM calls the
 * install, enable and uninstall hooks while the extension is inactive, when
 * its services are not registered.
 */
function _twiliosms_lifecycle(): Service\ProviderLifecycle {
  return new Service\ProviderLifecycle(new Service\ProviderRows());
}
