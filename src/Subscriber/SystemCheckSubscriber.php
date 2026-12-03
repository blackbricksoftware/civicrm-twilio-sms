<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Subscriber;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\SystemStatus;
use Civi\Core\Event\GenericHookEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * System status checks (Administer › Administration Console › System Status):
 * credentials, senders, webhook verification, stored secrets, and whether
 * sending is restricted. The checks themselves are in
 * BlackBrickSoftware\CiviCRMTwilioSms\Service\SystemStatus.
 */
class SystemCheckSubscriber implements EventSubscriberInterface {

  public function __construct(private readonly SystemStatus $status) {}

  public static function getSubscribedEvents(): array {
    return ['hook_civicrm_check' => 'onCheck'];
  }

  public function onCheck(GenericHookEvent $event): void {
    $settingsUrl = \CRM_Utils_System::url('civicrm/admin/twiliosms', 'reset=1');
    $eventMessages = &$event->messages;
    foreach ($this->status->messages($settingsUrl) as $message) {
      $eventMessages[] = new \CRM_Utils_Check_Message($message->name, $message->body, $message->title, $message->level, 'fa-commenting');
    }
  }

}
