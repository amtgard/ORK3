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

    /**
     * Scoped to this test's rows: `purge_expired` is global, and parallel suites on the shared database run it too, so
     * another run may already have removed the aged row (wave 3D review T-1). What is asserted is that the aged row is
     * gone and the fresh one is kept; the exact count is asserted through `purge_operation` on a unique operation, which
     * no other run can touch.
     */
    public function testPurgeExpired(): void
    {
        $a = $this->store->begin_request($this->keyId, 0, 'op', 'key-purge-01', 'h');
        $young = $this->store->begin_request($this->keyId, 0, 'op', 'key-purge-02', 'h');
        $this->ageRecord($a['id'], 30 * 3600);
        $this->assertGreaterThanOrEqual(0, $this->store->purge_expired(24));
        $this->assertSame([], $this->row('op', 'key-purge-01'), 'the aged row is gone');
        $this->assertNotSame([], $this->row('op', 'key-purge-02'), 'the fresh row is kept');
        $this->assertGreaterThan(0, $young['id']);

        $op = 'purge-' . $this->keyId;
        $old = $this->store->begin_request($this->keyId, 0, $op, 'key-purge-03', 'h');
        $this->store->begin_request($this->keyId, 0, $op, 'key-purge-04', 'h');
        $this->ageRecord($old['id'], 2 * 3600); // younger than the 24 h global purge, older than this purge's hour
        $this->assertSame(1, $this->store->purge_operation($op, 3600));
        $this->assertSame([], $this->row($op, 'key-purge-03'));
        $this->assertNotSame([], $this->row($op, 'key-purge-04'));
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

    public function testMiddlewareReplayAndRetryAfterBusyAgainstRealStore(): void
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
                throw new \Ork\Api\Kernel\Problem(503, 'busy', 'Busy');
            });
        } catch (\Ork\Api\Kernel\Problem $e) {
        }
        $this->assertSame([], $this->row('createThing', 'int-key-0001'));

        $ok = function () use (&$calls) {
            $calls++;
            return Response::json(['id' => 1], 201, ['Location' => '/v2/things/1', 'ETag' => '"v1"']);
        };
        $first = $mw->handle($mk(), $ok);
        $replay = $mw->handle($mk(), $ok);
        $this->assertSame(2, $calls); // one busy run, one successful run, replay did not run
        $this->assertSame(201, $replay->status);
        $this->assertSame($first->body, $replay->body);
        $this->assertSame('/v2/things/1', $replay->headers['Location']);
        $this->assertSame('"v1"', $replay->headers['ETag']);
        $this->assertSame('true', $replay->headers['Idempotent-Replayed']);
    }

    /** CL-IDEM: through the middleware into the real table, no stored column holds a credential or an unkeyed hash of one. */
    public function testSensitiveFieldNeverReachesTheTable(): void
    {
        $password = 'clidem-PLAINTEXT-' . bin2hex(random_bytes(4));
        $body = ['persona' => 'Sir Test', 'username' => 'clidem', 'password' => $password];
        $mw = new Idempotency($this->store);
        $mk = function () use ($body): Request {
            $r = new Request('POST', '/v2/players', [], ['idempotency-key' => 'int-clidem-01'], '', [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
            $r->route = ['id' => 'createPlayer', 'idempotency' => 'required'];
            $r->input = ['query' => [], 'body' => $body];
            $r->principal = new Principal(['api_key_id' => $this->keyId], 11, 'session', null, []);
            return $r;
        };
        // a handler that wrongly echoes the password: the row keeps status and Location, never the body
        $calls = 0;
        $leaky = function () use (&$calls, $password) {
            $calls++;
            return Response::json(['player_id' => 5, 'password' => $password], 201, ['Location' => '/v2/players/5']);
        };
        $mw->handle($mk(), $leaky);
        $replay = $mw->handle($mk(), $leaky);
        $this->assertSame(1, $calls);
        $this->assertSame(201, $replay->status);
        $this->assertSame('/v2/players/5', $replay->headers['Location']);

        global $DB;
        $DB->Clear();
        $DB->k = $this->keyId;
        $rs = $DB->DataSet('SELECT request_hash, response_body, response_headers FROM ' . DB_PREFIX . 'api_idempotency WHERE api_key_id = :k');
        $this->assertTrue($rs->Next());
        $stored = $rs->request_hash . "\n" . $rs->response_body . "\n" . $rs->response_headers;
        $this->assertStringNotContainsString($password, $stored);
        $this->assertStringNotContainsString(hash('sha256', $password), $stored);
        ksort($body);
        $unkeyed = hash('sha256', "POST\n/v2/players\n" . json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->assertNotSame($unkeyed, (string) $rs->request_hash, 'the pre-CL-IDEM unkeyed oracle no longer matches');
        $this->assertSame('', (string) $rs->response_body);
    }

    /**
     * CL-IDEM rollout: a row written before the deploy holds the old unkeyed SHA-256, which the keyed hash never
     * equals, so a retry of that key across the deploy is a 422 mismatch (never a second write). Such rows expire
     * within 24 h.
     */
    public function testRowHashedBeforeTheDeployIsAMismatch(): void
    {
        $body = ['n' => 1];
        $legacy = hash('sha256', "POST\n/v2/things\n" . json_encode($body));
        $a = $this->store->begin_request($this->keyId, 11, 'createThing', 'int-clidem-02', $legacy);
        $this->store->complete_request($a['id'], 201, '{"id":1}', []);

        $r = new Request('POST', '/v2/things', [], ['idempotency-key' => 'int-clidem-02'], '', [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
        $r->route = ['id' => 'createThing', 'idempotency' => 'required'];
        $r->input = ['query' => [], 'body' => $body];
        $r->principal = new Principal(['api_key_id' => $this->keyId], 11, 'session', null, []);
        try {
            (new Idempotency($this->store))->handle($r, fn () => $this->fail('must not run the write again'));
            $this->fail('expected 422');
        } catch (\Ork\Api\Kernel\Problem $p) {
            $this->assertSame(422, $p->status);
            $this->assertSame('idempotency_key_reuse', $p->errorCode);
        }
    }
}
