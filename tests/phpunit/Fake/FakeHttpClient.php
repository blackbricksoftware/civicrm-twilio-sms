<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMTwilioSms\Tests\Fake;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * PSR-18 client that records requests and answers from a queue (a response,
 * or a Throwable to throw).
 */
class FakeHttpClient implements ClientInterface {

  /** @var RequestInterface[] */
  public array $requests = [];

  /** @var array<ResponseInterface|\Throwable> */
  public array $queue;

  public function __construct(ResponseInterface|\Throwable ...$queue) {
    $this->queue = $queue;
  }

  public function sendRequest(RequestInterface $request): ResponseInterface {
    $this->requests[] = $request;
    $next = array_shift($this->queue);
    if ($next instanceof \Throwable) {
      throw $next;
    }
    if ($next === NULL) {
      throw new \LogicException('No response queued');
    }
    return $next;
  }

}
