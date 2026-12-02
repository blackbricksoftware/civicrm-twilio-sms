<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

/**
 * What enabling, disabling and uninstalling the extension does to this
 * provider's civicrm_sms_provider rows.
 *
 *  - disable: rows that are active are deactivated (their provider class is
 *    unavailable while the extension is disabled), and their ids remembered;
 *  - enable: exactly those rows are reactivated; rows that were inactive
 *    before stay inactive;
 *  - uninstall: rows are left alone (delete them under Administer › System
 *    Settings › SMS Providers if they are no longer wanted); the extension's
 *    own settings are removed.
 *
 * The provider's entry in the SMS provider list is a managed option value
 * (managed/), which CiviCRM itself deactivates and removes.
 *
 * Enabling and disabling are site-wide, so rows in every domain are covered.
 * The remembered ids are written to the current domain's settings and read
 * back from every domain's, so it does not matter which domain the extension
 * is enabled from.
 */
class ProviderLifecycle {

  public const SUSPENDED_SETTING = 'twiliosms_suspended_provider_ids';

  public function __construct(private readonly ProviderRows $rows) {}

  public function suspend(): void {
    $suspended = $this->suspendedIds();
    foreach ($this->rows->allDomains(TRUE) as $id => $row) {
      $this->rows->setActive($id, FALSE);
      $suspended[] = $id;
    }
    \Civi::settings()->set(self::SUSPENDED_SETTING, array_values(array_unique($suspended)));
  }

  public function resume(): void {
    $suspended = $this->suspendedIds();
    if ($suspended === []) {
      return;
    }
    $rows = $this->rows->allDomains();
    foreach ($suspended as $id) {
      if (isset($rows[$id]) && !$rows[$id]->isActive) {
        $this->rows->setActive($id, TRUE);
      }
    }
    foreach ($this->domainIds() as $domainId) {
      \Civi::settings($domainId)->set(self::SUSPENDED_SETTING, []);
    }
  }

  public function removeSettings(): void {
    \CRM_Core_DAO::executeQuery("DELETE FROM civicrm_setting WHERE name LIKE 'twiliosms\\_%'");
  }

  /**
   * Remembered ids from every domain's settings.
   *
   * @return int[]
   */
  protected function suspendedIds(): array {
    $all = [];
    foreach ($this->domainIds() as $domainId) {
      $ids = \Civi::settings($domainId)->get(self::SUSPENDED_SETTING);
      if (is_array($ids)) {
        $all = array_merge($all, array_map('intval', $ids));
      }
    }
    return array_values(array_unique(array_filter($all)));
  }

  /**
   * @return int[]
   */
  protected function domainIds(): array {
    $ids = [];
    $dao = \CRM_Core_DAO::executeQuery('SELECT id FROM civicrm_domain ORDER BY id');
    while ($dao->fetch()) {
      $ids[] = (int) $dao->id;
    }
    return $ids ?: [(int) \CRM_Core_Config::domainID()];
  }

}
