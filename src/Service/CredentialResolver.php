<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\Credentials;

/**
 * Decides which credentials a provider row sends with.
 *
 *  1. Site-wide API key (twiliosms_account_sid + twiliosms_api_key_sid +
 *     twiliosms_api_key_secret, usually from CIVICRM_TWILIOSMS_*): when all
 *     three are set they are used for every row, and the rows' own
 *     Username/Password are ignored.
 *  2. Otherwise the row's Username/Password:
 *     - Username = API key SID (SK…), Password = its secret, and the account
 *       SID from the row's AccountSid API parameter or the site setting;
 *     - Username = Account SID (AC…), Password = the account's auth token.
 *
 * Errors name the setting or field at fault, never its value.
 */
class CredentialResolver {

  private const SID_PATTERN = '/^%s[0-9a-fA-F]{32}$/';

  public function __construct(private readonly Config $config) {}

  /**
   * @throws ConfigurationException
   */
  public function resolve(ProviderRow $row): Credentials {
    $config = $this->config;
    $keySid = $config->apiKeySid();
    $secret = $config->apiKeySecret();

    if ($config->siteCredentialsComplete()) {
      $this->assertSid($config->accountSid(), 'AC', sprintf('The Account SID (%s) must be "AC" followed by 32 hexadecimal characters.', Config::ENV['twiliosms_account_sid']));
      $this->assertSid($keySid, 'SK', sprintf('The API key SID (%s) must be "SK" followed by 32 hexadecimal characters.', Config::ENV['twiliosms_api_key_sid']));
      return new Credentials($config->accountSid(), $keySid, $secret, 'the site\'s Twilio SMS settings');
    }

    if ($keySid !== '' || $secret !== '') {
      $missing = [];
      foreach (['twiliosms_account_sid' => $config->accountSid(), 'twiliosms_api_key_sid' => $keySid, 'twiliosms_api_key_secret' => $secret] as $setting => $value) {
        if ($value === '') {
          $missing[] = Config::ENV[$setting];
        }
      }
      throw new ConfigurationException(sprintf('The site\'s Twilio API key is only partly configured: %s not set.', implode(' and ', $missing) . (count($missing) > 1 ? ' are' : ' is')));
    }

    $username = $row->username;
    $password = $row->password;
    // An empty Username/Password, or a placeholder in them (CiviCRM's form
    // requires both), means no credentials at all rather than malformed ones.
    if ($password === '' || !preg_match('/^(AC|SK)/', $username)) {
      throw new ConfigurationException(sprintf(
        'No Twilio credentials: set %s, %s and %s, or enter an API key SID (SK…) and its secret as the provider\'s Username and Password.',
        Config::ENV['twiliosms_account_sid'], Config::ENV['twiliosms_api_key_sid'], Config::ENV['twiliosms_api_key_secret'],
      ));
    }

    if (str_starts_with($username, 'SK')) {
      $this->assertSid($username, 'SK', 'The provider\'s Username must be an API key SID ("SK" followed by 32 hexadecimal characters) or an Account SID ("AC" followed by 32 hexadecimal characters).');
      $accountSid = $row->param('AccountSid');
      if ($accountSid !== '') {
        $this->assertSid($accountSid, 'AC', 'The provider\'s AccountSid API parameter must be "AC" followed by 32 hexadecimal characters.');
      }
      else {
        $accountSid = $config->accountSid();
        if ($accountSid === '') {
          throw new ConfigurationException(sprintf('The provider\'s Username is an API key SID, so an account SID is needed too: add AccountSid=AC… to its API Parameters, or set %s.', Config::ENV['twiliosms_account_sid']));
        }
        $this->assertSid($accountSid, 'AC', sprintf('The Account SID (%s) must be "AC" followed by 32 hexadecimal characters.', Config::ENV['twiliosms_account_sid']));
      }
      return new Credentials($accountSid, $username, $password, 'the provider\'s Username and Password');
    }

    $this->assertSid($username, 'AC', 'The provider\'s Username must be an API key SID ("SK" followed by 32 hexadecimal characters) or an Account SID ("AC" followed by 32 hexadecimal characters).');
    return new Credentials($username, $username, $password, 'the provider\'s Username and Password');
  }

  /**
   * Whether $value is a Twilio SID with the given two-letter prefix.
   */
  public static function isSid(string $value, string $prefix): bool {
    return (bool) preg_match(sprintf(self::SID_PATTERN, $prefix), $value);
  }

  private function assertSid(string $value, string $prefix, string $message): void {
    if (!self::isSid($value, $prefix)) {
      throw new ConfigurationException($message);
    }
  }

}
