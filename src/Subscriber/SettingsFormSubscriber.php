<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Subscriber;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\Config;
use Civi\Core\Event\GenericHookEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * For each twiliosms_* field on the settings form: if the setting is
 * env-overridden (CIVICRM_TWILIOSMS_* or $civicrm_setting), freeze the field
 * and, for secrets, mask its value, so admins can see the configuration is
 * managed elsewhere without the secret being shown.
 */
class SettingsFormSubscriber implements EventSubscriberInterface {

  private const MASK = '•••••• (set via environment) ••••••';

  public function __construct(private readonly Config $config) {}

  public static function getSubscribedEvents(): array {
    return ['hook_civicrm_buildForm' => 'onBuildForm'];
  }

  public function onBuildForm(GenericHookEvent $event): void {
    if ($event->formName !== 'CRM_Twiliosms_Form_Settings') {
      return;
    }
    $form = $event->form;
    $overridden = [];
    foreach ($form->_elements ?? [] as $element) {
      $name = (string) $element->getName();
      if (!in_array($name, Config::SETTINGS, TRUE) || !$this->config->isOverridden($name)) {
        continue;
      }
      $overridden[] = $name;
      if ($this->config->isSecret($name) && trim((string) $this->config->get($name)) !== '') {
        // Secret fields are password inputs that the form never fills in. A
        // frozen password input prints a fixed "**********" when it has a
        // value and carries no hidden copy of it, so a placeholder value is
        // enough to show that the setting is present. An env var that is set
        // but empty shows as empty.
        $element->setValue(self::MASK);
      }
      $element->freeze();
    }
    $form->assign('twiliosmsOverridden', $overridden);
  }

}
