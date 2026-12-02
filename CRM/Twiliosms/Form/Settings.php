<?php
declare(strict_types = 1);

use BlackBrickSoftware\CiviCRMTwilioSms\Service\CallbackUrls;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\Config;
use CRM_Twiliosms_ExtensionUtil as E;

/**
 * Settings form (Administer › System Settings › Twilio SMS).
 *
 * Every field is backed by settings/twiliosms.setting.php. Fields whose env
 * var (CIVICRM_TWILIOSMS_*) is set are frozen by
 * BlackBrickSoftware\CiviCRMTwilioSms\Subscriber\SettingsFormSubscriber.
 * Secrets are password inputs that are never filled in: leaving one blank
 * keeps the stored value, and a "clear" checkbox removes it.
 */
class CRM_Twiliosms_Form_Settings extends CRM_Core_Form {

  public function buildQuickForm(): void {
    $this->setTitle(E::ts('Twilio SMS Settings'));

    $config = \Civi::service(Config::class);
    $urls = \Civi::service(CallbackUrls::class);
    // Filled in by SettingsFormSubscriber when env-managed fields exist.
    $this->assign('twiliosmsOverridden', []);
    $this->assign('twiliosmsProviderName', Config::PROVIDER_NAME);
    $this->assign('twiliosmsInboundUrl', $urls->inbound());
    $this->assign('twiliosmsStatusUrl', $urls->status());
    $this->assign('twiliosmsEnvironment', $config->environment());
    $this->assign('twiliosmsLockdownActive', $config->lockdownActive());
    $this->assign('twiliosmsProvidersUrl', \CRM_Utils_System::url('civicrm/admin/sms/provider', 'reset=1'));

    $this->add('text', 'twiliosms_account_sid', E::ts('Account SID'), ['size' => 40, 'placeholder' => 'AC…', 'autocomplete' => 'off']);
    $this->add('text', 'twiliosms_api_key_sid', E::ts('API key SID'), ['size' => 40, 'placeholder' => 'SK…', 'autocomplete' => 'off']);
    $this->add('password', 'twiliosms_api_key_secret', E::ts('API key secret'), ['size' => 40, 'autocomplete' => 'new-password'] + $this->secretPlaceholder('twiliosms_api_key_secret'));
    $this->addClearCheckbox('twiliosms_api_key_secret', E::ts('Clear the stored API key secret'));
    $this->add('password', 'twiliosms_webhook_auth_token', E::ts('Webhook auth token'), ['size' => 40, 'autocomplete' => 'new-password'] + $this->secretPlaceholder('twiliosms_webhook_auth_token'));
    $this->addClearCheckbox('twiliosms_webhook_auth_token', E::ts('Clear the stored webhook auth token'));
    $this->add('password', 'twiliosms_webhook_shared_key', E::ts('Webhook SharedKey secret'), ['size' => 40, 'autocomplete' => 'new-password'] + $this->secretPlaceholder('twiliosms_webhook_shared_key'));
    $this->addClearCheckbox('twiliosms_webhook_shared_key', E::ts('Clear the stored SharedKey secret'));
    $this->add('text', 'twiliosms_webhook_base_url', E::ts('Public webhook base URL'), ['size' => 60, 'placeholder' => 'https://proxy.example.org/sms']);
    $this->add('checkbox', 'twiliosms_status_callbacks', E::ts('Track delivery status'));
    $this->add('text', 'twiliosms_allowed_recipients', E::ts('Allowed recipients'), ['size' => 60, 'placeholder' => '+15005550006, +1500555']);
    $this->add('checkbox', 'twiliosms_environment_lockdown', E::ts('Lock down sending outside Production'));
    $this->add('checkbox', 'twiliosms_test_mode', E::ts('Test mode (record, do not send)'));

    $this->addButtons([
      ['type' => 'submit', 'name' => E::ts('Save'), 'isDefault' => TRUE],
      ['type' => 'cancel', 'name' => E::ts('Cancel')],
    ]);

    $defaults = [];
    foreach (Config::SETTINGS as $name) {
      if (in_array($name, Config::BOOLEAN_SETTINGS, TRUE)) {
        // As the extension reads it, e.g. an env value of "off" is unchecked.
        $defaults[$name] = $config->boolValue($name) ? 1 : 0;
      }
      elseif (!$config->isSecret($name)) {
        $defaults[$name] = \Civi::settings()->get($name);
      }
    }
    $this->setDefaults($defaults);

    $descriptions = [];
    foreach (\Civi\Core\SettingsMetadata::getMetadata(['name' => Config::SETTINGS]) as $name => $meta) {
      $descriptions[$name] = $meta['description'] ?? '';
    }
    $this->assign('twiliosmsDescriptions', $descriptions);

    // "Clear" checkboxes render under their secret field: when the secret is
    // not supplied by the environment, or when an older value is still
    // stored in the database underneath the environment's.
    $clear = [];
    foreach (Config::SECRET_SETTINGS as $name) {
      if (!$config->isOverridden($name) || $this->storedInDatabase($name)) {
        $clear[$name] = $name . '_clear';
      }
    }
    $this->assign('twiliosmsClear', $clear);
    $this->assign('elementNames', array_values(array_filter(
      $this->getRenderableElementNames(),
      fn(string $name): bool => !str_ends_with($name, '_clear'),
    )));
    parent::buildQuickForm();
  }

  public function postProcess(): void {
    $values = $this->exportValues();
    $config = \Civi::service(Config::class);
    $settings = \Civi::settings();
    $ignored = 0;

    foreach (Config::SETTINGS as $name) {
      // Clearing writes only the database value, so it is allowed even when
      // the environment supplies the setting.
      if ($config->isSecret($name) && !empty($values[$name . '_clear'])) {
        $settings->set($name, '');
        continue;
      }
      if ($config->isOverridden($name)) {
        $ignored++;
        continue;
      }
      if ($config->isSecret($name)) {
        $value = trim((string) ($values[$name] ?? ''));
        if ($value !== '') {
          $settings->set($name, $value);
        }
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
    \CRM_Core_Session::setStatus(E::ts('Twilio SMS settings have been saved.'), E::ts('Saved'), 'success');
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

  /**
   * The "clear" checkbox for a secret. When the environment supplies the
   * secret, it removes only the copy still stored in the database.
   */
  private function addClearCheckbox(string $name, string $label): void {
    if (\Civi::service(Config::class)->isOverridden($name)) {
      $label = E::ts('Remove the older value stored in the database (the environment\'s value is used and stays)');
    }
    $this->add('checkbox', $name . '_clear', $label);
  }

  private function storedInDatabase(string $name): bool {
    $stored = \Civi::settings()->getExplicit($name);
    return is_scalar($stored) && trim((string) $stored) !== '';
  }

  /**
   * Placeholder for a secret field: says whether a value is stored, without it.
   */
  private function secretPlaceholder(string $name): array {
    $stored = (string) \Civi::settings()->get($name);
    return ['placeholder' => $stored !== '' ? E::ts('Stored; leave blank to keep') : ''];
  }

}
