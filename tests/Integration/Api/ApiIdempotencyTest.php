<?php

declare(strict_types=1);

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Middleware\Idempotency;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use PHPUnit\Framework\TestCase;

final class ApiIdempotencyTest extends TestCase
{
    private ApiIdempotency $store;
    private int $keyId;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->store = new ApiIdempotency();
        $this->keyId = 900000000 + random_int(1, 99999999);
    }

    protected function tearDown(): void
    {
        if (isset($this->store)) {
            global $DB;
            $DB->Clear();
            $DB->key_id = $this->keyId;
            $DB->Execute('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE api_key_id = :key_id');
        }
    }

    private function row(string $op, string $key): array
    {
        global $DB;
        $DB->Clear();
        $DB->k = $this->keyId;
        $DB->op = $op;
        $DB->h = hash('sha256', $key);
        $rs = $DB->DataSet('SELECT * FROM ' . DB_PREFIX . 'api_idempotency WHERE api_key_id = :k AND operation = :op AND idem_key_hash = :h');
        return $rs->Next() ? ['state' => $rs->state, 'body' => $rs->response_body, 'headers' => $rs->response_headers] : [];
    }

    public function testLifecycle(): void
    {
        $a = $this->store->begin_request($this->keyId, 3, 'op', 'key-12345678', 'h1');
        $this->assertSame('new', $a['state']);
        $this->assertGreaterThan(0, $a['id']);

        $b = $this->store->begin_request($this->keyId, 3, 'op', 'key-12345678', 'h1');
        $this->assertSame('in_progress', $b['state']);
        $this->assertSame($a['id'], $b['id']);

        $c = $this->store->begin_request($this->keyId, 3, 'op', 'key-12345678', 'other');
        $this->assertSame('mismatch', $c['state']);

        $this->store->complete_request($a['id'], 201, '{"id":7}', ['Location' => '/v2/x/7', 'etag' => 'W/"e"', 'X-Other' => 'drop']);
        $d = $this->store->begin_request($this->keyId, 3, 'op', 'key-12345678', 'h1');
        $this->assertSame('replay', $d['state']);
        $this->assertSame(201, $d['status']);
        $this->assertSame('{"id":7}', $d['body']);
        $this->assertSame(['Location' => '/v2/x/7', 'ETag' => 'W/"e"'], $d['headers']);

        // different actor or operation is a separate record
        $this->assertSame('new', $this->store->begin_request($this->keyId, 4, 'op', 'key-12345678', 'h1')['state']);
        $this->assertSame('new', $this->store->begin_request($this->keyId, 3, 'op2', 'key-12345678', 'h1')['state']);
    }

    public function testAbandonAllowsRetry(): void
    {
        $a = $this->store->begin_request($this->keyId, 0, 'op', 'key-abcdefgh', 'h');
        $this->store->abandon_request($a['id']);
        $this->assertSame([], $this->row('op', 'key-abcdefgh'));
        $this->assertSame('new', $this->store->begin_request($this->keyId, 0, 'op', 'key-abcdefgh', 'h')['state']);
    }

    public function testOversizedBodyKeepsStatusAndHeadersOnly(): void
    {
        $a = $this->store->begin_request($this->keyId, 0, 'op', 'key-bigbody1', 'h');
        $this->store->complete_request($a['id'], 200, str_repeat('x', 65537), ['ETag' => '"e"']);
        $r = $this->store->begin_request($this->keyId, 0, 'op', 'key-bigbody1', 'h');
        $this->assertSame('replay', $r['state']);
        $this->assertSame('', $r['body']);
        $this->assertSame(['ETag' => '"e"'], $r['headers']);
    }

    public function testPurgeExpired(): void
    {
        $a = $this->store->begin_request($this->keyId, 0, 'op', 'key-purge-01', 'h');
        global $DB;
        $DB->Clear();
        $DB->id = $a['id'];
        $DB->old = date('Y-m-d H:i:s', time() - 30 * 3600);
        $DB->Execute('UPDATE ' . DB_PREFIX . 'api_idempotency SET created_at = :old WHERE api_idempotency_id = :id');
        $this->assertGreaterThanOrEqual(1, $this->store->purge_expired(24));
        $this->assertSame([], $this->row('op', 'key-purge-01'));
    }

    private function ageRecord(int $id, int $seconds): void
    {
        global $DB;
        $DB->Clear();
        $DB->id = $id;
        $DB->old = date('Y-m-d H:i:s', time() - $seconds);
        $DB->Execute('UPDATE ' . DB_PREFIX . 'api_idempotency SET created_at = :old WHERE api_idempotency_id = :id');
    }

    public function testInProgressYoungerThanLeaseStill409Path(): void
    {
        $a = $this->store->begin_request($this->keyId, 0, 'op', 'key-lease-01', 'h');
        $this->ageRecord($a['id'], 100);
        $b = $this->store->begin_request($this->keyId, 0, 'op', 'key-lease-01', 'h');
        $this->assertSame('in_progress', $b['state']);
    }

    public function testInProgressOlderThanLeaseIsReclaimedOnce(): void
    {
        $a = $this->store->begin_request($this->keyId, 0, 'op', 'key-lease-02', 'h');
        $this->ageRecord($a['id'], 130);
        $b = $this->store->begin_request($this->keyId, 0, 'op', 'key-lease-02', 'h');
        $this->assertSame('new', $b['state']);
        $this->assertSame($a['id'], $b['id']);
        // the claim refreshed the lease, so a concurrent second caller is held off
        $this->assertSame('in_progress', $this->store->begin_request($this->keyId, 0, 'op', 'key-lease-02', 'h')['state']);
    }

    public function testStaleInProgressWithDifferentHashIsStillMismatch(): void
    {
        $a = $this->store->begin_request($this->keyId, 0, 'op', 'key-lease-03', 'h');
        $this->ageRecord($a['id'], 500);
        $this->assertSame('mismatch', $this->store->begin_request($this->keyId, 0, 'op', 'key-lease-03', 'other')['state']);
    }

    public function testExpiredRecordIsReplacedOnBegin(): void
    {
        $a = $this->store->begin_request($this->keyId, 0, 'op', 'key-stale-01', 'h');
        $this->store->complete_request($a['id'], 200, '{}', []);
        global $DB;
        $DB->Clear();
        $DB->id = $a['id'];
        $DB->old = date('Y-m-d H:i:s', time() - 30 * 3600);
        $DB->Execute('UPDATE ' . DB_PREFIX . 'api_idempotency SET created_at = :old WHERE api_idempotency_id = :id');
        $this->assertSame('new', $this->store->begin_request($this->keyId, 0, 'op', 'key-stale-01', 'h')['state']);
    }

    public function testMiddlewareReplayAndExceptionRetryAgainstRealStore(): void
    {
        $mw = new Idempotency($this->store);
        $mk = function (): Request {
            $r = new Request('POST', '/v2/things', [], ['idempotency-key' => 'int-key-0001'], '', [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
            $r->route = ['id' => 'createThing', 'idempotency' => 'required'];
            $r->input = ['query' => [], 'body' => ['n' => 1]];
            $r->principal = new Principal(['api_key_id' => $this->keyId], 11, 'session', null, []);
            return $r;
        };
        // Principal::keyId() reads the key row's id; make sure the test key id is what it reports.
        $this->assertSame($this->keyId, $mk()->principal->keyId());

        $calls = 0;
        try {
            $mw->handle($mk(), function () use (&$calls) {
                $calls++;
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException $e) {
        }
        $this->assertSame([], $this->row('createThing', 'int-key-0001'));

        $ok = function () use (&$calls) {
            $calls++;
            return Response::json(['id' => 1], 201, ['Location' => '/v2/things/1', 'ETag' => '"v1"']);
        };
        $first = $mw->handle($mk(), $ok);
        $replay = $mw->handle($mk(), $ok);
        $this->assertSame(2, $calls); // one failed run, one successful run, replay did not run
        $this->assertSame(201, $replay->status);
        $this->assertSame($first->body, $replay->body);
        $this->assertSame('/v2/things/1', $replay->headers['Location']);
        $this->assertSame('"v1"', $replay->headers['ETag']);
        $this->assertSame('true', $replay->headers['Idempotent-Replayed']);
    }
}
