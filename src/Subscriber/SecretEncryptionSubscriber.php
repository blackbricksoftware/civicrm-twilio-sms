<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Subscriber;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\ConfigurationException;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\StoredSecrets;
use Civi\Core\Event\GenericHookEvent;
use CRM_Twiliosms_ExtensionUtil as E;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps this provider's stored passwords encrypted with CiviCRM's credential
 * key, as CiviCRM keeps the SMTP password:
 *  - hook_civicrm_pre: a plain-text Password saved on one of this provider's
 *    rows is encrypted before it is written;
 *  - hook_civicrm_buildForm: CiviCRM's SMS provider form, when shown for
 *    editing, shows the decrypted Password, so that saving the form
 *    unchanged keeps it;
 *  - hook_civicrm_cryptoRotateKey: stored secrets are re-encrypted with the
 *    current CRED key (System.rotateKey).
 *
 * The secret settings are encrypted when saved by their post_change
 * callback (StoredSecrets::onSecretSettingChange), and by the settings form.
 */
class SecretEncryptionSubscriber implements EventSubscriberInterface {

  public function __construct(private readonly StoredSecrets $secrets) {}

  public static function getSubscribedEvents(): array {
    return [
      'hook_civicrm_pre' => 'onPre',
      'hook_civicrm_buildForm' => 'onBuildForm',
      'hook_civicrm_cryptoRotateKey' => 'onCryptoRotateKey',
    ];
  }

  public function onPre(GenericHookEvent $event): void {
    if ($event->entity !== 'SmsProvider' || !is_array($event->params)) {
      return;
    }
    $id = is_numeric($event->id) ? (int) $event->id : NULL;
    $token = $this->secrets->passwordToSave((string) $event->action, $id, $event->params);
    if ($token !== NULL) {
      $event->params['password'] = $token;
    }
  }

  public function onBuildForm(GenericHookEvent $event): void {
    if ($event->formName !== 'CRM_SMS_Form_Provider') {
      return;
    }
    $form = $event->form;
    // Only when the form is shown for editing: the delete confirmation has
    // no Password field, and a submitted form keeps the values it was sent
    // (CiviCRM builds the form again to process them).
    if (!$form->elementExists('password') || $form->isSubmitted()) {
      return;
    }
    $id = (int) ($form->_defaultValues['id'] ?? 0);
    if ($id <= 0) {
      return;
    }
    try {
      $password = $this->secrets->passwordForForm($id);
    }
    catch (ConfigurationException $e) {
      // Leave the field empty (it is required), rather than show the token,
      // which saving would store as if it were the secret.
      $password = '';
      \CRM_Core_Session::setStatus(htmlspecialchars($e->getMessage(), ENT_QUOTES), E::ts('Encryption key error'), 'error');
    }
    if ($password !== NULL) {
      $form->setDefaults(['password' => $password]);
    }
  }

  public function onCryptoRotateKey(GenericHookEvent $event): void {
    if ($event->tag !== 'CRED') {
      return;
    }
    $result = $this->secrets->rekey();
    foreach ($result['overrides'] as $key) {
      $event->log->warning(sprintf('The environment\'s value of %s cannot be changed automatically.', $key));
    }
    foreach ($result['settings'] as $label) {
      $event->log->info(sprintf('Updated %s', $label));
    }
    if ($result['providers'] > 0) {
      $event->log->info(sprintf('Updated the Password of %d Twilio SMS provider(s)', $result['providers']));
    }
    foreach ($result['failed'] as $label) {
      $event->log->warning(sprintf('Could not re-key %s: it cannot be decrypted with the available keys.', $label));
    }
  }

}
