<?php

declare(strict_types=1);

use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;

/**
 * R-00.2 (P2-11): assertBoundary skips its no-key case on every scope-public route, whatever the policy, and
 * treats calendar_item.view as actor-optional. Synthetic routes (link_token, calendar_item.view, public, and a
 * key control) over the real kernel; the operations are not in the built spec, so operationPath is overridden.
 */
final class ApiTestCaseBoundaryTest extends ApiTestCase
{
    private const PATHS = [
        'fxLinkToken' => '/v2/_t/by-token/abc',
        'fxCalendarItem' => '/v2/_t/items/7',
        'fxPublic' => '/v2/_t/ping',
        'fxKeyed' => '/v2/_t/keyed',
        'fxQueried' => '/v2/_t/queried',
        'fxIdempotent' => '/v2/_t/idempotent',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $op = static fn (string $id, array $over = []): array => $over + [
            'id' => $id, 'handler' => ['Fx', 'ok'], 'scope' => 'public', 'policy' => ['name' => 'public'], 'cost' => 1,
            'cache' => null, 'idempotency' => 'none', 'if_match' => false, 'max_body' => 65536, 'body_types' => [],
            'params' => ['type' => 'object', 'nullable' => false, 'properties' => []],
            'query' => ['type' => 'object', 'nullable' => false, 'properties' => []],
            'body' => null, 'response' => ['schema' => 'FxThing', 'collection' => false],
            'replaces' => [], 'deprecated' => false, 'sunset' => null,
        ];
        $str = ['type' => 'object', 'nullable' => false, 'properties' => ['token' => ['type' => 'string', 'nullable' => false]], 'required' => ['token']];
        $int = ['type' => 'object', 'nullable' => false, 'properties' => ['item_id' => ['type' => 'integer', 'nullable' => false]], 'required' => ['item_id']];
        $query = ['type' => 'object', 'nullable' => false, 'properties' => ['from' => ['type' => 'string', 'nullable' => false, 'maxLength' => 10]], 'required' => ['from']];
        $routes = [
            'api_version' => '2.0.0',
            'static' => ['GET /v2/_t/ping' => 2, 'GET /v2/_t/keyed' => 3, 'GET /v2/_t/queried' => 4, 'GET /v2/_t/idempotent' => 5],
            'dynamic' => ['GET' => [['#^/v2/_t/by-token/([^/]+)$#', ['token'], 0], ['#^/v2/_t/items/(\d+)$#', ['item_id'], 1]]],
            'ops' => [
                0 => $op('fxLinkToken', ['policy' => ['name' => 'link_token', 'token' => 'path.token'], 'params' => $str]),
                1 => $op('fxCalendarItem', ['policy' => ['name' => 'calendar_item.view', 'item' => 'path.item_id'], 'params' => $int]),
                2 => $op('fxPublic'),
                3 => $op('fxKeyed', ['scope' => 'players:read', 'policy' => ['name' => 'key'], 'person_level' => false]),
                4 => $op('fxQueried', ['scope' => 'players:read', 'policy' => ['name' => 'authenticated'], 'query' => $query]),
                5 => $op('fxIdempotent', ['scope' => 'players:read', 'policy' => ['name' => 'authenticated'], 'idempotency' => 'required']),
            ],
        ];
        $schemas = ['FxThing' => ['type' => 'object', 'nullable' => false, 'required' => ['id'], 'additionalProperties' => false, 'properties' => [
            'id' => ['type' => 'integer', 'nullable' => false, 'visibility' => 'public'],
        ]]];
        $this->useRoutes($routes, $schemas, fn () => fn (Request $r) => Result::ok(['id' => 1], 'FxThing'));
    }

    protected function operationPath(string $operationId, array $pathParams): array
    {
        return ['GET', self::PATHS[$operationId]];
    }

    public function testLinkTokenRouteWithScopePublicPassesTheBoundaryCases(): void
    {
        $this->assertBoundary('fxLinkToken', []);
        $r = $this->call('GET', self::PATHS['fxLinkToken']);
        $this->assertNotSame('key_required', $this->json($r)['code'] ?? null, 'a scope-public route needs no key');
    }

    public function testCalendarItemViewIsActorOptional(): void
    {
        $this->assertBoundary('fxCalendarItem', []);
    }

    public function testPublicRouteStillPasses(): void
    {
        $this->assertBoundary('fxPublic', []);
    }

    public function testKeyRouteStillGetsTheNoKeyCase(): void
    {
        $this->assertBoundary('fxKeyed', []);
        $this->assertProblem($this->call('GET', self::PATHS['fxKeyed']), 401, 'key_required');
    }

    /** A-3: a valid query is merged into every case, so a route with a required query parameter can use the helper. */
    public function testRequiredQueryParameterIsMergedIntoEveryCase(): void
    {
        $actorless = ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']]];
        $this->assertProblem($this->call('GET', self::PATHS['fxQueried'], $actorless), 422, 'validation_failed'); // why the helper needs it
        $this->assertBoundary('fxQueried', [], null, ['from' => '2026-01-01']);
    }

    /**
     * CL-P3A: $headers are sent with every case, so an idempotency-required route (whose missing key is a 400 before
     * the policy's actor check) can use the helper. Without them, case 3 gets idempotency_key_required.
     */
    public function testHeadersAreSentWithEveryCase(): void
    {
        $actorless = ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']]];
        $this->assertProblem($this->call('GET', self::PATHS['fxIdempotent'], $actorless), 400, 'idempotency_key_required'); // why the helper needs it
        $failed = false;
        try {
            $this->assertBoundary('fxIdempotent', []);
        } catch (\PHPUnit\Framework\AssertionFailedError) {
            $failed = true;
        }
        $this->assertTrue($failed, 'without the header the actor case is answered 400, not 401');
        $this->assertBoundary('fxIdempotent', [], null, null, ['Idempotency-Key' => 'cl-p3a-boundary-1']);
    }
}
