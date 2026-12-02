<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Service;

use BlackBrickSoftware\CiviCRMTwilioSms\Service\ApiParams;
use PHPUnit\Framework\TestCase;

final class ApiParamsTest extends TestCase {

  public function testParse(): void {
    $text = "From = +15005550006\r\nMessagingServiceSid=MG00000000000000000000000000000000\n\nnot a pair\n  Note=a=b==  \n=orphan\r";
    $this->assertSame([
      'From' => '+15005550006',
      'MessagingServiceSid' => 'MG00000000000000000000000000000000',
      'Note' => 'a=b==',
    ], ApiParams::parse($text));
  }

  public function testCaseInsensitiveLookup(): void {
    $params = ApiParams::parse("from=+15005550006\nACCOUNTSID=AC00000000000000000000000000000000");
    $this->assertSame('+15005550006', ApiParams::get($params, 'From'));
    $this->assertSame('AC00000000000000000000000000000000', ApiParams::get($params, 'AccountSid'));
    $this->assertSame('', ApiParams::get($params, 'Missing'));
  }

}
