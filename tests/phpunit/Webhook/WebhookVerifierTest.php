<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Webhook;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\ProviderRow;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeConfig;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeProviderRows;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\Sids;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\RequestValidator;
use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\Request;
use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\WebhookVerifier;
use PHPUnit\Framework\TestCase;

final class WebhookVerifierTest extends TestCase {

  private const URI = '/civicrm/sms/callback?provider=com.blackbricksoftware.twiliosms';
  private const PARAMS = ['MessageSid' => Sids::MESSAGE, 'From' => Sids::TO, 'To' => Sids::FROM, 'Body' => "It's me"];

  private function request(string $signature, bool $https = TRUE, string $settings = '', string $host = 'crm.example.org', string $uri = self::URI): Request {
    return new Request('POST', $host, $uri, $https, 'application/x-www-form-urlencoded', http_build_query(self::PARAMS), self::PARAMS, $signature, '192.0.2.1', $settings);
  }

  private function verifier(array $settings = [], ProviderRow ...$rows): WebhookVerifier {
    return new WebhookVerifier(new FakeConfig($settings), new FakeProviderRows(...$rows));
  }

  private function sign(string $secret, string $url, string $algorithm = 'HMAC_SHA1'): string {
    return RequestValidator::computeSignature($secret, $url, self::PARAMS, $algorithm);
  }

  public function testAuthTokenSignature(): void {
    $verifier = $this->verifier(['twiliosms_webhook_auth_token' => 'old-token, current-token']);
    $signature = $this->sign('current-token', 'https://crm.example.org' . self::URI);
    $this->assertSame(WebhookVerifier::OK, $verifier->check($this->request($signature)));
    // TLS ended at a proxy: PHP sees http, Twilio signed https.
    $this->assertSame(WebhookVerifier::OK, $verifier->check($this->request($signature, FALSE)));
    $this->assertSame(WebhookVerifier::MISMATCH, $verifier->check($this->request($signature, TRUE, '', 'other.example.org')));
    $this->assertSame(WebhookVerifier::MISMATCH, $verifier->check($this->request($this->sign('wrong', 'https://crm.example.org' . self::URI))));
  }

  public function testJsonBodyNeedsBodyHash(): void {
    $verifier = $this->verifier(['twiliosms_webhook_auth_token' => 'token']);
    $body = json_encode(self::PARAMS);
    $json = fn(string $uri, string $signature) => new Request('POST', 'crm.example.org', $uri, TRUE, 'application/json', $body, self::PARAMS, $signature);
    // Signed URL without bodySHA256: the body is not covered.
    $signature = RequestValidator::computeSignature('token', 'https://crm.example.org' . self::URI);
    $this->assertSame(WebhookVerifier::MISMATCH, $verifier->check($json(self::URI, $signature)));
    // With a matching bodySHA256 it is.
    $uri = self::URI . '&bodySHA256=' . hash('sha256', $body);
    $this->assertSame(WebhookVerifier::OK, $verifier->check($json($uri, RequestValidator::computeSignature('token', 'https://crm.example.org' . $uri))));
  }

  public function testNoSignatureOrNoSecret(): void {
    $this->assertSame(WebhookVerifier::NO_SIGNATURE, $this->verifier(['twiliosms_webhook_auth_token' => 't'])->check($this->request('')));
    $this->assertSame(WebhookVerifier::NO_AUTH_TOKEN, $this->verifier()->check($this->request('abc')));
    $this->assertSame(WebhookVerifier::NO_SHARED_KEY, $this->verifier(['twiliosms_webhook_auth_token' => 't'])->check($this->request('abc', TRUE, 'key=webhooks_sharedkey_1,algorithm=HMAC_SHA256')));
    $this->assertFalse($this->verifier()->hasSecrets());
  }

  public function testSharedKeySignature(): void {
    $verifier = $this->verifier(['twiliosms_webhook_shared_key' => 'shared-secret', 'twiliosms_webhook_auth_token' => 'auth-token']);
    $url = 'https://crm.example.org' . self::URI;
    $header = 'key=webhooks_sharedkey_1,algorithm=HMAC_SHA256';
    $this->assertSame(WebhookVerifier::OK, $verifier->check($this->request($this->sign('shared-secret', $url, 'HMAC_SHA256'), TRUE, $header)));
    // With the header, only SharedKey secrets count, with the named algorithm.
    $this->assertSame(WebhookVerifier::MISMATCH, $verifier->check($this->request($this->sign('auth-token', $url, 'HMAC_SHA256'), TRUE, $header)));
    $this->assertSame(WebhookVerifier::MISMATCH, $verifier->check($this->request($this->sign('shared-secret', $url, 'HMAC_SHA1'), TRUE, $header)));
    // Without it, only auth tokens.
    $this->assertSame(WebhookVerifier::MISMATCH, $verifier->check($this->request($this->sign('shared-secret', $url))));
    $this->assertSame(WebhookVerifier::OK, $verifier->check($this->request($this->sign('auth-token', $url))));
    $this->assertSame(WebhookVerifier::BAD_ALGORITHM, $verifier->check($this->request('abc', TRUE, 'key=k,algorithm=HMAC_MD5')));
  }

  public function testAuthTokenFromActiveAccountSidRows(): void {
    $active = ProviderRow::fromArray(['id' => 1, 'username' => Sids::ACCOUNT, 'password' => 'row-token', 'is_active' => 1]);
    $inactive = ProviderRow::fromArray(['id' => 2, 'username' => Sids::OTHER_ACCOUNT, 'password' => 'inactive-token', 'is_active' => 0]);
    $apiKey = ProviderRow::fromArray(['id' => 3, 'username' => Sids::API_KEY, 'password' => 'key-secret', 'is_active' => 1]);
    $verifier = $this->verifier([], $active, $inactive, $apiKey);
    $this->assertSame(['row-token'], $verifier->authTokens());
    $this->assertTrue($verifier->hasSecrets());
    $this->assertSame(WebhookVerifier::OK, $verifier->check($this->request($this->sign('row-token', 'https://crm.example.org' . self::URI))));
  }

  public function testBehindRewritingProxy(): void {
    $verifier = $this->verifier(['twiliosms_webhook_auth_token' => 't', 'twiliosms_webhook_base_url' => 'https://proxy.example.org/hooks/sms']);
    $signature = $this->sign('t', 'https://proxy.example.org/hooks/sms?provider=com.blackbricksoftware.twiliosms');
    $this->assertSame(WebhookVerifier::OK, $verifier->check($this->request($signature, FALSE, '', 'crm.internal')));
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
