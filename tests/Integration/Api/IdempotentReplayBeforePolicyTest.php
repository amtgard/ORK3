<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/Support/W09WriteFixture.php';

use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;

/**
 * CL-P3B item 2: a retry of a COMPLETED idempotent write replays its stored answer after authentication, the scope check
 * and input validation, but before the policy (IdempotencyReplay). Without it a write that deletes the resource its path
 * names (a unit merge, a delete) answers the retry 404 or 403 instead of the stored response. Claiming a key, and a
 * record in progress or with another request hash, stay after the policy.
 *
 * Fixture routes over the W-09 fixture: an idempotent DELETE of a unit under the real `unit(create)` policy whose handler
 * deletes the unit, and an idempotent create under the `key` policy. The real merge route is covered in UnitsWriteTest.
 */
final class IdempotentReplayBeforePolicyTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['org:write']];

    private W09WriteFixture $w;
    /** @var list<string> */
    private array $idemKeys = [];
    private int $runs = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W09WriteFixture($this->pdo);
        $this->useRoutes($this->routes(), [
            'FxThing' => ['type' => 'object', 'nullable' => false, 'required' => ['id', 'name'], 'additionalProperties' => false, 'properties' => [
                'id' => ['type' => 'integer', 'nullable' => false, 'visibility' => 'public'],
                'name' => ['type' => 'string', 'nullable' => false, 'visibility' => 'public'],
            ]],
        ], fn (array $h) => [
            'deleteUnit' => function (Request $r) {
                $this->runs++;
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'unit WHERE unit_id = ?')->execute([$r->params['unit_id']]);
                return Result::noContent();
            },
            'create' => function (Request $r) {
                $this->runs++;
                return Result::ok(['id' => $this->runs, 'name' => (string) $r->input['body']['name']], 'FxThing');
            },
        ][$h[1]]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach ($this->idemKeys as $k) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $k)]);
            }
        }
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function routes(): array
    {
        $base = [
            'scope' => 'org:write', 'cost' => 1, 'cache' => null, 'if_match' => false, 'max_body' => 65536, 'person_level' => false,
            'query' => ['type' => 'object', 'nullable' => false, 'properties' => []],
            'replaces' => [], 'deprecated' => false, 'sunset' => null, 'idempotency' => 'optional',
        ];
        return [
            'api_version' => '2.0.0',
            'static' => ['POST /v2/_t/replay-things' => 1],
            'dynamic' => ['DELETE' => [['#^/v2/_t/replay-units/(\d+)$#', ['unit_id'], 0]]],
            'ops' => [
                0 => ['id' => 'fxDeleteUnitIdem', 'handler' => ['Fx', 'deleteUnit'], 'policy' => ['name' => 'unit', 'id' => 'path.unit_id', 'role' => 'create'],
                    'body_types' => [], 'body' => null, 'response' => ['schema' => null, 'collection' => false],
                    'params' => ['type' => 'object', 'nullable' => false, 'properties' => ['unit_id' => ['type' => 'integer', 'nullable' => false]], 'required' => ['unit_id']],
                ] + $base,
                1 => ['id' => 'fxCreateReplay', 'handler' => ['Fx', 'create'], 'policy' => ['name' => 'key'], 'body_types' => ['application/json'],
                    'body' => ['type' => 'object', 'nullable' => false, 'properties' => ['name' => ['type' => 'string', 'nullable' => false]], 'required' => ['name'], 'additionalProperties' => false],
                    'response' => ['schema' => 'FxThing', 'collection' => false],
                    'params' => ['type' => 'object', 'nullable' => false, 'properties' => []],
                ] + $base,
            ],
        ];
    }

    private function idem(): array
    {
        $k = 'replay-' . bin2hex(random_bytes(8));
        $this->idemKeys[] = $k;
        return ['Idempotency-Key' => $k];
    }

    private function send(string $method, string $path, int $actor, array $headers, ?array $body = null): \Ork\Api\Kernel\Response
    {
        $o = ['key' => self::KEY, 'actor' => $actor, 'headers' => $headers];
        if ($body !== null) {
            $o['body'] = $body;
        }
        return $this->call($method, $path, $o);
    }

    public function testARetryOfADeleteThatRemovedItsPathResourceReplays204(): void
    {
        $u = $this->w->unit;
        $h = $this->idem();
        $first = $this->send('DELETE', "/v2/_t/replay-units/$u", $this->w->manager, $h);
        $this->assertSame(204, $first->status, (string) $first->body);
        $this->assertSame(0, $this->w->count('unit', 'unit_id = ?', [$u]));
        $retry = $this->send('DELETE', "/v2/_t/replay-units/$u", $this->w->manager, $h);
        $this->assertSame(204, $retry->status, (string) $retry->body);
        $this->assertSame('true', $this->header($retry, 'Idempotent-Replayed'));
        $this->assertSame(1, $this->runs, 'the handler ran once');
        // without the stored record the policy answers: the unit is gone
        $this->assertProblem($this->send('DELETE', "/v2/_t/replay-units/$u", $this->w->manager, $this->idem()), 404, 'not_found');
    }

    public function testAnotherActorWithTheSameKeyGetsNoReplay(): void
    {
        $u = $this->w->unit;
        $h = $this->idem();
        $this->assertSame(204, $this->send('DELETE', "/v2/_t/replay-units/$u", $this->w->manager, $h)->status);
        // the officer covers the unit (a unit officer of its members' park) but did not send this key: the policy answers
        $this->assertProblem($this->send('DELETE', "/v2/_t/replay-units/$u", $this->w->officer, $h), 404, 'not_found');
        // on a route whose policy passes, the other actor's request runs as its own
        $k = $this->idem();
        $a = $this->send('POST', '/v2/_t/replay-things', $this->w->manager, $k, ['name' => 'same']);
        $b = $this->send('POST', '/v2/_t/replay-things', $this->w->stranger, $k, ['name' => 'same']);
        $this->assertSame([200, 200], [$a->status, $b->status]);
        $this->assertSame('', $this->header($b, 'Idempotent-Replayed'));
        $this->assertSame(3, $this->runs, 'the delete and both creates ran');
    }

    public function testAPolicyRefusedCallerIsStill403(): void
    {
        $u = $this->w->unit;
        // a fresh key: no record at all
        $this->assertProblem($this->send('DELETE', "/v2/_t/replay-units/$u", $this->w->stranger, $this->idem()), 403, 'forbidden');
        // the manager's completed key, presented by the stranger: still the policy's answer, never the manager's response
        $h = $this->idem();
        $this->assertSame(200, $this->send('POST', '/v2/_t/replay-things', $this->w->manager, $h, ['name' => 'x'])->status);
        $this->assertProblem($this->send('DELETE', "/v2/_t/replay-units/$u", $this->w->stranger, $h), 403, 'forbidden');
        $this->assertSame(1, $this->w->count('unit', 'unit_id = ?', [$u]));
        $this->assertSame(1, $this->runs);
    }

    public function testAMismatchedRequestHashIsStill422(): void
    {
        $h = $this->idem();
        $this->assertSame(200, $this->send('POST', '/v2/_t/replay-things', $this->w->manager, $h, ['name' => 'first'])->status);
        $replay = $this->send('POST', '/v2/_t/replay-things', $this->w->manager, $h, ['name' => 'first']);
        $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
        $this->assertSame(['id' => 1, 'name' => 'first'], $this->json($replay)['data']);
        $this->assertProblem($this->send('POST', '/v2/_t/replay-things', $this->w->manager, $h, ['name' => 'second']), 422, 'idempotency_key_reuse');
        $this->assertSame(1, $this->runs);
    }

    public function testAMismatchedRetryOfADeletedPathIsThePolicysAnswer(): void
    {
        // a different request under a completed key is not replayed, and the policy runs first, as before
        $u = $this->w->unit;
        $h = $this->idem();
        $this->assertSame(204, $this->send('DELETE', "/v2/_t/replay-units/$u", $this->w->manager, $h)->status);
        $other = $this->w->unit("{$this->w->tag} Other");
        $this->w->grantUnit($this->w->manager, $other);
        $r = $this->send('DELETE', "/v2/_t/replay-units/$u", $this->w->manager, $h + ['X-Unused' => '1']);
        $this->assertSame(204, $r->status, 'headers are not part of the request hash: still a replay');
        $this->assertProblem($this->send('DELETE', "/v2/_t/replay-units/$other", $this->w->manager, $h), 422, 'idempotency_key_reuse');
        $this->assertSame(1, $this->w->count('unit', 'unit_id = ?', [$other]));
    }
}
