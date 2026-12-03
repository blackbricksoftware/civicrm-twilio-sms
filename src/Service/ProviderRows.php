<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

use Civi\Api4\SmsProvider;

/**
 * Loads this provider's civicrm_sms_provider rows (current domain).
 */
class ProviderRows {

  private const FIELDS = ['id', 'name', 'title', 'username', 'password', 'api_params', 'is_active'];

  public function load(int $id): ?ProviderRow {
    $row = SmsProvider::get(FALSE)
      ->setSelect(self::FIELDS)
      ->addWhere('id', '=', $id)
      ->execute()
      ->first();
    return $row ? ProviderRow::fromArray($row) : NULL;
  }

  /**
   * This provider's rows in the current domain (or in none).
   *
   * @return ProviderRow[] keyed by id
   */
  public function all(bool $activeOnly = FALSE): array {
    return $this->fetch($activeOnly, TRUE);
  }

  /**
   * This provider's rows in every domain: enabling and disabling an extension
   * is site-wide.
   *
   * @return ProviderRow[] keyed by id
   */
  public function allDomains(bool $activeOnly = FALSE): array {
    return $this->fetch($activeOnly, FALSE);
  }

  /**
   * @return ProviderRow[] keyed by id
   */
  private function fetch(bool $activeOnly, bool $currentDomain): array {
    $get = SmsProvider::get(FALSE)
      ->setSelect(self::FIELDS)
      ->addWhere('name', '=', Config::PROVIDER_NAME)
      ->addOrderBy('id');
    if ($currentDomain) {
      $get->addClause('OR', ['domain_id', '=', \CRM_Core_Config::domainID()], ['domain_id', 'IS NULL']);
    }
    if ($activeOnly) {
      $get->addWhere('is_active', '=', TRUE);
    }
    $rows = [];
    foreach ($get->execute() as $row) {
      $rows[(int) $row['id']] = ProviderRow::fromArray($row);
    }
    return $rows;
  }

  public function setActive(int $id, bool $active): void {
    SmsProvider::update(FALSE)
      ->addWhere('id', '=', $id)
      ->addValue('is_active', $active)
      ->execute();
  }

  /**
   * The password stored on row $id (possibly encrypted) when that row uses
   * this provider; NULL when it does not.
   */
  public function storedPassword(int $id): ?string {
    $row = SmsProvider::get(FALSE)
      ->addSelect('password')
      ->addWhere('id', '=', $id)
      ->addWhere('name', '=', Config::PROVIDER_NAME)
      ->execute()
      ->first();
    return $row === NULL ? NULL : (string) ($row['password'] ?? '');
  }

  /**
   * Replaces the stored password of one of this provider's rows, with no
   * hooks: used to encrypt or re-key the value already there. Rows of other
   * providers are never changed.
   */
  public function setStoredPassword(int $id, #[\SensitiveParameter] string $password): void {
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_sms_provider SET password = %1 WHERE id = %2 AND name = %3', [
      1 => [$password, 'String'],
      2 => [$id, 'Positive'],
      3 => [Config::PROVIDER_NAME, 'String'],
    ]);
  }

}
