<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Middleware\ErrorBoundary;
use Ork\Api\Kernel\Middleware\RequestId;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use PHPUnit\Framework\TestCase;

final class ErrorBoundaryTest extends TestCase
{
    private function req(): Request
    {
        return new Request('GET', '/v2/x', [], [], '', [], '127.0.0.1', '01ARZ3NDEKTSV4RRFFQ69G5FAV');
    }

    public function testPassesThroughNormalResponse(): void
    {
        $r = (new ErrorBoundary())->handle($this->req(), static fn () => Response::json(['ok' => true]));
        $this->assertSame(200, $r->status);
    }

    public function testProblemBecomesProblemJsonNoStore(): void
    {
        $p = new Problem(429, ErrorCodes::RATE_LIMITED, 't', 'slow', [], ['Retry-After' => '5', 'Cache-Control' => 'max-age=60']);
        $r = (new ErrorBoundary())->handle($this->req(), static function () use ($p): Response {
            throw $p;
        });
        $this->assertSame(429, $r->status);
        $this->assertSame('application/problem+json', $r->headers['Content-Type']);
        $this->assertSame('no-store', $r->headers['Cache-Control']);
        $this->assertSame('5', $r->headers['Retry-After']);
        $body = json_decode($r->body, true);
        $this->assertSame('rate_limited', $body['code']);
        $this->assertSame('01ARZ3NDEKTSV4RRFFQ69G5FAV', $body['request_id']);
    }

    public function testErrorBecomesBare500WithoutLeak(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'eb');
        $prev = ini_set('error_log', $log);
        $r = (new ErrorBoundary())->handle($this->req(), static function (): Response {
            throw new \Error('secret SQL password');
        });
        ini_set('error_log', $prev === false ? '' : $prev);
        $this->assertSame(500, $r->status);
        $this->assertSame('no-store', $r->headers['Cache-Control']);
        $this->assertStringNotContainsString('secret', $r->body);
        $body = json_decode($r->body, true);
        $this->assertSame(['type', 'title', 'status', 'code', 'request_id'], array_keys($body));
        $this->assertSame('internal_error', $body['code']);
        $logged = (string) file_get_contents($log);
        unlink($log);
        $this->assertStringContainsString('secret SQL password', $logged);
        $this->assertStringContainsString('01ARZ3NDEKTSV4RRFFQ69G5FAV', $logged);
    }

    public function testRequestIdMiddlewareDecoratesProblems(): void
    {
        $prev = ini_set('error_log', '/dev/null');
        $chain = (new RequestId())->handle($this->req(), fn (Request $q) => (new ErrorBoundary())->handle($q, static function (): Response {
            throw new \RuntimeException('x');
        }));
        ini_set('error_log', $prev === false ? '' : $prev);
        $this->assertSame('01ARZ3NDEKTSV4RRFFQ69G5FAV', $chain->headers['X-Request-Id']);
        $this->assertSame(500, $chain->status);
    }
}
