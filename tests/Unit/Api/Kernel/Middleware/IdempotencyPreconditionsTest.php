<?php

declare(strict_types=1);

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Middleware\Idempotency;
use Ork\Api\Kernel\Middleware\Preconditions;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use PHPUnit\Framework\TestCase;

class FakeIdempotencyStore
{
    public array $rows = [];
    public array $abandoned = [];
    private int $next = 1;

    public function begin_request(int $key_id, int $actor_id, string $operation, string $idem_key, string $request_hash): array
    {
        $k = "$key_id|$actor_id|$operation|" . hash('sha256', $idem_key);
        if (!isset($this->rows[$k])) {
            $id = $this->next++;
            $this->rows[$k] = ['id' => $id, 'hash' => $request_hash, 'state' => 'in_progress', 'status' => 0, 'body' => '', 'headers' => []];
            return ['state' => 'new', 'id' => $id, 'status' => 0, 'body' => '', 'headers' => []];
        }
        $r = $this->rows[$k];
        $state = $r['hash'] !== $request_hash ? 'mismatch' : ($r['state'] === 'done' ? 'replay' : 'in_progress');
        return ['state' => $state, 'id' => $r['id'], 'status' => $r['status'], 'body' => $r['body'], 'headers' => $r['headers']];
    }

    public function complete_request(int $id, int $status, string $body, array $headers): void
    {
        foreach ($this->rows as $k => $r) {
            if ($r['id'] === $id) {
                $this->rows[$k] = array_merge($r, ['state' => 'done', 'status' => $status, 'body' => $body, 'headers' => $headers]);
            }
        }
    }

    public function abandon_request(int $id): void
    {
        $this->abandoned[] = $id;
        foreach ($this->rows as $k => $r) {
            if ($r['id'] === $id) {
                unset($this->rows[$k]);
            }
        }
    }
}

final class IdempotencyPreconditionsTest extends TestCase
{
    private function req(string $mode = 'required', array $headers = [], array $body = ['a' => 1], bool $ifMatch = false): Request
    {
        $r = new Request('POST', '/v2/things', [], $headers, '', [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
        $r->route = ['id' => 'createThing', 'idempotency' => $mode, 'if_match' => $ifMatch];
        $r->input = ['query' => [], 'body' => $body];
        $r->principal = new Principal(['api_key_id' => 5], 9, 'session', null, []);
        return $r;
    }

    private function key(string $k = 'abcdefgh1'): array
    {
        return ['idempotency-key' => $k];
    }

    private function created(): Response
    {
        return Response::json(['id' => 7], 201, ['Location' => '/v2/things/7', 'ETag' => 'W/"x"']);
    }

    public function testRequiredWithoutKeyIs400(): void
    {
        try {
            (new Preconditions())->handle($this->req(), fn () => new Response(200));
            $this->fail('expected problem');
        } catch (Problem $p) {
            $this->assertSame(400, $p->status);
            $this->assertSame('idempotency_key_required', $p->errorCode);
        }
    }

    public function testOptionalWithoutKeyPasses(): void
    {
        $r = (new Preconditions())->handle($this->req('optional'), fn () => new Response(204));
        $this->assertSame(204, $r->status);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badKeys')]
    public function testMalformedKey(string $key): void
    {
        $this->expectException(Problem::class);
        (new Preconditions())->handle($this->req('optional', $this->key($key)), fn () => new Response(200));
    }

    public static function badKeys(): array
    {
        return [['short'], [str_repeat('a', 129)], ["has space1"], ["tab\tchars12"], ["caf\xc3\xa9-key-1"]];
    }

    public function testKeyLengthBoundsAccepted(): void
    {
        $this->assertTrue(Preconditions::validKey(str_repeat('a', 8)));
        $this->assertTrue(Preconditions::validKey(str_repeat('~', 128)));
        $this->assertFalse(Preconditions::validKey(str_repeat('a', 7)));
        $this->assertFalse(Preconditions::validKey("abcdefgh\n"));
    }

    public function testIfMatchMissingIs428(): void
    {
        try {
            (new Preconditions())->handle($this->req('none', [], [], true), fn () => new Response(200));
            $this->fail('expected problem');
        } catch (Problem $p) {
            $this->assertSame(428, $p->status);
            $this->assertSame('precondition_required', $p->errorCode);
        }
        $ok = (new Preconditions())->handle($this->req('none', ['if-match' => '"a"'], [], true), fn () => new Response(200));
        $this->assertSame(200, $ok->status);
    }

    public function testEtagMatches(): void
    {
        $this->assertTrue(Preconditions::etagMatches('"abc"', '"abc"'));
        $this->assertTrue(Preconditions::etagMatches('"x", "abc"', '"abc"'));
        $this->assertTrue(Preconditions::etagMatches('*', '"abc"'));
        $this->assertFalse(Preconditions::etagMatches('"abd"', '"abc"'));
        $this->assertFalse(Preconditions::etagMatches(null, '"abc"'));
        $this->assertFalse(Preconditions::etagMatches('W/"abc"', '"abc"'));
        $this->assertFalse(Preconditions::etagMatches('"abc"', 'W/"abc"'));
        $this->assertTrue(Preconditions::etagMatches('W/"abc"', 'W/"abc"', true));
        $this->assertFalse(Preconditions::etagMatches('abc', '"abc"'));
    }

    public function testReplayRunsHandlerOnceAndKeepsLocationAndEtag(): void
    {
        $store = new FakeIdempotencyStore();
        $mw = new Idempotency($store);
        $calls = 0;
        $next = function () use (&$calls) {
            $calls++;
            return $this->created();
        };
        $first = $mw->handle($this->req('required', $this->key()), $next);
        $second = $mw->handle($this->req('required', $this->key()), $next);
        $this->assertSame(1, $calls);
        $this->assertSame(201, $second->status);
        $this->assertSame($first->body, $second->body);
        $this->assertSame('/v2/things/7', $second->headers['Location']);
        $this->assertSame('W/"x"', $second->headers['ETag']);
        $this->assertSame('true', $second->headers['Idempotent-Replayed']);
        $this->assertArrayNotHasKey('Idempotent-Replayed', $first->headers);
    }

    public function testBodyKeyOrderDoesNotChangeHash(): void
    {
        $store = new FakeIdempotencyStore();
        $mw = new Idempotency($store);
        $calls = 0;
        $next = function () use (&$calls) {
            $calls++;
            return $this->created();
        };
        $mw->handle($this->req('required', $this->key(), ['a' => 1, 'n' => ['y' => 1, 'x' => [3, 1]]]), $next);
        $r = $mw->handle($this->req('required', $this->key(), ['n' => ['x' => [3, 1], 'y' => 1], 'a' => 1]), $next);
        $this->assertSame(1, $calls);
        $this->assertSame('true', $r->headers['Idempotent-Replayed']);
    }

    public function testDifferentBodyIs422Reuse(): void
    {
        $mw = new Idempotency(new FakeIdempotencyStore());
        $next = fn () => $this->created();
        $mw->handle($this->req('required', $this->key(), ['a' => 1]), $next);
        try {
            $mw->handle($this->req('required', $this->key(), ['a' => 2]), $next);
            $this->fail('expected problem');
        } catch (Problem $p) {
            $this->assertSame(422, $p->status);
            $this->assertSame('idempotency_key_reuse', $p->errorCode);
        }
    }

    public function testInProgressIs409WithRetryAfter(): void
    {
        $store = new FakeIdempotencyStore();
        $mw = new Idempotency($store);
        $inner = null;
        $next = function () use (&$inner, $mw) {
            try {
                $mw->handle($this->req('required', $this->key()), fn () => new Response(200));
            } catch (Problem $p) {
                $inner = $p;
            }
            return $this->created();
        };
        $mw->handle($this->req('required', $this->key()), $next);
        $this->assertNotNull($inner);
        $this->assertSame(409, $inner->status);
        $this->assertSame('idempotency_in_progress', $inner->errorCode);
        $this->assertSame('1', $inner->headers['Retry-After']);
    }

    public function testARetryAfterAnUnexpectedFailureIsRefusedNotRunAgain(): void
    {
        $store = new FakeIdempotencyStore();
        $mw = new Idempotency($store);
        $calls = 0;
        try {
            $mw->handle($this->req('required', $this->key()), function () use (&$calls) {
                $calls++;
                throw new \RuntimeException('boom');
            });
            $this->fail('expected exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        // the write may have gone through before the failure
        $r = $mw->handle($this->req('required', $this->key()), function () use (&$calls) {
            $calls++;
            return $this->created();
        });
        $this->assertSame(1, $calls);
        $this->assertSame(409, $r->status);
        $this->assertSame('idempotency_outcome_unknown', json_decode((string) $r->body, true)['code']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unstoredStatuses')]
    public function testUnstoredStatusesAbandon(int $status): void
    {
        $store = new FakeIdempotencyStore();
        $mw = new Idempotency($store);
        $mw->handle($this->req('required', $this->key()), fn () => new Response($status));
        $this->assertSame([], $store->rows);
        $this->assertCount(1, $store->abandoned);
    }

    public static function unstoredStatuses(): array
    {
        return [[503], [429], [404]];
    }

    public function testStoredProblemsReplayAsProblem(): void
    {
        $store = new FakeIdempotencyStore();
        $mw = new Idempotency($store);
        $calls = 0;
        $next = function () use (&$calls) {
            $calls++;
            throw new Problem(409, 'conflict', 'Conflict', 'Already exists');
        };
        try {
            $mw->handle($this->req('required', $this->key()), $next);
            $this->fail('expected problem');
        } catch (Problem $p) {
            $this->assertSame(409, $p->status);
        }
        $r = $mw->handle($this->req('required', $this->key()), $next);
        $this->assertSame(1, $calls);
        $this->assertSame(409, $r->status);
        $this->assertSame('application/problem+json', $r->headers['Content-Type']);
        $this->assertSame('true', $r->headers['Idempotent-Replayed']);
    }

    public function testARetryAfterTheRecordCouldNotBeCompletedIsRefused(): void
    {
        $store = new class () extends FakeIdempotencyStore {
            public function begin_request(int $key_id, int $actor_id, string $operation, string $idem_key, string $request_hash): array
            {
                $r = parent::begin_request($key_id, $actor_id, $operation, $idem_key, $request_hash);
                return $r['state'] === 'in_progress' ? ['state' => 'unknown'] + $r : $r; // the lease has run out
            }

            public function complete_request(int $id, int $status, string $body, array $headers): void
            {
                throw new \RuntimeException('lost connection');
            }
        };
        $mw = new Idempotency($store);
        $calls = 0;
        $next = function () use (&$calls) {
            $calls++;
            return $this->created();
        };
        $this->assertSame(201, $mw->handle($this->req('required', $this->key()), $next)->status);
        try {
            $mw->handle($this->req('required', $this->key()), $next);
            $this->fail('ran again');
        } catch (Problem $p) {
            $this->assertSame([409, 'idempotency_outcome_unknown'], [$p->status, $p->errorCode]);
        }
        $this->assertSame(1, $calls);
    }

    public function testProblemOutsideStoredSetAbandons(): void
    {
        $store = new FakeIdempotencyStore();
        $mw = new Idempotency($store);
        try {
            $mw->handle($this->req('required', $this->key()), fn () => throw new Problem(429, 'rate_limited', 'Slow down'));
        } catch (Problem $p) {
        }
        $this->assertSame([], $store->rows);
    }

    public function testNeverStoreOperationRunsEachTime(): void
    {
        $store = new FakeIdempotencyStore();
        $mw = new Idempotency($store, ['createThing']);
        $calls = 0;
        $next = function () use (&$calls) {
            $calls++;
            return $this->created();
        };
        $mw->handle($this->req('required', $this->key()), $next);
        $mw->handle($this->req('required', $this->key()), $next);
        $this->assertSame(2, $calls);
        $this->assertSame([], $store->rows);
    }

    public function testNoneAndOptionalWithoutKeyPassThrough(): void
    {
        $store = new FakeIdempotencyStore();
        $mw = new Idempotency($store);
        $this->assertSame(200, $mw->handle($this->req('none', $this->key()), fn () => new Response(200))->status);
        $this->assertSame(200, $mw->handle($this->req('optional'), fn () => new Response(200))->status);
        $this->assertSame([], $store->rows);
    }

    public function testMultipartHashUsesRawBytes(): void
    {
        $mw = new Idempotency(new FakeIdempotencyStore());
        $mk = function (string $raw): Request {
            $r = new Request('POST', '/v2/up', [], ['content-type' => 'multipart/form-data; boundary=x'], $raw, [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
            $r->route = ['id' => 'up', 'idempotency' => 'required'];
            return $r;
        };
        $this->assertNotSame($mw->requestHash($mk('aaa')), $mw->requestHash($mk('aab')));
        $this->assertSame($mw->requestHash($mk('aaa')), $mw->requestHash($mk('aaa')));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('credentialOps')]
    public function testDefaultNeverStoreCoversCredentialOperations(string $op): void
    {
        $store = new FakeIdempotencyStore();
        $mw = new Idempotency($store);
        $calls = 0;
        $mk = function () use ($op): Request {
            $r = $this->req('required', $this->key());
            $r->route['id'] = $op;
            return $r;
        };
        $next = function () use (&$calls) {
            $calls++;
            return $this->created();
        };
        $mw->handle($mk(), $next);
        $mw->handle($mk(), $next);
        $this->assertSame(2, $calls);
        $this->assertSame([], $store->rows);
    }

    public static function credentialOps(): array
    {
        return [['createSession'], ['rotateCurrentSession']];
    }

    public function testConstructorListOnlyAdds(): void
    {
        $store = new FakeIdempotencyStore();
        $mw = new Idempotency($store, ['somethingElse']);
        $r = $this->req('required', $this->key());
        $r->route['id'] = 'createSession';
        $mw->handle($r, fn () => $this->created());
        $this->assertSame([], $store->rows);
        $this->assertContains('createSession', Idempotency::NEVER_STORE);
    }
}
