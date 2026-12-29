<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel;

use Ork\Api\Kernel\Middleware\RouteMatch;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Kernel\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private static function routes(): array
    {
        $int = static fn () => ['type' => 'object', 'properties' => ['player_id' => ['type' => 'integer']]];
        return [
            'api_version' => '2.0.0',
            'static' => ['GET /v2/ping' => 3, 'POST /v2/players' => 4, 'GET /v2/a.b+c' => 5],
            'dynamic' => [
                'GET' => [
                    ['#^/v2/players/(\d+)$#', ['player_id'], 12],
                    ['#^/v2/parks/([^/]+)$#', ['slug'], 13],
                    ['#^/v2/files/([^/]+)\.json$#', ['name'], 14],
                ],
                'DELETE' => [['#^/v2/players/(\d+)$#', ['player_id'], 15]],
            ],
            'ops' => [
                3 => ['id' => 'ping'], 4 => ['id' => 'createPlayer'], 5 => ['id' => 'meta'],
                12 => ['id' => 'getPlayer', 'params' => $int()],
                13 => ['id' => 'getPark', 'params' => ['type' => 'object', 'properties' => ['slug' => ['type' => 'string']]]],
                14 => ['id' => 'getFile'],
                15 => ['id' => 'deletePlayer', 'params' => $int()],
            ],
        ];
    }

    public static function hits(): array
    {
        return [
            'static' => ['GET', '/v2/ping', 'ping', []],
            'static post' => ['POST', '/v2/players', 'createPlayer', []],
            'static regex-meta chars' => ['GET', '/v2/a.b+c', 'meta', []],
            'dynamic int cast' => ['GET', '/v2/players/12', 'getPlayer', ['player_id' => 12]],
            'HEAD falls back to GET' => ['HEAD', '/v2/ping', 'ping', []],
            'HEAD dynamic' => ['HEAD', '/v2/players/7', 'getPlayer', ['player_id' => 7]],
            'max int' => ['GET', '/v2/players/4294967295', 'getPlayer', ['player_id' => 4294967295]],
            'leading zeros ok' => ['GET', '/v2/players/0007', 'getPlayer', ['player_id' => 7]],
            'string param stays string' => ['GET', '/v2/parks/12', 'getPark', ['slug' => '12']],
            'meta chars in param' => ['GET', '/v2/parks/a.b(c)', 'getPark', ['slug' => 'a.b(c)']],
            'literal dot suffix' => ['GET', '/v2/files/x.json', 'getFile', ['name' => 'x']],
            'delete' => ['DELETE', '/v2/players/9', 'deletePlayer', ['player_id' => 9]],
        ];
    }

    #[DataProvider('hits')]
    public function testMatches(string $method, string $path, string $id, array $params): void
    {
        [$op, $got] = (new Router(self::routes()))->match($method, $path);
        $this->assertSame($id, $op['id']);
        $this->assertSame($params, $got);
    }

    public function testRulesChosenByTheTypeInThePath(): void
    {
        $op = [
            'id' => 'setThing',
            'params' => ['type' => 'object', 'properties' => ['owner_type' => ['type' => 'string', 'enum' => ['park', 'event']], 'owner_id' => ['type' => 'integer']]],
            'scope' => ['by' => 'path.owner_type', 'when' => ['park' => 'org:write', 'event' => 'events:write']],
            'policy' => ['by' => 'path.owner_type', 'when' => ['park' => ['name' => 'park'], 'event' => ['name' => 'event']]],
        ];
        $router = new Router(['static' => [], 'dynamic' => ['PUT' => [['#^/v2/things/([^/]+)/(\d+)$#D', ['owner_type', 'owner_id'], 0]]], 'ops' => [$op]]);
        [$event, $params] = $router->match('PUT', '/v2/things/event/7');
        $this->assertSame(['events:write', ['name' => 'event']], [$event['scope'], $event['policy']]);
        $this->assertSame(['owner_type' => 'event', 'owner_id' => 7], $params);
        [$park] = $router->match('PUT', '/v2/things/park/7');
        $this->assertSame(['org:write', ['name' => 'park']], [$park['scope'], $park['policy']], 'the table itself is not changed by a match');
        foreach (['/v2/things/player/7', '/v2/things/Park/7', '/v2/things/when/7'] as $path) {
            try {
                $router->match('PUT', $path);
                $this->fail("$path matched");
            } catch (Problem $e) {
                $this->assertSame(404, $e->status, $path);
            }
        }
    }

    public static function notFounds(): array
    {
        return [
            'unknown' => ['GET', '/v2/nope'],
            'trailing slash' => ['GET', '/v2/ping/'],
            'trailing slash dynamic' => ['GET', '/v2/players/12/'],
            'id zero' => ['GET', '/v2/players/0'],
            'zeros only' => ['GET', '/v2/players/000'],
            'above range' => ['GET', '/v2/players/4294967296'],
            'float overflow' => ['GET', '/v2/players/99999999999999999999'],
            'eleven digits' => ['GET', '/v2/players/00000000001'],
            'negative' => ['GET', '/v2/players/-1'],
            'regex meta not wildcard' => ['GET', '/v2/aXb+c'],
            'dot is literal in json suffix' => ['GET', '/v2/files/xXjson'],
            'path over 2000 bytes' => ['GET', '/v2/parks/' . str_repeat('a', 2000)],
            'case sensitive' => ['GET', '/V2/ping'],
        ];
    }

    #[DataProvider('notFounds')]
    public function testNotFound(string $method, string $path): void
    {
        try {
            (new Router(self::routes()))->match($method, $path);
            $this->fail('expected Problem');
        } catch (Problem $p) {
            $this->assertSame(404, $p->status);
            $this->assertSame('not_found', $p->errorCode);
        }
    }

    public static function notAllowed(): array
    {
        return [
            'static' => ['POST', '/v2/ping', 'GET, HEAD'],
            'players both' => ['PUT', '/v2/players/3', 'DELETE, GET, HEAD'],
            'collection' => ['GET', '/v2/players', 'POST'],
        ];
    }

    #[DataProvider('notAllowed')]
    public function testMethodNotAllowed(string $method, string $path, string $allow): void
    {
        try {
            (new Router(self::routes()))->match($method, $path);
            $this->fail('expected Problem');
        } catch (Problem $p) {
            $this->assertSame(405, $p->status);
            $this->assertSame('method_not_allowed', $p->errorCode);
            $this->assertSame($allow, $p->headers['Allow']);
        }
    }

    public function testOutOfRangeIdIsNot405(): void
    {
        $this->expectException(Problem::class);
        try {
            (new Router(self::routes()))->match('PUT', '/v2/players/0');
        } catch (Problem $p) {
            $this->assertSame(404, $p->status);
            throw $p;
        }
    }

    public function testMiddlewareSetsRouteAndParams(): void
    {
        $req = new Request('GET', '/v2/players/5', [], [], '', [], '127.0.0.1', str_repeat('0', 26));
        $seen = null;
        $res = (new RouteMatch(self::routes()))->handle($req, function (Request $r) use (&$seen): Response {
            $seen = $r;
            return new Response(204);
        });
        $this->assertSame(204, $res->status);
        $this->assertSame('getPlayer', $req->route['id']);
        $this->assertSame(['player_id' => 5], $req->params);
    }
}
