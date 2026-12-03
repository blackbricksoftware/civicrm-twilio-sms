<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Webhook;

use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeConfig;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeCrypto;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\Sids;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\RequestValidator;
use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\Request;
use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\WebhookVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhookVerifierTest extends TestCase {

  private const URI = '/civicrm/sms/callback?provider=com.blackbricksoftware.twiliosms';
  private const URL = 'https://crm.example.org' . self::URI;
  private const PARAMS = ['MessageSid' => Sids::MESSAGE, 'From' => Sids::TO, 'To' => Sids::FROM, 'Body' => "It's me"];
  private const SHA256 = 'key=webhooks_sharedkey_01,algorithm=HMAC_SHA256';
  private const SHA1 = 'key=webhooks_sharedkey_01,algorithm=HMAC_SHA1';

  private function request(string $signature, string $settings = self::SHA256, bool $https = TRUE, string $host = 'crm.example.org', string $uri = self::URI): Request {
    return new Request('POST', $host, $uri, $https, 'application/x-www-form-urlencoded', http_build_query(self::PARAMS), self::PARAMS, $signature, '192.0.2.1', $settings);
  }

  private function verifier(array $settings = ['twiliosms_webhook_shared_key' => 'shared-secret']): WebhookVerifier {
    return new WebhookVerifier(new FakeConfig($settings));
  }

  private function sign(string $secret, string $url = self::URL, string $algorithm = 'HMAC_SHA256'): string {
    return RequestValidator::computeSignature($secret, $url, self::PARAMS, $algorithm);
  }

  public function testSharedKeySignature(): void {
    $verifier = $this->verifier(['twiliosms_webhook_shared_key' => 'old-secret, shared-secret']);
    $this->assertSame(WebhookVerifier::OK, $verifier->check($this->request($this->sign('shared-secret'))));
    $this->assertSame(WebhookVerifier::OK, $verifier->check($this->request($this->sign('old-secret'))), 'either secret while rotating');
    $this->assertSame(WebhookVerifier::OK, $verifier->check($this->request($this->sign('shared-secret', self::URL, 'HMAC_SHA1'), self::SHA1)));
    // TLS ended at a proxy: PHP sees http, Twilio signed https.
    $this->assertSame(WebhookVerifier::OK, $verifier->check($this->request($this->sign('shared-secret'), self::SHA256, FALSE)));
    $this->assertSame(WebhookVerifier::MISMATCH, $verifier->check($this->request($this->sign('shared-secret'), self::SHA256, TRUE, 'other.example.org')));
    $this->assertSame(WebhookVerifier::MISMATCH, $verifier->check($this->request($this->sign('wrong'))));
  }

  public function testAlgorithmIsTheOneTheHeaderNames(): void {
    $verifier = $this->verifier();
    $this->assertSame(WebhookVerifier::MISMATCH, $verifier->check($this->request($this->sign('shared-secret', self::URL, 'HMAC_SHA1'), self::SHA256)));
    $this->assertSame(WebhookVerifier::MISMATCH, $verifier->check($this->request($this->sign('shared-secret'), self::SHA1)));
    $this->assertSame(WebhookVerifier::BAD_ALGORITHM, $verifier->check($this->request('abc', 'key=k,algorithm=HMAC_MD5')));
  }

  /**
   * Without X-Twilio-Webhooks-Signature-Settings the request was not signed
   * with a SharedKey: refused, whatever secret made the signature.
   */
  #[DataProvider('secrets')]
  public function testRequestWithoutSettingsHeaderIsRefused(string $secret): void {
    $result = $this->verifier()->check($this->request($this->sign($secret, self::URL, 'HMAC_SHA1'), ''));
    $this->assertSame(WebhookVerifier::NOT_SHARED_KEY, $result);
    $this->assertStringContainsString('through a webhook Rule of the Twilio account', $result);
  }

  public static function secrets(): array {
    return [
      'the SharedKey secret' => ['shared-secret'],
      'any other secret' => ['something-else'],
    ];
  }

  public function testNoSignatureOrNoSecret(): void {
    $this->assertSame(WebhookVerifier::NO_SIGNATURE, $this->verifier()->check($this->request('')));
    $this->assertSame(WebhookVerifier::NO_SHARED_KEY, $this->verifier([])->check($this->request('abc')));
    $this->assertFalse($this->verifier([])->hasSecrets());
    $this->assertTrue($this->verifier()->hasSecrets());
  }

  public function testEncryptedSharedKey(): void {
    $verifier = $this->verifier(['twiliosms_webhook_shared_key' => FakeCrypto::token('shared-secret')]);
    $this->assertSame(WebhookVerifier::OK, $verifier->check($this->request($this->sign('shared-secret'))));
  }

  public function testUndecryptableSharedKey(): void {
    $verifier = $this->verifier(['twiliosms_webhook_shared_key' => FakeCrypto::token('shared-secret', 'old-key')]);
    $this->assertTrue($verifier->hasSecrets());
    $this->assertSame(WebhookVerifier::UNREADABLE_SHARED_KEY, $verifier->check($this->request($this->sign('shared-secret'))));
  }

  public function testJsonBodyNeedsBodyHash(): void {
    $verifier = $this->verifier();
    $body = json_encode(self::PARAMS);
    $json = fn(string $uri, string $signature) => new Request('POST', 'crm.example.org', $uri, TRUE, 'application/json', $body, self::PARAMS, $signature, '', self::SHA256);
    // Signed URL without bodySHA256: the body is not covered.
    $signature = RequestValidator::computeSignature('shared-secret', self::URL, [], 'HMAC_SHA256');
    $this->assertSame(WebhookVerifier::MISMATCH, $verifier->check($json(self::URI, $signature)));
    // With a matching bodySHA256 it is.
    $uri = self::URI . '&bodySHA256=' . hash('sha256', $body);
    $this->assertSame(WebhookVerifier::OK, $verifier->check($json($uri, RequestValidator::computeSignature('shared-secret', 'https://crm.example.org' . $uri, [], 'HMAC_SHA256'))));
  }

  public function testBehindRewritingProxy(): void {
    $verifier = $this->verifier(['twiliosms_webhook_shared_key' => 's', 'twiliosms_webhook_base_url' => 'https://proxy.example.org/hooks/sms']);
    $signature = $this->sign('s', 'https://proxy.example.org/hooks/sms?provider=com.blackbricksoftware.twiliosms');
    $this->assertSame(WebhookVerifier::OK, $verifier->check($this->request($signature, self::SHA256, FALSE, 'crm.internal')));
  }

  public function testCandidateUrls(): void {
    $verifier = $this->verifier(['twiliosms_webhook_base_url' => 'https://proxy.example.org/sms']);
    $this->assertSame([
      'https://crm.example.org' . self::URI,
      'http://crm.example.org' . self::URI,
      'https://proxy.example.org/sms?provider=com.blackbricksoftware.twiliosms',
    ], $verifier->candidateUrls($this->request('x')));
  }

}
