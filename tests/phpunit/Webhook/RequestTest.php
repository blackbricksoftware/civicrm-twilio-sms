<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Webhook;

use BlackBrickSoftware\CiviCRMTwilioSms\Webhook\Request;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase {

  public function testParseUrlEncodedKeepsNamesAndRepeats(): void {
    $this->assertSame([
      'Body' => "don't panic + = &",
      'a.b' => 'dot',
      'm[]' => 'x',
      'MediaUrl' => ['one', 'two', 'three'],
      'Empty' => '',
      'NoValue' => '',
    ], Request::parseUrlEncoded('Body=don%27t+panic+%2B+%3D+%26&a.b=dot&m%5B%5D=x&MediaUrl=one&MediaUrl=two&&MediaUrl=three&Empty=&NoValue'));
  }

  public function testParamAndQuery(): void {
    $request = new Request('POST', 'crm.example.org', '/civicrm/sms/callback?provider=com.blackbricksoftware.twiliosms&x=1', TRUE, 'application/x-www-form-urlencoded', '', ['MediaUrl' => ['a', 'b'], 'Body' => ''], 'sig');
    $this->assertSame('a', $request->param('MediaUrl'));
    $this->assertSame('', $request->param('Body'));
    $this->assertNull($request->param('From'));
    $this->assertSame('provider=com.blackbricksoftware.twiliosms&x=1', $request->query());
    $this->assertSame(['MediaUrl' => ['a', 'b'], 'Body' => ''], $request->signedParams());
  }

  public function testGetAndJsonSignNoParams(): void {
    $get = new Request('GET', 'h', '/x?From=%2B1', TRUE, '', '', ['From' => '+1'], 'sig');
    $json = new Request('POST', 'h', '/x', TRUE, 'application/json', '{}', ['a' => 'b'], 'sig');
    $this->assertSame([], $get->signedParams());
    $this->assertSame([], $json->signedParams());
    $this->assertSame('', (new Request('GET', 'h', '/x', TRUE, '', '', [], ''))->query());
  }

}
