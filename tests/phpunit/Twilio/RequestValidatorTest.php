<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Twilio;

use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\RequestValidator;
use PHPUnit\Framework\TestCase;

final class RequestValidatorTest extends TestCase {

  private const SECRET = '12345';
  private const URL = 'https://mycompany.com/myapp.php?foo=1&bar=2';
  private const PARAMS = [
    'CallSid' => 'CA1234567890ABCDE',
    'Caller' => '+14158675309',
    'Digits' => '1234',
    'From' => '+14158675309',
    'To' => '+18005551212',
  ];

  /**
   * The example from Twilio's helper-library test suites.
   */
  public function testKnownSignature(): void {
    $this->assertSame('RSOYDt4T1cUTdK1PDd93/VVr8B8=', RequestValidator::computeSignature(self::SECRET, self::URL, self::PARAMS));
  }

  public function testParameterOrderDoesNotMatter(): void {
    $reversed = array_reverse(self::PARAMS, TRUE);
    $this->assertSame(
      RequestValidator::computeSignature(self::SECRET, self::URL, self::PARAMS),
      RequestValidator::computeSignature(self::SECRET, self::URL, $reversed),
    );
  }

  public function testValidSignatureAcceptedAndTamperingRejected(): void {
    $signature = RequestValidator::computeSignature(self::SECRET, self::URL, self::PARAMS);
    $this->assertTrue(RequestValidator::isValid($signature, [self::SECRET], [self::URL], self::PARAMS));

    $tampered = ['Digits' => '9999'] + self::PARAMS;
    $this->assertFalse(RequestValidator::isValid($signature, [self::SECRET], [self::URL], $tampered));
    $this->assertFalse(RequestValidator::isValid($signature, [self::SECRET], [self::URL . '&x=1'], self::PARAMS));
    $this->assertFalse(RequestValidator::isValid($signature, ['54321'], [self::URL], self::PARAMS));
    $this->assertFalse(RequestValidator::isValid('', [self::SECRET], [self::URL], self::PARAMS));
    $this->assertFalse(RequestValidator::isValid($signature, [], [self::URL], self::PARAMS));
    $this->assertFalse(RequestValidator::isValid($signature, [''], [self::URL], self::PARAMS));
  }

  public function testAnyOfSeveralSecretsAndUrls(): void {
    $signature = RequestValidator::computeSignature(self::SECRET, self::URL, self::PARAMS);
    $this->assertTrue(RequestValidator::isValid($signature, ['old-secret', self::SECRET], ['https://elsewhere.example/x', self::URL], self::PARAMS));
  }

  public function testDefaultPortVariants(): void {
    $withPort = 'https://mycompany.com:443/myapp.php?foo=1&bar=2';
    $signedWithPort = RequestValidator::computeSignature(self::SECRET, $withPort, self::PARAMS);
    $signedWithout = RequestValidator::computeSignature(self::SECRET, self::URL, self::PARAMS);
    $this->assertTrue(RequestValidator::isValid($signedWithPort, [self::SECRET], [self::URL], self::PARAMS));
    $this->assertTrue(RequestValidator::isValid($signedWithout, [self::SECRET], [$withPort], self::PARAMS));
    $this->assertSame(
      ['http://example.org:8080/a?b=1', 'http://example.org/a?b=1'],
      RequestValidator::portVariants('http://example.org:8080/a?b=1'),
    );
  }

  public function testRepeatedParametersSortedAndDeduplicated(): void {
    $url = 'https://example.org/hook';
    $signature = RequestValidator::computeSignature(self::SECRET, $url, ['MediaUrl' => ['b', 'a', 'b']]);
    $this->assertSame(base64_encode(hash_hmac('sha1', $url . 'MediaUrla' . 'MediaUrlb', self::SECRET, TRUE)), $signature);
  }

  public function testSha256(): void {
    $signature = RequestValidator::computeSignature('secret', self::URL, self::PARAMS, 'HMAC_SHA256');
    $expected = base64_encode(hash_hmac('sha256', self::URL . 'CallSidCA1234567890ABCDECaller+14158675309Digits1234From+14158675309To+18005551212', 'secret', TRUE));
    $this->assertSame($expected, $signature);
    $this->assertTrue(RequestValidator::isValid($signature, ['secret'], [self::URL], self::PARAMS, NULL, 'HMAC_SHA256'));
    $this->assertFalse(RequestValidator::isValid($signature, ['secret'], [self::URL], self::PARAMS, NULL, 'HMAC_SHA1'));
    $this->assertFalse(RequestValidator::isValid($signature, ['secret'], [self::URL], self::PARAMS, NULL, 'HMAC_MD5'));
  }

  public function testJsonBodyHash(): void {
    $body = '{"property": "value", "boolean": true}';
    $url = 'https://mycompany.com/myapp.php?bodySHA256=' . hash('sha256', $body);
    $signature = RequestValidator::computeSignature(self::SECRET, $url);
    $this->assertTrue(RequestValidator::isValid($signature, [self::SECRET], [$url], [], $body));
    $this->assertFalse(RequestValidator::isValid($signature, [self::SECRET], [$url], [], $body . ' '));
    $this->assertFalse(RequestValidator::isValid($signature, [self::SECRET], [$url], [], NULL));
  }

  public function testBodyNotCoveredBySignatureIsRejected(): void {
    // A URL-only signature (as Twilio makes for GET webhooks) does not cover a body.
    $url = 'https://mycompany.com/myapp.php?foo=1&bar=2';
    $signature = RequestValidator::computeSignature(self::SECRET, $url);
    $this->assertTrue(RequestValidator::isValid($signature, [self::SECRET], [$url]));
    $this->assertFalse(RequestValidator::isValid($signature, [self::SECRET], [$url], [], '{"From":"+15005550010","Body":"hi"}'));
  }

  public function testSettingsHeader(): void {
    $this->assertNull(RequestValidator::parseSettingsHeader(''));
    $this->assertNull(RequestValidator::parseSettingsHeader('  '));
    $this->assertSame(
      ['key' => 'webhooks_sharedkey_01', 'algorithm' => 'HMAC_SHA256'],
      RequestValidator::parseSettingsHeader('key=webhooks_sharedkey_01,algorithm=HMAC_SHA256'),
    );
    $this->assertSame(
      ['key' => 'k', 'algorithm' => 'HMAC_SHA1'],
      RequestValidator::parseSettingsHeader(' algorithm = hmac_sha1 , key = k'),
    );
    $this->assertSame(['key' => 'k', 'algorithm' => 'HMAC_SHA1'], RequestValidator::parseSettingsHeader('key=k'));
  }

}
