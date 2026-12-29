<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel;

use Ork\Api\Kernel\Middleware\CredentialsInQuery;
use Ork\Api\Kernel\Middleware\ErrorBoundary;
use Ork\Api\Kernel\Middleware\RequestId;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use PHPUnit\Framework\TestCase;

final class CredentialsInQueryTest extends TestCase
{
    private function req(array $creds): Request
    {
        $r = new Request('GET', '/v2/ping', [], [], '', [], '127.0.0.1', '01ARZ3NDEKTSV4RRFFQ69G5FAV');
        $r->queryCredentials = $creds;
        return $r;
    }

    public function testPassesWhenClean(): void
    {
        $r = (new CredentialsInQuery())->handle($this->req([]), static fn () => new Response(204));
        $this->assertSame(204, $r->status);
    }

    public function testThrowsProblem(): void
    {
        try {
            (new CredentialsInQuery())->handle($this->req(['token']), static fn () => new Response(204));
            $this->fail('expected Problem');
        } catch (Problem $p) {
            $this->assertSame(400, $p->status);
            $this->assertSame('credentials_in_query', $p->errorCode);
        }
    }

    public function testThroughBoundaryGivesProblemWithRequestId(): void
    {
        $cq = new CredentialsInQuery();
        $eb = new ErrorBoundary();
        $r = (new RequestId())->handle($this->req(['key']), fn (Request $q) => $eb->handle(
            $q,
            fn (Request $q2) => $cq->handle($q2, static fn () => new Response(200))
        ));
        $this->assertSame(400, $r->status);
        $this->assertSame('01ARZ3NDEKTSV4RRFFQ69G5FAV', $r->headers['X-Request-Id']);
        $this->assertSame('credentials_in_query', json_decode($r->body, true)['code']);
    }
}
