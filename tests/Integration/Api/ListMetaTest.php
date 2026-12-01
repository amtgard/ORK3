<?php

declare(strict_types=1);

use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;

/**
 * A-1: a list's `meta` may carry next_cursor, count and the keys its operation declares with `x-ork-list-meta`
 * (compiled to `response.meta`). Any other key is a contract bug, which DEV and TEST turn into an error so a route
 * cannot ship undocumented meta. Synthetic routes over the real kernel.
 */
final class ListMetaTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $op = static fn (string $id, array $response): array => [
            'id' => $id, 'handler' => ['Fx', $id], 'scope' => 'public', 'policy' => ['name' => 'public'], 'cost' => 1,
            'cache' => null, 'idempotency' => 'none', 'if_match' => false, 'max_body' => 65536, 'body_types' => [],
            'params' => ['type' => 'object', 'nullable' => false, 'properties' => []],
            'query' => ['type' => 'object', 'nullable' => false, 'properties' => []],
            'body' => null, 'response' => $response, 'replaces' => [], 'deprecated' => false, 'sunset' => null,
        ];
        $routes = [
            'api_version' => '2.0.0',
            'static' => ['GET /v2/_t/declared' => 0, 'GET /v2/_t/undeclared' => 1, 'GET /v2/_t/plain' => 2],
            'dynamic' => [],
            'ops' => [
                0 => $op('fxDeclared', ['schema' => 'FxThing', 'collection' => true, 'meta' => ['truncated']]),
                1 => $op('fxUndeclared', ['schema' => 'FxThing', 'collection' => true, 'meta' => ['truncated']]),
                2 => $op('fxPlain', ['schema' => 'FxThing', 'collection' => true]),
            ],
        ];
        $schemas = ['FxThing' => ['type' => 'object', 'nullable' => false, 'required' => ['id'], 'additionalProperties' => false, 'properties' => [
            'id' => ['type' => 'integer', 'nullable' => false, 'visibility' => 'public'],
        ]]];
        $items = [['id' => 1]];
        $this->useRoutes($routes, $schemas, fn (array $h) => match ($h[1]) {
            'fxDeclared' => fn (Request $r) => Result::collection($items, 'FxThing', null, null, ['count' => 1, 'truncated' => true]),
            'fxUndeclared' => fn (Request $r) => Result::collection($items, 'FxThing', null, null, ['truncated' => true, 'surprise' => 1]),
            default => fn (Request $r) => Result::collection($items, 'FxThing', null, null, ['count' => 1, 'truncated' => true]),
        });
    }

    public function testDeclaredAndBaseKeysArePublished(): void
    {
        $r = $this->call('GET', '/v2/_t/declared');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['next_cursor' => null, 'count' => 1, 'truncated' => true], $this->json($r)['meta']);
    }

    public function testAnUndeclaredKeyIsAContractBug(): void
    {
        $this->assertSame(500, $this->call('GET', '/v2/_t/undeclared')->status);
    }

    public function testARouteThatDeclaresNothingMayNotEmitExtraKeys(): void
    {
        $this->assertSame(500, $this->call('GET', '/v2/_t/plain')->status);
    }
}
