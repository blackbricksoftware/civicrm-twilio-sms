<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Webhook;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\ActivityRepository;
use BlackBrickSoftware\CiviCRMTwilioSms\Service\Log;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\RequestValidator;
use CRM_Twiliosms_ExtensionUtil as E;

/**
 * Handles the two webhooks Twilio calls: an incoming message, and a status
 * update for a message this provider sent. Each request's signature is
 * checked first; unsigned or mis-signed requests get 403 and change nothing.
 */
class WebhookHandler {

  public function __construct(
    private readonly WebhookVerifier $verifier,
    private readonly ActivityRepository $activities,
    private readonly Log $log,
  ) {}

  /**
   * An incoming message. $record stores it (CRM_SMS_Provider::processInbound()).
   * A status update that reached the inbound URL (no Body, a MessageStatus)
   * is handled as one. A repeat of a message already recorded (same
   * MessageSid) is acknowledged and not recorded again.
   *
   * @param \Closure(string, string, ?string): mixed $record receives From, Body and MessageSid
   */
  public function inbound(Request $request, \Closure $record): Response {
    $denied = $this->deny($request, 'inbound message');
    if ($denied !== NULL) {
      return $denied;
    }
    if ($request->param('Body') === NULL && $request->param('MessageStatus') !== NULL) {
      return $this->applyStatus($request);
    }

    $from = trim((string) $request->param('From'));
    if ($from === '') {
      return Response::badRequest('Missing From');
    }
    $sid = $this->messageSid($request);
    try {
      if ($sid !== NULL && $this->activities->inboundExists($sid)) {
        $this->log->info('inbound message {sid} is already recorded; not recording it again', ['sid' => $sid]);
        return Response::ok();
      }
      $record($from, (string) ($request->param('Body') ?? ''), $sid);
    }
    catch (\Throwable $e) {
      $this->log->error('could not record inbound message {sid}: {error}', [
        'sid' => $sid ?? '(no MessageSid)',
        'error' => $e->getMessage(),
        'exception' => $e,
      ]);
      return Response::serverError();
    }
    return Response::ok();
  }

  /**
   * A delivery-status update for an outbound message.
   */
  public function status(Request $request): Response {
    $denied = $this->deny($request, 'status callback');
    if ($denied !== NULL) {
      return $denied;
    }
    return $this->applyStatus($request);
  }

  private function applyStatus(Request $request): Response {
    $sid = $this->messageSid($request);
    $twilioStatus = strtolower(trim((string) ($request->param('MessageStatus') ?? $request->param('SmsStatus') ?? '')));
    $target = DeliveryStatus::activityStatus($twilioStatus);
    if ($sid === NULL || $target === NULL) {
      return Response::ok();
    }
    try {
      $activity = $this->activities->findDelivery($sid);
      if ($activity === NULL) {
        $this->log->debug('status "{status}" for {sid}: no SMS delivery activity records that message', ['status' => $twilioStatus, 'sid' => $sid]);
        return Response::ok();
      }
      $subject = NULL;
      $currentSubject = trim((string) $activity['subject']);
      if (DeliveryStatus::isFailure($twilioStatus) && $currentSubject === '') {
        $code = preg_replace('/\D+/', '', (string) $request->param('ErrorCode')) ?? '';
        $subject = $code !== ''
          ? E::ts('SMS %1 (Twilio error %2)', [1 => $twilioStatus, 2 => $code])
          : E::ts('SMS %1', [1 => $twilioStatus]);
      }
      elseif (!DeliveryStatus::isFailure($twilioStatus) && $this->isFailureSubject($currentSubject)) {
        // Delivered after all: drop the failure note this handler wrote.
        $subject = '';
      }
      if ($activity['status'] !== $target || $subject !== NULL) {
        $this->activities->updateDelivery($activity['id'], $target, $subject);
      }
    }
    catch (\Throwable $e) {
      $this->log->error('could not apply status "{status}" to {sid}: {error}', [
        'status' => $twilioStatus,
        'sid' => $sid,
        'error' => $e->getMessage(),
        'exception' => $e,
      ]);
      return Response::serverError();
    }
    return Response::ok();
  }

  private function deny(Request $request, string $kind): ?Response {
    $result = $this->verifier->check($request);
    if ($result === WebhookVerifier::OK) {
      return NULL;
    }
    $context = [
      'kind' => $kind,
      'ip' => $request->remoteAddress ?: 'unknown address',
      'reason' => $result,
      'settings' => $request->signatureSettings !== '' ? ' (' . RequestValidator::SETTINGS_HEADER . ': ' . $request->signatureSettings . ')' : '',
    ];
    // A missing secret or unsupported algorithm is this site's configuration
    // to fix; a missing or wrong signature is the request's problem.
    $misconfigured = in_array($result, [WebhookVerifier::NO_AUTH_TOKEN, WebhookVerifier::NO_SHARED_KEY, WebhookVerifier::BAD_ALGORITHM], TRUE);
    if ($misconfigured) {
      $this->log->error('rejected {kind} from {ip}: {reason}{settings}', $context);
    }
    else {
      $this->log->warning('rejected {kind} from {ip}: {reason}{settings}', $context);
    }
    return Response::forbidden();
  }

  /**
   * Whether $subject is a failure note written by applyStatus().
   */
  private function isFailureSubject(string $subject): bool {
    foreach (DeliveryStatus::FAILED_STATUSES as $status) {
      $note = E::ts('SMS %1', [1 => $status]);
      if ($subject === $note || str_starts_with($subject, $note . ' (')) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private function messageSid(Request $request): ?string {
    $sid = trim((string) ($request->param('MessageSid') ?? $request->param('SmsSid') ?? ''));
    return $sid === '' ? NULL : $sid;
  }

}
