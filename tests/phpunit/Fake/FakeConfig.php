<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\Config;

/**
 * Settings from an array instead of Civi::settings(); defaults as in
 * settings/twiliosms.setting.php.
 */
class FakeConfig extends Config {

  public const DEFAULTS = [
    'twiliosms_account_sid' => '',
    'twiliosms_api_key_sid' => '',
    'twiliosms_api_key_secret' => '',
    'twiliosms_webhook_shared_key' => '',
    'twiliosms_webhook_base_url' => '',
    'twiliosms_status_callbacks' => TRUE,
    'twiliosms_allowed_recipients' => '',
    'twiliosms_environment_lockdown' => TRUE,
    'twiliosms_test_mode' => FALSE,
  ];

  /**
   * @param array $values setting name => value
   * @param string[] $overridden setting names supplied by the environment
   * @param string[] $envVars names of the environment variables that are set
   */
  public function __construct(
    public array $values = [],
    public string $env = 'Production',
    public array $overridden = [],
    ?FakeCrypto $crypto = NULL,
    public array $envVars = [],
  ) {
    parent::__construct($crypto ?? new FakeCrypto());
    $this->values += self::DEFAULTS;
  }

  public function get(string $key): mixed {
    return $this->values[$key] ?? NULL;
  }

  public function defaultValue(string $key): mixed {
    return self::DEFAULTS[$key] ?? NULL;
  }

  public function isOverridden(string $key): bool {
    return in_array($key, $this->overridden, TRUE);
  }

  public function environment(): string {
    return $this->env;
  }

  public function envIsSet(string $name): bool {
    return in_array($name, $this->envVars, TRUE);
  }

}
