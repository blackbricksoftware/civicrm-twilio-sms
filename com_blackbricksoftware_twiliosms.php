<?php
declare(strict_types = 1);

use BlackBrickSoftware\CiviCRMTwilioSms\Service\Log;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\MessageSender;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRow;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRows;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\SendFailure;
use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\Request;
use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\Response;
use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\WebhookHandler;

/**
 * The Twilio SMS provider, provider name com.blackbricksoftware.twiliosms.
 *
 * The class name is the provider name with dots replaced by underscores, as
 * CiviCRM expects. This class only adapts CRM_SMS_Provider's interface to the
 * services under src/.
 *
 * Failures are thrown as CRM_Core_Exception, which CiviCRM's senders
 * (Send SMS, scheduled reminders, SMS mailings) catch and report.
 */
class com_blackbricksoftware_twiliosms extends CRM_SMS_Provider {

  public const NAME = 'com.blackbricksoftware.twiliosms';

  /**
   * Offered as the API Url when adding a provider. Not used: messages always
   * go to Twilio's API.
   *
   * @var string
   */
  public $_apiURL = 'https://api.twilio.com/';

  /**
   * @var array<int, self> keyed by provider id (0: no specific row)
   */
  private static array $instances = [];

  private ProviderRow $row;

  public function __construct(?ProviderRow $row = NULL) {
    $this->row = $row ?? ProviderRow::none();
  }

  /**
   * @param array $providerParams provider_id identifies the civicrm_sms_provider row
   * @param bool $force
   *
   * @return self
   */
  public static function &singleton($providerParams = [], $force = FALSE) {
    $id = (int) ($providerParams['provider_id'] ?? 0);
    if ($force || !isset(self::$instances[$id])) {
      $row = $id > 0 ? Civi::service(ProviderRows::class)->load($id) : NULL;
      self::$instances[$id] = new self($row);
    }
    return self::$instances[$id];
  }

  /**
   * Sends one message and records the "SMS delivery" activity.
   *
   * @param string|array $recipients the recipient's phone number
   * @param array $header To, contact_id, and the other parameters CiviCRM passes
   * @param string $message
   * @param int|null $jobID
   * @param int|null $userID
   *
   * @return string the Twilio message SID (TEST-… in test mode)
   *
   * @throws CRM_Core_Exception when the message was not sent
   */
  public function send($recipients, $header, $message, $jobID = NULL, $userID = NULL) {
    $header = is_array($header) ? $header : [];
    $to = is_array($recipients) ? (string) reset($recipients) : (string) $recipients;
    if (trim($to) === '') {
      $to = (string) ($header['To'] ?? '');
    }

    try {
      $result = Civi::service(MessageSender::class)->send($this->row, $to, (string) $message);
    }
    catch (SendFailure $e) {
      $log = Civi::service(Log::class);
      // Expected outcomes are warnings: refusals by the allowed-recipients
      // list or lockdown (as on non-production copies), and recipients who
      // opted out with Twilio. Anything else needs fixing.
      $e->isExpected()
        ? $log->warning('message not sent: {error}', ['error' => $e->getMessage()])
        : $log->error('message not sent: {error}', ['error' => $e->getMessage()]);
      throw new CRM_Core_Exception($e->getMessage(), 0, [], $e);
    }
    catch (Throwable $e) {
      // CiviCRM's senders only catch CRM_Core_Exception: anything else would
      // stop a reminder run or mailing batch, or show a fatal error page.
      Civi::service(Log::class)->error('message not sent: {error}', ['error' => $e->getMessage(), 'exception' => $e]);
      throw new CRM_Core_Exception(sprintf('%s: the message was not sent: %s', $this->row->label(), $e->getMessage()), 0, [], $e);
    }

    try {
      $this->createActivity($result->sid, $message, $header + ['contact_id' => NULL], $jobID, $userID);
    }
    catch (Throwable $e) {
      // The message has gone; report the bookkeeping failure without
      // pretending the send failed.
      Civi::service(Log::class)->error('message {sid} sent, but recording its SMS delivery activity failed: {error}', [
        'sid' => $result->sid,
        'error' => $e->getMessage(),
        'exception' => $e,
      ]);
    }
    return $result->sid;
  }

  /**
   * Incoming message webhook.
   */
  public function inbound() {
    $response = Civi::service(WebhookHandler::class)->inbound(
      Request::fromGlobals(),
      fn(string $from, string $body, ?string $messageSid) => $this->processInbound($from, $body, NULL, $messageSid),
    );
    $this->respond($response);
  }

  /**
   * Delivery-status webhook (CiviCRM routes requests carrying status=… here).
   */
  public function callback() {
    $this->respond(Civi::service(WebhookHandler::class)->status(Request::fromGlobals()));
  }

  /**
   * The number this provider row sends from (its From API parameter), as a
   * list of at most one: empty when the row sends through a Messaging
   * Service or has no single From.
   *
   * @return string[]
   */
  public function fromNumbers(): array {
    $from = $this->row->from();
    return $from === NULL ? [] : [$from];
  }

  /**
   * The number a message to $to is sent from: the row's From, the same for
   * every recipient. NULL when the row sends through a Messaging Service
   * (Twilio then chooses) or has no single From.
   */
  public function fromNumberFor(string $to): ?string {
    return $this->row->from();
  }

  private function respond(Response $response): void {
    if (!headers_sent()) {
      http_response_code($response->status);
      header('Content-Type: ' . $response->contentType);
      header('Cache-Control: no-store');
    }
    echo $response->body;
    CRM_Utils_System::civiExit();
  }

}
