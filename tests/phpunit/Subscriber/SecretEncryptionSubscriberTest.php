<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Subscriber;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRow;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\StoredSecrets;
use BlackBrickSoftware\CiviCRMTwilioSms\Subscriber\SecretEncryptionSubscriber;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeCrypto;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeProviderRows;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeSettingsStore;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\Sids;
use Civi\Core\Event\GenericHookEvent;
use Civi\Core\Event\PreEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The hooks that keep this provider's stored passwords encrypted, with
 * events shaped as CiviCRM dispatches them.
 */
final class SecretEncryptionSubscriberTest extends TestCase {

  private const PROVIDER = 'com.blackbricksoftware.twiliosms';

  private FakeSettingsStore $settings;
  private FakeProviderRows $rows;

  protected function setUp(): void {
    \CRM_Core_Session::$statuses = [];
  }

  private function subscriber(?FakeCrypto $crypto = NULL, array $stored = [1 => []], ProviderRow ...$rows): SecretEncryptionSubscriber {
    $this->settings = new FakeSettingsStore($stored);
    $this->rows = new FakeProviderRows(...$rows);
    return new SecretEncryptionSubscriber(new StoredSecrets($crypto ?? new FakeCrypto(), $this->settings, $this->rows));
  }

  private static function row(int $id, string $password): ProviderRow {
    return ProviderRow::fromArray(['id' => $id, 'title' => "Line $id", 'username' => Sids::API_KEY, 'password' => $password, 'api_params' => 'From=+15005550006', 'is_active' => 1]);
  }

  public function testSubscribedEvents(): void {
    $this->assertSame([
      'hook_civicrm_pre' => 'onPre',
      'hook_civicrm_buildForm' => 'onBuildForm',
      'hook_civicrm_cryptoRotateKey' => 'onCryptoRotateKey',
    ], SecretEncryptionSubscriber::getSubscribedEvents());
  }

  /**
   * The encrypted password replaces the plain one in the values being saved.
   */
  #[DataProvider('encryptedSaves')]
  public function testPreEncryptsThisProvidersPassword(string $action, ?int $id, array $params): void {
    $subscriber = $this->subscriber(NULL, [1 => []], self::row(3, FakeCrypto::token('old')));
    $subscriber->onPre(new PreEvent($action, 'SmsProvider', $id, $params));
    $this->assertSame(FakeCrypto::token('secret'), $params['password']);
  }

  public static function encryptedSaves(): array {
    return [
      'new row, by name' => ['create', NULL, ['name' => self::PROVIDER, 'password' => 'secret']],
      'edited row, by name' => ['edit', 3, ['name' => self::PROVIDER, 'password' => 'secret', 'id' => 3]],
      'edited row, by id' => ['edit', 3, ['password' => 'secret', 'id' => 3]],
    ];
  }

  #[DataProvider('untouchedSaves')]
  public function testPreLeavesOtherSavesAlone(string $entity, string $action, ?int $id, array $params): void {
    $subscriber = $this->subscriber(NULL, [1 => []], self::row(3, FakeCrypto::token('old')));
    $before = $params;
    $subscriber->onPre(new PreEvent($action, $entity, $id, $params));
    $this->assertSame($before, $params);
  }

  public static function untouchedSaves(): array {
    return [
      'another provider\'s row, by name' => ['SmsProvider', 'create', NULL, ['name' => 'org.example.sms', 'password' => 'secret']],
      'another provider\'s row, by id' => ['SmsProvider', 'edit', 4, ['password' => 'secret', 'id' => 4]],
      'already encrypted' => ['SmsProvider', 'edit', 3, ['name' => self::PROVIDER, 'password' => FakeCrypto::token('secret')]],
      'another entity' => ['Contact', 'create', NULL, ['name' => self::PROVIDER, 'password' => 'secret']],
      'delete' => ['SmsProvider', 'delete', 3, ['name' => self::PROVIDER, 'password' => 'secret']],
    ];
  }

  public function testBuildFormShowsTheDecryptedPassword(): void {
    $form = $this->providerForm(['id' => 3, 'password' => '']);
    $this->subscriber(NULL, [1 => []], self::row(3, FakeCrypto::token('secret')))
      ->onBuildForm(GenericHookEvent::create(['formName' => 'CRM_SMS_Form_Provider', 'form' => $form]));
    $this->assertSame([['password' => 'secret']], $form->defaultsSet);
    $this->assertSame([], \CRM_Core_Session::$statuses);
  }

  /**
   * Plain text, another provider's row, a new row or another form: the form
   * shows what it would without the extension.
   */
  #[DataProvider('formsLeftAlone')]
  public function testBuildFormLeavesOtherFormsAlone(string $formName, array $defaults): void {
    $form = $this->providerForm($defaults);
    $this->subscriber(NULL, [1 => []], self::row(3, FakeCrypto::token('secret')), self::row(5, 'plain'))
      ->onBuildForm(GenericHookEvent::create(['formName' => $formName, 'form' => $form]));
    $this->assertSame([], $form->defaultsSet);
  }

  public static function formsLeftAlone(): array {
    return [
      'plain-text password' => ['CRM_SMS_Form_Provider', ['id' => 5]],
      'another provider\'s row' => ['CRM_SMS_Form_Provider', ['id' => 4]],
      'new row' => ['CRM_SMS_Form_Provider', []],
      'another form' => ['CRM_Admin_Form_Setting_Smtp', ['id' => 3]],
    ];
  }

  /**
   * A password that cannot be decrypted is not shown as its token, which
   * saving the form would store as if it were the secret.
   */
  public function testBuildFormWithUndecryptablePassword(): void {
    $form = $this->providerForm(['id' => 3]);
    $this->subscriber(new FakeCrypto('key2', ['key2']), [1 => []], self::row(3, FakeCrypto::token('secret', 'key1')))
      ->onBuildForm(GenericHookEvent::create(['formName' => 'CRM_SMS_Form_Provider', 'form' => $form]));
    $this->assertSame([['password' => '']], $form->defaultsSet);
    $this->assertCount(1, \CRM_Core_Session::$statuses);
    $this->assertSame('error', \CRM_Core_Session::$statuses[0]['type']);
    $this->assertStringContainsString('CIVICRM_CRED_KEYS', \CRM_Core_Session::$statuses[0]['text']);
    $this->assertStringNotContainsString('secret', \CRM_Core_Session::$statuses[0]['text']);
  }

  public function testRotateKeyReEncryptsAndLogs(): void {
    $subscriber = $this->subscriber(new FakeCrypto('key2', ['key2', 'key1']),
      [1 => ['twiliosms_api_key_secret' => FakeCrypto::token('key-secret', 'key1')]],
      self::row(3, FakeCrypto::token('row-secret', 'key1')));
    $log = $this->logger();
    $subscriber->onCryptoRotateKey(GenericHookEvent::create(['tag' => 'CRED', 'log' => $log]));
    $this->assertSame(FakeCrypto::token('key-secret', 'key2'), $this->settings->stored[1]['twiliosms_api_key_secret']);
    $this->assertSame([3 => FakeCrypto::token('row-secret', 'key2')], $this->rows->passwordWrites);
    $this->assertSame([
      ['info', 'Updated twiliosms_api_key_secret'],
      ['info', 'Updated the Password of 1 Twilio SMS provider(s)'],
    ], $log->entries);
  }

  public function testRotateKeyWarnsAboutWhatItCannotChange(): void {
    $subscriber = $this->subscriber(new FakeCrypto('key2', ['key2']),
      [1 => ['twiliosms_webhook_shared_key' => FakeCrypto::token('shared', 'key1')]],
      self::row(3, FakeCrypto::token('row-secret', 'key1')));
    $log = $this->logger();
    $subscriber->onCryptoRotateKey(GenericHookEvent::create(['tag' => 'CRED', 'log' => $log]));
    $this->assertSame([
      ['warning', 'Could not re-key twiliosms_webhook_shared_key: it cannot be decrypted with the available keys.'],
      ['warning', 'Could not re-key the Password of SMS provider id 3: it cannot be decrypted with the available keys.'],
    ], $log->entries);
    $this->assertSame([], $this->settings->writes);
    $this->assertSame([], $this->rows->passwordWrites);
  }

  public function testRotateKeyIgnoresOtherTags(): void {
    $subscriber = $this->subscriber(new FakeCrypto('key2', ['key2', 'key1']),
      [1 => ['twiliosms_api_key_secret' => FakeCrypto::token('key-secret', 'key1')]],
      self::row(3, 'plain'));
    $log = $this->logger();
    $subscriber->onCryptoRotateKey(GenericHookEvent::create(['tag' => 'SIGN', 'log' => $log]));
    $this->assertSame([], $log->entries);
    $this->assertSame([], $this->settings->writes);
    $this->assertSame([], $this->rows->passwordWrites);
  }

  /**
   * The delete confirmation has no Password field, and a submitted form
   * keeps what was sent: neither shows the Password, nor reports one that
   * cannot be decrypted (after a save that replaced it, say).
   */
  #[DataProvider('formsNotShownForEditing')]
  public function testBuildFormOnlyWhenShownForEditing(bool $hasPassword, bool $submitted): void {
    $form = $this->providerForm(['id' => 3], $hasPassword, $submitted);
    $this->subscriber(new FakeCrypto('key2', ['key2']), [1 => []], self::row(3, FakeCrypto::token('secret', 'key1')))
      ->onBuildForm(GenericHookEvent::create(['formName' => 'CRM_SMS_Form_Provider', 'form' => $form]));
    $this->assertSame([], $form->defaultsSet);
    $this->assertSame([], \CRM_Core_Session::$statuses);
  }

  public static function formsNotShownForEditing(): array {
    return [
      'delete confirmation' => [FALSE, FALSE],
      'submitted' => [TRUE, TRUE],
    ];
  }

  /**
   * CiviCRM's SMS provider form, as far as the subscriber uses it. The
   * Password field exists except on the delete confirmation; a form is
   * submitted when CiviCRM builds it to process a POST.
   */
  private function providerForm(array $defaults, bool $hasPassword = TRUE, bool $submitted = FALSE): object {
    return new class($defaults, $hasPassword, $submitted) {

      /** @var array<int, array> each setDefaults() call */
      public array $defaultsSet = [];

      public function __construct(public array $_defaultValues, private readonly bool $hasPassword, private readonly bool $submitted) {}

      public function elementExists(?string $element = NULL): bool {
        return $element === 'password' && $this->hasPassword;
      }

      public function isSubmitted(): bool {
        return $this->submitted;
      }

      public function setDefaults(array $defaults): void {
        $this->defaultsSet[] = $defaults;
      }

    };
  }

  /**
   * The logger System.rotateKey passes to the hook.
   */
  private function logger(): object {
    return new class() {

      /** @var array<int, array{0: string, 1: string}> */
      public array $entries = [];

      public function info(string $message): void {
        $this->entries[] = ['info', $message];
      }

      public function warning(string $message): void {
        $this->entries[] = ['warning', $message];
      }

    };
  }

}
