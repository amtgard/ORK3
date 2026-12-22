<?php

declare(strict_types=1);

require_once DIR_ORK3 . 'waiver/WaiverHttpTransport.php';

/**
 * A scripted WaiverHttpTransport for the SmartWaiver tests. Queue responses with
 * queue(method, urlPrefix, ...); each request consumes the first queued entry
 * whose method matches and whose URL starts with the prefix. Anything else
 * throws, so an unexpected request fails the test. Never opens a socket.
 */
final class FakeWaiverTransport implements WaiverHttpTransport
{
    /** @var list<array{method:string,prefix:string,response:array}> */
    private array $queue = [];
    /** @var list<array{method:string,url:string,headers:array,body:?string}> */
    public array $requests = [];

    public function queue(string $method, string $urlPrefix, int $status, string $body, array $headers = [], ?string $error = null): self
    {
        $this->queue[] = [
            'method' => strtoupper($method),
            'prefix' => $urlPrefix,
            'response' => ['Status' => $status, 'Headers' => array_change_key_case($headers, CASE_LOWER), 'Body' => $body, 'Error' => $error],
        ];
        return $this;
    }

    public function queueFixture(string $method, string $urlPrefix, string $fixture, int $status = 200, array $headers = []): self
    {
        return $this->queue($method, $urlPrefix, $status, (string) file_get_contents(dirname(__DIR__) . '/fixtures/smartwaiver/' . $fixture), $headers);
    }

    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        $this->requests[] = ['method' => strtoupper($method), 'url' => $url, 'headers' => $headers, 'body' => $body];
        foreach ($this->queue as $i => $q) {
            if ($q['method'] === strtoupper($method) && strpos($url, $q['prefix']) === 0) {
                array_splice($this->queue, $i, 1);
                return $q['response'];
            }
        }
        throw new LogicException('Unexpected SmartWaiver request: ' . $method . ' ' . $url);
    }

    public function pending(): int
    {
        return count($this->queue);
    }
}
