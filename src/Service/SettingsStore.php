<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * The values of settings as stored in the database, domain by domain,
 * regardless of any value the environment supplies. Config reads the
 * effective values; this class is for code that changes what is stored.
 */
class SettingsStore {

  /**
   * @return int[]
   */
  public function domainIds(): array {
    $ids = [];
    $dao = \CRM_Core_DAO::executeQuery('SELECT id FROM civicrm_domain ORDER BY id');
    while ($dao->fetch()) {
      $ids[] = (int) $dao->id;
    }
    return $ids ?: [(int) \CRM_Core_Config::domainID()];
  }

  /**
   * The value stored in the database for $domainId; NULL when none is.
   */
  public function stored(int $domainId, string $key): mixed {
    return \Civi::settings($domainId)->getExplicit($key);
  }

  public function store(int $domainId, string $key, mixed $value): void {
    \Civi::settings($domainId)->set($key, $value);
  }

  /**
   * The value the environment (CIVICRM_TWILIOSMS_*) or civicrm.settings.php
   * supplies; NULL when neither does.
   */
  public function override(string $key): mixed {
    return \Civi::settings()->getMandatory($key);
  }

  /**
   * Deletes a setting's stored values in every domain.
   */
  public function deleteEverywhere(string $key): void {
    \CRM_Core_DAO::executeQuery('DELETE FROM civicrm_setting WHERE name = %1', [1 => [$key, 'String']]);
  }

}
