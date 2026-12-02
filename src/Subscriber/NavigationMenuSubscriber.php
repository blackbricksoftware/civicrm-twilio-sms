<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Subscriber;

use Civi\Core\Event\GenericHookEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Adds "Twilio SMS" under Administer › System Settings (next to SMS
 * Providers). Comment out the addSubscriber line in twiliosms.php to hide it.
 */
class NavigationMenuSubscriber implements EventSubscriberInterface {

  public static function getSubscribedEvents(): array {
    return ['hook_civicrm_navigationMenu' => 'onNavigationMenu'];
  }

  public function onNavigationMenu(GenericHookEvent $event): void {
    // The hook arg is named "params" (CRM_Utils_Hook::navigationMenu()), not "menu".
    $menu = &$event->params;
    _twiliosms_civix_insert_navigation_menu($menu, 'Administer/System Settings', [
      'label' => ts('Twilio SMS', ['domain' => 'com.blackbricksoftware.twiliosms']),
      'name' => 'twiliosms_settings',
      'url' => 'civicrm/admin/twiliosms?reset=1',
      'permission' => 'administer CiviCRM',
      'operator' => 'OR',
      'separator' => 0,
    ]);
  }

}
