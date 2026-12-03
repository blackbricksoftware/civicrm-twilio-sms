<?php
declare(strict_types = 1);

use BlackBrickSoftware\CiviCRMTwilioSms\Service\Crypto;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\Log;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRows;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\SettingsStore;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\StoredSecrets;

/**
 * Upgrade steps (info.xml <upgrader>). CiviCRM runs each upgrade_NNNN()
 * newer than the installed revision; a new install starts at the latest
 * revision and runs none.
 */
class CRM_Twiliosms_Upgrader extends CRM_Extension_Upgrader_Base {

  /**
   * 0.2.0: encrypt the secrets stored in plain text, and delete the stored
   * values of the twiliosms_webhook_auth_token setting, which this version
   * no longer has. Only the database is changed (values the environment
   * supplies are never stored there), and values already encrypted are not
   * changed, so running it again is harmless.
   */
  public function upgrade_0200(): bool {
    $secrets = self::storedSecrets();
    $secrets->deleteRetiredSettings();
    $result = $secrets->encryptStored();
    (new Log())->info('upgrade 0200: encrypted {settings} setting(s) and {providers} provider password(s)', [
      'settings' => count($result['settings']),
      'providers' => $result['providers'],
    ]);
    return TRUE;
  }

  /**
   * Built directly rather than taken from the container, which may not have
   * this version's services until caches are rebuilt after the upgrade.
   */
  private static function storedSecrets(): StoredSecrets {
    return new StoredSecrets(new Crypto(), new SettingsStore(), new ProviderRows());
  }

}
