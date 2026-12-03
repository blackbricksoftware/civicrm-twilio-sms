<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Twilio;

use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\FakeHttpClient;
use BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake\Sids;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\ApiException;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\Client;
use BlackBrickSoftware\CiviCRMTwilioSms\Twilio\Credentials;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase {

  private function credentials(): Credentials {
    return new Credentials(Sids::ACCOUNT, Sids::API_KEY, 'key-secret', 'test settings');
  }

  public function testCreatesMessage(): void {
    $http = new FakeHttpClient(new Response(201, ['Content-Type' => 'application/json'], json_encode(['sid' => Sids::MESSAGE, 'status' => 'queued'])));
    $message = (new Client($http))->createMessage($this->credentials(), ['To' => Sids::TO, 'From' => Sids::FROM, 'Body' => 'Hello & bye=1']);

    $this->assertSame(Sids::MESSAGE, $message['sid']);
    $request = $http->requests[0];
    $this->assertSame('POST', $request->getMethod());
    $this->assertSame('https://api.twilio.com/2010-04-01/Accounts/' . Sids::ACCOUNT . '/Messages.json', (string) $request->getUri());
    $this->assertSame('Basic ' . base64_encode(Sids::API_KEY . ':key-secret'), $request->getHeaderLine('Authorization'));
    $this->assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
    parse_str((string) $request->getBody(), $form);
    $this->assertSame(['To' => Sids::TO, 'From' => Sids::FROM, 'Body' => 'Hello & bye=1'], $form);
  }

  public function testTwilioErrorBecomesApiException(): void {
    $http = new FakeHttpClient(new Response(400, [], json_encode([
      'code' => 21211,
      'message' => "The 'To' number is not a valid phone number.",
      'more_info' => 'https://www.twilio.com/docs/errors/21211',
      'status' => 400,
    ])));
    try {
      (new Client($http))->createMessage($this->credentials(), ['To' => 'x']);
      $this->fail('Expected ApiException');
    }
    catch (ApiException $e) {
      $this->assertSame(400, $e->httpStatus);
      $this->assertSame(21211, $e->twilioCode);
      $this->assertSame("Twilio error 21211: The 'To' number is not a valid phone number. (HTTP 400)", $e->getMessage());
      $this->assertFalse($e->isAuthenticationFailure());
      $this->assertFalse($e->isOptOut());
    }
  }

  public function testOptOut(): void {
    foreach ([21610, 30630] as $code) {
      $e = ApiException::fromResponse(400, ['code' => $code, 'message' => 'Attempt to send to unsubscribed recipient', 'status' => 400]);
      $this->assertTrue($e->isOptOut(), (string) $code);
      $this->assertSame(sprintf('Twilio error %d: Attempt to send to unsubscribed recipient (HTTP 400)', $code), $e->getMessage());
    }
    foreach ([30004, 21211, NULL] as $code) {
      $this->assertFalse(ApiException::fromResponse(400, ['code' => $code, 'message' => 'x'])->isOptOut(), (string) $code);
    }
    $this->assertFalse(ApiException::transport(new \RuntimeException('timed out'))->isOptOut());
  }

  public function testAuthenticationFailure(): void {
    $http = new FakeHttpClient(new Response(401, [], json_encode(['code' => 20003, 'message' => 'Authenticate', 'status' => 401])));
    try {
      (new Client($http))->createMessage($this->credentials(), []);
      $this->fail('Expected ApiException');
    }
    catch (ApiException $e) {
      $this->assertTrue($e->isAuthenticationFailure());
      $this->assertStringNotContainsString('key-secret', $e->getMessage());
    }
  }

  public function testNonJsonResponse(): void {
    $http = new FakeHttpClient(new Response(502, [], '<html>Bad gateway</html>'));
    $this->expectException(ApiException::class);
    $this->expectExceptionMessage('Twilio returned HTTP 502: unexpected response');
    (new Client($http))->createMessage($this->credentials(), []);
  }

  public function testSuccessWithoutSidIsAnError(): void {
    $http = new FakeHttpClient(new Response(200, [], '{}'));
    $this->expectException(ApiException::class);
    (new Client($http))->createMessage($this->credentials(), []);
  }

  public function testTransportFailure(): void {
    $http = new FakeHttpClient(new ConnectException('Connection timed out', new Request('POST', 'https://api.twilio.com/')));
    $this->expectException(ApiException::class);
    $this->expectExceptionMessage('Could not reach Twilio: Connection timed out');
    (new Client($http))->createMessage($this->credentials(), []);
  }

  public function testCredentialsDebugOutputHidesSecret(): void {
    $this->assertStringNotContainsString('key-secret', print_r($this->credentials(), TRUE));
  }

}
