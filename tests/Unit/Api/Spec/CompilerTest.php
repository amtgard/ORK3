<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Spec;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Middleware\BodyLimits;
use Ork\Api\Kernel\Presenter;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Kernel\Router;
use Ork\Api\Kernel\Validation\SchemaValidator;
use Ork\Api\Policy\PolicyRegistry;
use Ork\Api\V2\OpenApi;
use Ork\ApiSpec\BuildError;
use Ork\ApiSpec\RouteCompiler;
use Ork\ApiSpec\SchemaCompiler;
use Ork\ApiSpec\SpecWriter;
use PHPUnit\Framework\TestCase;

foreach (['BuildError', 'Scanner', 'SchemaCompiler', 'RouteCompiler', 'NavManifest', 'SpecWriter', 'Linter'] as $class) {
    require_once dirname(__DIR__, 4) . '/tools/api-spec/src/' . $class . '.php';
}

/**
 * The spec generator compiles the attribute fixture under
 * tests/fixtures/api-spec/ into the plan 3.9 route table and the 3.13 schema
 * shape, and F-04's Router, F-05's SchemaValidator, F-06's Presenter and
 * F-10's BodyLimits accept the compiled output as it is.
 */
final class CompilerTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../..';

    /** Compiled node of every shared integer id parameter (OpenApi.php). */
    private const ID = ['type' => 'integer', 'nullable' => false, 'format' => 'int64', 'minimum' => 1, 'maximum' => 4294967295];

    /** @var array<string, string>|null */
    private static ?array $outputs = null;

    /** @return list<string> */
    public static function fixtureSources(): array
    {
        // The real document root (info, shared parameters, problem responses) plus the fixture resources.
        return [self::ROOT . '/orkservice/Api/src/V2/OpenApi.php', self::ROOT . '/tests/fixtures/api-spec'];
    }

    /** The fixtures' own navigation manifest (DOC-IA). */
    public static function fixtureNav(): string
    {
        return self::ROOT . '/tests/fixtures/api-spec/nav';
    }

    /** @return array<string, string> */
    private static function outputs(): array
    {
        if (self::$outputs === null) {
            if (!class_exists(\OpenApi\Generator::class)) {
                self::markTestSkipped('swagger-php is not installed (composer install)');
            }
            self::$outputs = SpecWriter::build(self::fixtureSources(), self::fixtureNav());
        }
        return self::$outputs;
    }

    /** Loads a generated PHP output the way the runtime does (include of a file). */
    private static function load(string $file): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'f16');
        file_put_contents($tmp, self::outputs()[$file]);
        try {
            return include $tmp;
        } finally {
            unlink($tmp);
        }
    }

    private static function routes(): array
    {
        return self::load(SpecWriter::ROUTES_FILE);
    }

    private static function schemas(): array
    {
        return self::load(SpecWriter::SCHEMAS_FILE);
    }

    private static function op(string $id): array
    {
        foreach (self::routes()['ops'] as $op) {
            if ($op['id'] === $id) {
                return $op;
            }
        }
        self::fail("no op $id");
    }

    private static function spec(): array
    {
        return json_decode(self::outputs()[SpecWriter::SPEC_FILE], true, 512, JSON_THROW_ON_ERROR);
    }

    // ------------------------------------------------------------- the 3.9 shape

    public function testRouteEntryHasExactly39Shape(): void
    {
        $this->assertSame([
            'id' => 'getFixturePlayer',
            'handler' => ['Ork\\Api\\Tests\\Fixtures\\Spec\\Resources\\FixtureResource', 'get'],
            'scope' => 'public',
            'policy' => ['name' => 'public'],
            'cost' => 1,
            'cache' => 60,
            'idempotency' => 'none',
            'if_match' => false,
            'max_body' => 65536,
            'body_types' => [],
            'params' => [
                'type' => 'object', 'nullable' => false,
                'properties' => ['player_id' => self::ID],
                'required' => ['player_id'],
            ],
            'query' => ['type' => 'object', 'nullable' => false, 'properties' => []],
            'body' => null,
            'response' => ['schema' => 'FixturePlayer', 'collection' => false],
            'replaces' => ['Player/GetPlayer'],
            'deprecated' => false,
            'sunset' => null,
        ], self::op('getFixturePlayer'));
    }

    /** The compiler's copied keywords are the validator's list minus the structural keys, not a second list. */
    public function testCopiedKeywordsAreDerivedFromTheValidatorList(): void
    {
        $copied = new \ReflectionMethod(SchemaCompiler::class, 'copied');
        $this->assertSame(
            ['enum', 'const', 'format', 'pattern', 'minimum', 'maximum', 'minLength', 'maxLength', 'minItems', 'maxItems', 'uniqueItems'],
            $copied->invoke(null)
        );
        // Every validator keyword is either copied or structural: a new keyword cannot be silently dropped.
        $structural = (new \ReflectionClass(SchemaCompiler::class))->getConstant('STRUCTURAL');
        $this->assertSame([], array_diff(SchemaValidator::SUPPORTED_KEYWORDS, $copied->invoke(null), $structural));
    }

    public function testTableLayout(): void
    {
        $r = self::routes();
        $this->assertSame(['api_version', 'static', 'dynamic', 'ops'], array_keys($r));
        $this->assertSame('2.0.0', $r['api_version']);
        $this->assertSame(['GET /v2/fixture-players', 'GET /v2/fixture-players/me'], array_keys($r['static']));
        $this->assertSame(['DELETE', 'GET', 'POST'], array_keys($r['dynamic']));
        foreach ($r['dynamic'] as $list) {
            foreach ($list as [$regex, $names, $index]) {
                $this->assertIsString($regex);
                $this->assertSame(1, preg_match('/^#\^.*\$#D$/', $regex));
                $this->assertIsArray($names);
                $this->assertArrayHasKey($index, $r['ops']);
            }
        }
        $this->assertSame(['player_id', 'note_id'], $r['dynamic']['DELETE'][0][1]);
    }

    public function testExtensionsCompile(): void
    {
        $create = self::op('createFixturePlayerNote');
        $this->assertSame('required', $create['idempotency']);
        $this->assertSame(16384, $create['max_body']);
        $this->assertSame(['application/json'], $create['body_types']);
        $this->assertSame(['any' => [['name' => 'self', 'player' => 'path.player_id'], ['name' => 'admin']]], $create['policy']);
        $this->assertSame(['schema' => 'FixtureAward', 'collection' => false], $create['response']);

        $delete = self::op('deleteFixturePlayerNote');
        $this->assertTrue($delete['if_match']);
        $this->assertTrue($delete['deprecated']);
        $this->assertSame('2027-06-01', $delete['sunset']);
        $this->assertSame('/v2/fixture-players/{player_id}', $delete['successor']);
        $this->assertArrayNotHasKey('successor', self::op('getFixturePlayer'));
        $this->assertSame(['schema' => null, 'collection' => false], $delete['response']);
        $this->assertSame('note', $delete['policy']['player']['fact']);

        $list = self::op('listFixturePlayers');
        $this->assertSame(['schema' => 'FixturePlayer', 'collection' => true, 'meta' => ['truncated']], $list['response']);
        $this->assertSame(5, $list['cost']);
        $this->assertSame(['q'], $list['query']['required']);
        $this->assertSame(['limit', 'q', 'ids'], array_keys($list['query']['properties']));

        $this->assertSame(['stream' => 'text/csv'], self::op('getFixturePageCsv')['response']);
    }

    public function testPersonLevelFlagIsEmittedOnlyWhenDeclared(): void
    {
        $this->assertTrue($list = self::op('listFixturePlayers')['person_level']);
        $this->assertFalse(self::op('getFixturePageCsv')['person_level']);
        $this->assertArrayNotHasKey('person_level', self::op('getFixturePlayer'));
        $this->assertStringContainsString('x-ork-person-level must be a boolean', self::routeError(['x-ork-person-level' => 'yes']));
    }

    public function testHeaderParametersAreNotInput(): void
    {
        $create = self::op('createFixturePlayerNote');
        $this->assertSame(['player_id'], array_keys($create['params']['properties']));
        $this->assertSame([], $create['query']['properties']);
    }

    // ------------------------------------------------------------ the 3.13 shape

    public function testSchemaNodeShapeAndRefInlining(): void
    {
        $park = [
            'type' => 'object', 'nullable' => false,
            'properties' => [
                'park_id' => ['type' => 'integer', 'nullable' => false, 'visibility' => 'public'],
                'name' => ['type' => 'string', 'nullable' => false, 'visibility' => 'public'],
            ],
            'required' => ['park_id', 'name'],
        ];
        $award = [
            'type' => 'object', 'nullable' => false,
            'properties' => [
                'award_id' => ['type' => 'integer', 'nullable' => false, 'visibility' => 'public'],
                'rank' => ['type' => 'integer', 'nullable' => true, 'minimum' => 1, 'maximum' => 10, 'visibility' => 'public'],
                'note' => ['type' => 'string', 'nullable' => false, 'visibility' => 'officer'],
            ],
            'required' => ['award_id'],
        ];
        $schemas = self::schemas();
        $this->assertSame(['BatchItemResult', 'FixtureAward', 'FixtureNoteInput', 'FixturePark', 'FixturePlayer', 'Problem', 'ProblemFieldError'], array_keys($schemas));
        $this->assertSame($park, $schemas['FixturePark']);
        $this->assertSame($award, $schemas['FixtureAward']);
        $this->assertSame([
            'type' => 'object', 'nullable' => false,
            'properties' => [
                'player_id' => ['type' => 'integer', 'nullable' => false, 'format' => 'int64', 'visibility' => 'public'],
                'persona' => ['type' => 'string', 'nullable' => false, 'maxLength' => 100, 'visibility' => 'public'],
                'given_name' => ['type' => 'string', 'nullable' => true, 'visibility' => 'player.given_name'],
                // the referencing property's x-ork-visibility survives inlining
                'park' => $park + ['visibility' => 'public'],
                // nullable reference: oneOf [{$ref}, {type: null}] inlined with nullable => true, wrapper visibility kept
                'home_park' => array_replace($park, ['nullable' => true]) + ['visibility' => 'public'],
                'awards' => ['type' => 'array', 'nullable' => false, 'maxItems' => 500, 'items' => $award, 'visibility' => 'officer'],
                'joined' => ['type' => 'string', 'nullable' => false, 'format' => 'date-time', 'visibility' => 'public'],
                'status' => ['type' => 'string', 'nullable' => false, 'enum' => ['active', 'retired'], 'visibility' => 'public'],
                'email' => ['type' => 'string', 'nullable' => false, 'format' => 'email', 'visibility' => 'player.email'],
            ],
            'required' => ['player_id', 'persona', 'park', 'home_park', 'joined', 'status'],
        ], $schemas['FixturePlayer']);
    }

    public function testEveryResponsePropertyCarriesVisibility(): void
    {
        $walk = function (array $node, string $path) use (&$walk): void {
            foreach ($node['properties'] ?? [] as $name => $prop) {
                $this->assertArrayHasKey('visibility', $prop, "$path.$name");
                $walk($prop, "$path.$name");
            }
            if (isset($node['items'])) {
                $walk($node['items'], $path . '[]');
            }
        };
        foreach (['FixturePlayer', 'FixturePark', 'FixtureAward'] as $name) {
            $walk(self::schemas()[$name], $name);
        }
    }

    public function testRequestBodyNode(): void
    {
        $body = self::op('createFixturePlayerNote')['body'];
        $this->assertSame('object', $body['type']);
        $this->assertFalse($body['additionalProperties']);
        $this->assertSame(['text'], $body['required']);
        $this->assertSame(['type' => 'string', 'nullable' => false, 'enum' => ['general', 'warning'], 'default' => 'general'], $body['properties']['kind']);
        $this->assertSame(['type' => 'string', 'nullable' => false, 'pattern' => '^[a-z]+$'], $body['properties']['tags']['items']);
        $this->assertTrue($body['properties']['tags']['uniqueItems']);
        foreach ($body as $key => $_) {
            $this->assertContains($key, array_merge(SchemaValidator::SUPPORTED_KEYWORDS, ['nullable', 'visibility']));
        }
    }

    // ------------------------------------------------- consumers accept the output

    public function testSchemaValidatorAcceptsCompiledNodes(): void
    {
        $v = new SchemaValidator();
        $create = self::op('createFixturePlayerNote');

        [$out, $errors] = $v->validateBody(['text' => 'Hi', 'tags' => ['a', 'b']], $create['body']);
        $this->assertSame([], $errors);
        $this->assertSame('general', $out['kind']);

        [, $errors] = $v->validateBody(['text' => '', 'kind' => 'x', 'extra' => 1, 'tags' => ['a', 'a']], $create['body']);
        $codes = array_column($errors, 'code', 'field');
        $this->assertSame('min_length', $codes['body.text']);
        $this->assertSame('enum', $codes['body.kind']);
        $this->assertSame('unknown_property', $codes['body.extra']);
        $this->assertSame('unique_items', $codes['body.tags[1]']);

        $this->assertSame([], $v->validateParams(['player_id' => 12], $create['params']));

        // nullable reference: null and the referenced object are valid, anything else is not
        $this->assertTrue($create['body']['properties']['park']['nullable']);
        [$out, $errors] = $v->validateBody(['text' => 'x', 'park' => null], $create['body']);
        $this->assertSame([], $errors);
        $this->assertNull($out['park']);
        [, $errors] = $v->validateBody(['text' => 'x', 'park' => ['park_id' => 7, 'name' => 'Mists']], $create['body']);
        $this->assertSame([], $errors);
        [, $errors] = $v->validateBody(['text' => 'x', 'park' => 'Mists'], $create['body']);
        $this->assertSame(['body.park' => 'type'], array_column($errors, 'code', 'field'));

        $list = self::op('listFixturePlayers');
        [$q, $errors] = $v->validateQuery(['q' => 'bob', 'ids' => '1,2', 'unknown' => 'x'], $list['query']);
        $this->assertSame([], $errors);
        $this->assertSame(['limit' => 50, 'q' => 'bob', 'ids' => [1, 2]], $q);
        [, $errors] = $v->validateQuery(['limit' => '500'], $list['query']);
        $this->assertSame(['query.limit' => 'maximum', 'query.q' => 'required'], array_column($errors, 'code', 'field'));
    }

    public function testPresenterAcceptsCompiledSchemas(): void
    {
        $p = new Presenter(self::schemas());
        $row = [
            'player_id' => '12', 'persona' => 'Bob', 'given_name' => 'Robert', 'joined' => '2020-01-02 03:04:05',
            'status' => 'active', 'email' => 'a@b.c',
            'park' => ['park_id' => '7', 'name' => 'Mists', 'secret' => 'x'], 'home_park' => null,
            'awards' => [['award_id' => 3, 'rank' => null, 'note' => 'n']],
        ];
        $public = $p->present($row, 'FixturePlayer', ['public']);
        $this->assertSame(['player_id', 'persona', 'park', 'home_park', 'joined', 'status'], array_keys($public));
        $this->assertSame(['park_id' => 7, 'name' => 'Mists'], $public['park']);
        $this->assertNull($public['home_park']);
        $this->assertSame(['park_id' => 8, 'name' => 'Dale'], $p->present(['home_park' => ['park_id' => '8', 'name' => 'Dale']] + $row, 'FixturePlayer', ['public'])['home_park']);
        // a missing nullable property is presented as null, not as a contract bug
        $this->assertNull($p->present(array_diff_key($row, ['home_park' => 1]), 'FixturePlayer', ['public'])['home_park']);
        $this->assertSame(12, $public['player_id']);

        $officer = $p->present($row, 'FixturePlayer', ['public', 'authenticated', 'officer']);
        $this->assertSame([['award_id' => 3, 'rank' => null, 'note' => 'n']], $officer['awards']);
        $this->assertSame('Robert', $officer['given_name']);
        $this->assertSame('a@b.c', $officer['email']);
    }

    public function testRouterMatchesCompiledTable(): void
    {
        $router = new Router(self::routes());
        [$op, $params] = $router->match('GET', '/v2/fixture-players/me');
        $this->assertSame('getFixturePlayerMe', $op['id']);
        [$op, $params] = $router->match('GET', '/v2/fixture-players/12');
        $this->assertSame(['getFixturePlayer', ['player_id' => 12]], [$op['id'], $params]);
        [$op, $params] = $router->match('DELETE', '/v2/fixture-players/12/notes/9');
        $this->assertSame(['player_id' => 12, 'note_id' => 9], $params);
        [$op, $params] = $router->match('GET', '/v2/fixture-pages/spring-war.csv');
        $this->assertSame(['getFixturePageCsv', ['slug' => 'spring-war']], [$op['id'], $params]);

        foreach (['/v2/fixture-players/abc', "/v2/fixture-players/12\n", '/v2/fixture-players/12/'] as $path) {
            try {
                $router->match('GET', $path);
                $this->fail("$path matched");
            } catch (Problem $e) {
                $this->assertSame(404, $e->status, $path);
            }
        }
        try {
            $router->match('PUT', '/v2/fixture-players/12/notes/9');
            $this->fail('PUT matched');
        } catch (Problem $e) {
            $this->assertSame(405, $e->status);
            $this->assertSame('DELETE', $e->headers['Allow']);
        }
    }

    /**
     * Bodyless operations compile to body_types [] and the default max_body, so
     * BodyLimits answers any body with 415 "does not accept a request body"
     * (and a body over 64 KiB with 413), while an empty body passes.
     */
    public function testBodylessRoutesRefuseABodyWith415(): void
    {
        $delete = self::op('deleteFixturePlayerNote');
        $this->assertSame([], $delete['body_types']);
        $this->assertSame(RouteCompiler::DEFAULT_MAX_BODY, $delete['max_body']);

        $run = static function (array $route, string $body, array $headers): string {
            $r = new Request('DELETE', '/v2/x', [], $headers, $body, [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
            $r->route = $route;
            try {
                (new BodyLimits())->handle($r, static fn (): Response => Response::noContent());
                return 'passed';
            } catch (Problem $e) {
                return $e->status . ' ' . $e->detail;
            }
        };
        $this->assertSame('passed', $run($delete, '', []));
        $this->assertSame('415 This operation does not accept a request body.', $run($delete, '{}', ['content-type' => 'application/json']));
        $this->assertSame('passed', $run(self::op('createFixturePlayerNote'), '{"text":"x"}', ['content-type' => 'application/json']));
    }

    // -------------------------------------------------------- spec and v1 map

    public function testSpecIs31AndEndsWithNewline(): void
    {
        $bytes = self::outputs()[SpecWriter::SPEC_FILE];
        $this->assertStringEndsWith("}\n", $bytes);
        $spec = self::spec();
        $this->assertSame('3.1.0', $spec['openapi']);
        $this->assertSame('openapi', array_key_first($spec));
        // paths follow the navigation manifest (DOC-IA), not name order: testDocumentRoot pins the order
        $this->assertSame('/v2/fixture-players', array_key_first($spec['paths']));
        $this->assertSame('public', $spec['components']['schemas']['FixturePlayer']['properties']['park']['x-ork-visibility']);
        $this->assertSame('#/components/schemas/FixturePark', $spec['components']['schemas']['FixturePlayer']['properties']['park']['$ref']);
        $home = $spec['components']['schemas']['FixturePlayer']['properties']['home_park'];
        $this->assertSame([['$ref' => '#/components/schemas/FixturePark', 'description' => 'Home park, null when none.'], ['type' => 'null']], $home['oneOf']);
        $this->assertSame('public', $home['x-ork-visibility']);
        $this->assertStringNotContainsString('x-ork-ref', $bytes);
    }

    public function testV1Map(): void
    {
        $this->assertSame(
            "{\n    \"Player/GetPlayer\": [\n        \"getFixturePlayer\",\n        \"listFixturePlayers\"\n    ],\n"
            . "    \"Search/Player\": [\n        \"listFixturePlayers\"\n    ]\n}\n",
            self::outputs()[SpecWriter::V1_MAP_FILE]
        );
    }

    public function testBuildIsDeterministic(): void
    {
        $again = SpecWriter::build(self::fixtureSources(), self::fixtureNav());
        foreach (self::outputs() as $file => $bytes) {
            $this->assertSame($bytes, $again[$file], $file);
        }
    }

    public function testGeneratedPhpIsPlainArraysWithNoFormatterWork(): void
    {
        foreach ([SpecWriter::ROUTES_FILE, SpecWriter::SCHEMAS_FILE] as $file) {
            $bytes = self::outputs()[$file];
            $this->assertStringStartsWith("<?php\n\n// ", $bytes);
            $this->assertStringEndsWith("];\n", $bytes);
            $this->assertStringNotContainsString("\t", $bytes);
            $this->assertStringNotContainsString('array (', $bytes);
            $this->assertDoesNotMatchRegularExpression('/ +$/m', $bytes);
        }
    }

    // ----------------------------------------------------------- build failures

    private static function compileError(array $components, string $name, bool $presentable = false): string
    {
        $c = new SchemaCompiler($components);
        try {
            $node = $c->compileNamed($name);
            if ($presentable) {
                $c->assertPresentable($node, $name);
            }
        } catch (BuildError $e) {
            return $e->getMessage();
        }
        return '';
    }

    public function testSchemaFailuresFailTheBuild(): void
    {
        $obj = static fn (array $props): array => ['type' => 'object', 'properties' => $props];
        $this->assertStringContainsString('cycle A -> B -> A', self::compileError([
            'A' => $obj(['b' => ['$ref' => '#/components/schemas/B']]),
            'B' => $obj(['a' => ['$ref' => '#/components/schemas/A']]),
        ], 'A'));
        $this->assertStringContainsString('cycle A -> A', self::compileError([
            'A' => $obj(['kids' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/A']]]),
        ], 'A'));
        // the nullable reference is the one accepted composition (SC-06); every other oneOf fails
        $this->assertSame('', self::compileError([
            'A' => $obj(['p' => ['oneOf' => [['$ref' => '#/components/schemas/B'], ['type' => 'null']], 'x-ork-visibility' => 'public']]),
            'B' => $obj([]),
        ], 'A'));
        foreach ([
            'reversed' => ['oneOf' => [['type' => 'null'], ['$ref' => '#/components/schemas/B']]],
            'two refs' => ['oneOf' => [['$ref' => '#/components/schemas/B'], ['$ref' => '#/components/schemas/B']]],
            'three' => ['oneOf' => [['$ref' => '#/components/schemas/B'], ['type' => 'null'], ['type' => 'string']]],
            'null plus' => ['oneOf' => [['$ref' => '#/components/schemas/B'], ['type' => 'null', 'description' => 'x']]],
            'ref plus' => ['oneOf' => [['$ref' => '#/components/schemas/B', 'minLength' => 1], ['type' => 'null']]],
            'type sibling' => ['oneOf' => [['$ref' => '#/components/schemas/B'], ['type' => 'null']], 'type' => 'object'],
            'anyOf' => ['anyOf' => [['$ref' => '#/components/schemas/B'], ['type' => 'null']]],
        ] as $label => $p) {
            $this->assertNotSame('', self::compileError(['A' => $obj(['p' => $p]), 'B' => $obj([])], 'A'), $label);
        }
        $this->assertStringContainsString('no type', self::compileError(['A' => ['properties' => []]], 'A'));
        $this->assertStringContainsString('one type or', self::compileError(['A' => ['type' => ['string', 'integer']]], 'A'));
        $this->assertStringContainsString("keyword 'multipleOf'", self::compileError(['A' => ['type' => 'integer', 'multipleOf' => 2]], 'A'));
        $this->assertStringContainsString('maps are not supported', self::compileError(['A' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]], 'A'));
        $this->assertStringContainsString('neither a tier nor a named rule', self::compileError(['A' => $obj(['p' => ['type' => 'string', 'x-ork-visibility' => 'friends']])], 'A'));
        $this->assertStringContainsString("required property 'q'", self::compileError(['A' => $obj([]) + ['required' => ['q']]], 'A'));
        $this->assertStringContainsString('unknown schema', self::compileError(['A' => $obj(['p' => ['$ref' => '#/components/schemas/Nope']])], 'A'));

        // F-06 treats these as contract bugs, so a response schema with them does not build.
        $this->assertStringContainsString('A.p: response property has no x-ork-visibility', self::compileError(['A' => $obj(['p' => ['type' => 'string']])], 'A', true));
        $this->assertStringContainsString('must declare its properties', self::compileError(['A' => $obj(['p' => ['type' => 'object', 'x-ork-visibility' => 'public']])], 'A', true));
        $this->assertStringContainsString('must declare its items', self::compileError(['A' => $obj(['p' => ['type' => 'array', 'x-ork-visibility' => 'public']])], 'A', true));
    }

    private static function routeError(array $op, string $path = '/v2/x/{player_id}'): string
    {
        $spec = [
            'paths' => [$path => ['get' => $op + [
                'operationId' => 'getX',
                'parameters' => [['$ref' => '#/components/parameters/PlayerId']],
                'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/XEnvelope']]]]],
                'x-ork-scope' => 'public',
                'x-ork-policy' => ['name' => 'public'],
            ]]],
            'components' => [
                'parameters' => ['PlayerId' => ['name' => 'player_id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                'schemas' => ['X' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'x-ork-visibility' => 'public']]]],
            ],
        ];
        foreach ($op as $k => $v) {
            if ($v === null) {
                unset($spec['paths'][$path]['get'][$k]);
            }
        }
        try {
            (new RouteCompiler(new SchemaCompiler($spec['components']['schemas']), '2.0.0'))->compile($spec, ['getX' => ['C', 'm']]);
        } catch (BuildError $e) {
            return $e->getMessage();
        }
        return '';
    }

    public function testRouteFailuresFailTheBuild(): void
    {
        $this->assertSame('', self::routeError([]));
        $this->assertStringContainsString('has no x-ork-scope', self::routeError(['x-ork-scope' => null]));
        $this->assertStringContainsString('has no x-ork-policy', self::routeError(['x-ork-policy' => null]));
        $this->assertStringContainsString('{note_id} is not declared', self::routeError([], '/v2/x/{player_id}/{note_id}'));
        $this->assertStringContainsString('must reference a <Name>Envelope', self::routeError(['responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/X']]]]]]));
        $this->assertStringContainsString('declares no 2xx', self::routeError(['responses' => ['404' => ['description' => 'no']]]));
        $this->assertStringContainsString('x-ork-idempotent', self::routeError(['x-ork-idempotent' => 'always']));
        $this->assertStringContainsString('is neither an operationId nor a path', self::routeError(['x-ork-successor' => 'noSuchOperation']));
        $this->assertStringContainsString('x-ork-successor must be an operationId or a path', self::routeError(['x-ork-successor' => 7]));
        // X-ork-redact is a non-empty list of names.
        foreach (['code', [], ['code' => 'x'], [''], [3]] as $bad) {
            $this->assertStringContainsString('x-ork-redact must be a non-empty list', self::routeError(['x-ork-redact' => $bad]), json_encode($bad));
        }
        $this->assertSame('', self::routeError(['x-ork-redact' => ['code', 'send_nonce']]));
    }

    /** X-ork-redact compiles to `redact`, only where declared; the IdP claim routes (real table) declare their one-time secrets. */
    public function testRedactCompilesOnlyWhereDeclared(): void
    {
        $ops = array_column((require self::ROOT . '/orkservice/Api/generated/routes.v2.php')['ops'], null, 'id');
        $this->assertSame(['send_nonce'], $ops['createIdpClaim']['redact'] ?? null);
        $this->assertSame(['code'], $ops['verifyIdpClaim']['redact'] ?? null);
        $this->assertSame(['createIdpClaim', 'verifyIdpClaim'], array_keys(array_filter($ops, static fn (array $o): bool => isset($o['redact']))));
    }

    // ------------------------------------------------------- envelopes

    public function testEnvelopesAreSynthesisedFromTheDataSchema(): void
    {
        $schemas = self::spec()['components']['schemas'];
        $expect = static fn (string $n, bool $l): array => json_decode(json_encode(OpenApi::envelopeSchema($n, $l)), true);
        $this->assertSame($expect('FixturePlayer', false), $schemas['FixturePlayerEnvelope']);
        $this->assertSame($expect('FixturePlayer', true), $schemas['FixturePlayerListEnvelope']);
        $this->assertSame($expect('FixtureAward', false), $schemas['FixtureAwardEnvelope']);

        $single = $schemas['FixturePlayerEnvelope'];
        $this->assertSame(['data', 'links'], $single['required']);
        $this->assertSame(['data', 'meta', 'links'], array_keys($single['properties']));
        $this->assertSame('#/components/schemas/ItemLinks', $single['properties']['links']['$ref']);
        $this->assertSame(['self'], array_keys($schemas['ItemLinks']['properties']));
        $list = $schemas['FixturePlayerListEnvelope'];
        $this->assertSame(['#/components/schemas/ListMeta', '#/components/schemas/ListLinks'], [$list['properties']['meta']['$ref'], $list['properties']['links']['$ref']]);
        $this->assertSame(['string', 'null'], $schemas['ListMeta']['properties']['next_cursor']['type']);
        $this->assertSame(['self', 'next'], $schemas['ListLinks']['required']);
        $this->assertSame('#/components/schemas/FixturePlayer', $list['properties']['data']['items']['$ref']);

        foreach (OpenApi::envelopeParts() as $part => $schema) {
            $this->assertSame(json_decode(json_encode($schema), true), $schemas[$part]);
            $this->assertTrue(SchemaCompiler::isSynthesised($part), $part);
        }

        // only envelopes that are referenced exist, and none is compiled for the presenter
        $this->assertArrayNotHasKey('FixtureParkEnvelope', $schemas);
        foreach (array_keys(self::schemas()) as $name) {
            $this->assertFalse(SchemaCompiler::isSynthesised($name), $name);
        }
    }

    /** Declared extra meta is merged into the list envelope of that operation only. */
    public function testListMetaIsPublishedAndCompiled(): void
    {
        $spec = self::spec();
        $schema = $spec['paths']['/v2/fixture-players']['get']['responses']['200']['content']['application/json']['schema'];
        $this->assertSame('#/components/schemas/FixturePlayerListEnvelope', $schema['allOf'][0]['$ref']);
        $truncated = $schema['allOf'][1]['properties']['meta']['properties']['truncated'];
        $this->assertSame(['type' => 'boolean', 'description' => 'True when the list was cut at the cap.', 'example' => false], $truncated);
        // the shared paging meta is untouched, and an operation without the declaration keeps its bare $ref
        $this->assertSame(['count', 'next_cursor'], (function (array $p): array {
            ksort($p);
            return array_keys($p);
        })($spec['components']['schemas']['ListMeta']['properties']));
        $this->assertSame(['$ref' => '#/components/schemas/FixturePlayerEnvelope'], $spec['paths']['/v2/fixture-players/{player_id}']['get']['responses']['200']['content']['application/json']['schema']);
        $this->assertArrayNotHasKey('meta', self::op('getFixturePlayer')['response']);
    }

    public function testListMetaNeedsAListEnvelopeResponse(): void
    {
        $doc = json_decode(json_encode([
            'openapi' => '3.0.0', 'info' => ['title' => 't', 'version' => '2.0.0'],
            'paths' => ['/v2/x' => ['get' => ['x-ork-list-meta' => ['truncated' => ['type' => 'boolean']], 'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/XEnvelope']]]]]]]],
            'components' => ['schemas' => ['X' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]]],
        ]), false);
        try {
            (new SpecWriter())->compose($doc);
            $this->fail('x-ork-list-meta on a single-resource response must fail the build');
        } catch (BuildError $e) {
            $this->assertStringContainsString('needs a 2xx JSON response that references a <Name>ListEnvelope', $e->getMessage());
        }
    }

    private static function composeError(array $schemas, string $ref): string
    {
        $doc = json_decode(json_encode([
            'openapi' => '3.0.0',
            'info' => ['title' => 't', 'version' => '2.0.0'],
            'paths' => ['/v2/x' => ['get' => ['responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['$ref' => $ref]]]]]]]],
            'components' => ['schemas' => $schemas],
        ]), false);
        try {
            (new SpecWriter())->compose($doc);
        } catch (BuildError $e) {
            return $e->getMessage();
        }
        return '';
    }

    public function testEnvelopeErrors(): void
    {
        $x = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]];
        $this->assertSame('', self::composeError(['X' => $x], '#/components/schemas/XEnvelope'));
        $this->assertStringContainsString('never hand-written', self::composeError(['X' => $x, 'XEnvelope' => $x], '#/components/schemas/XEnvelope'));
        $this->assertStringContainsString("data schema 'Y' does not exist", self::composeError(['X' => $x], '#/components/schemas/YListEnvelope'));
    }

    // ------------------------------------------------- Problem schema

    public function testProblemCodeEnumAndTitlesComeFromErrorCodes(): void
    {
        $problem = self::spec()['components']['schemas']['Problem'];
        $code = $problem['properties']['code'];
        $this->assertSame(array_keys(ErrorCodes::TITLES), $code['enum']);
        $keys = array_keys($code);
        $this->assertSame('enum', $keys[array_search('type', $keys, true) + 1]); // enum sits right after type
        foreach (ErrorCodes::TITLES as $c => $title) {
            $this->assertStringContainsString("- `$c`: $title", $code['description']);
        }
        $this->assertSame(['type', 'title', 'status', 'code', 'request_id'], $problem['required']);
        $this->assertStringContainsString(OpenApi::PROBLEM_TYPE_BASE . '<code>', $problem['properties']['type']['description']);
        // the type URI the runtime emits is the documented one
        $this->assertStringStartsWith(OpenApi::PROBLEM_TYPE_BASE, (new Problem(404, 'not_found', 'x'))->toArray('r')['type']);
    }

    // ---------------------------------------------------- OpenApi.php

    public function testDocumentRoot(): void
    {
        $spec = self::spec();
        $this->assertSame(OpenApi::VERSION, $spec['info']['version']);
        $this->assertSame([['url' => 'https://ork.amtgard.com/api', 'description' => $spec['servers'][0]['description']]], $spec['servers']);
        // Tags come from the navigation manifest (DOC-IA), here the fixtures' own; OpenApi.php declares none (OP-17).
        $this->assertSame(['Fixture players', 'Fixture pages'], array_column($spec['tags'], 'name'));
        $this->assertSame([['name' => 'Fixture people', 'tags' => ['Fixture players', 'Fixture pages']]], $spec['x-tagGroups']);
        foreach ($spec['tags'] as $tag) {
            $this->assertStringEndsWith(trim(OpenApi::TOLERANCE), $tag['description'], $tag['name']);
        }
        $this->assertStringContainsString('[List players](#fixture-players--list-fixture-players)', $spec['tags'][0]['description']);
        $this->assertSame(['Fixture pages'], $spec['paths']['/v2/fixture-pages/{slug}.csv']['get']['tags']);
        // paths follow the manifest: a path sits at its first operation's place, not in name order
        $this->assertSame([
            '/v2/fixture-players', '/v2/fixture-players/me', '/v2/fixture-players/{player_id}',
            '/v2/fixture-players/{player_id}/notes', '/v2/fixture-players/{player_id}/notes/{note_id}', '/v2/fixture-pages/{slug}.csv',
        ], array_keys($spec['paths']));
        $this->assertSame(['type' => 'apiKey', 'name' => 'X-Ork-Key', 'in' => 'header'], array_intersect_key($spec['components']['securitySchemes']['orkKey'], ['type' => 1, 'name' => 1, 'in' => 1]));
        $this->assertSame(['type' => 'http', 'scheme' => 'bearer'], array_intersect_key($spec['components']['securitySchemes']['bearer'], ['type' => 1, 'scheme' => 1]));

        $responses = array_keys($spec['components']['responses']);
        foreach ([400, 401, 403, 404, 405, 409, 410, 412, 413, 415, 422, 428, 429, 500, 503] as $status) {
            $this->assertContains("Problem$status", $responses);
            $this->assertSame('#/components/schemas/Problem', $spec['components']['responses']["Problem$status"]['content']['application/problem+json']['schema']['$ref']);
        }
        $this->assertSame(['id', 'status', 'code', 'detail'], array_keys($spec['components']['schemas']['BatchItemResult']['properties']));
        $this->assertSame(['ok', 'noop', 'duplicate', 'error'], $spec['components']['schemas']['BatchItemResult']['properties']['status']['enum']);
        $batch = self::schemas()['BatchItemResult'];
        $this->assertSame(['id', 'status', 'code', 'detail'], $batch['required']);
        foreach (['id', 'code', 'detail'] as $prop) {
            $this->assertTrue($batch['properties'][$prop]['nullable'], $prop);
        }
        $this->assertSame(['id' => null, 'status' => 'error', 'code' => 'not_found', 'detail' => null], (new Presenter(self::schemas()))->present(['id' => null, 'status' => 'error', 'code' => 'not_found', 'detail' => null], 'BatchItemResult', ['public']));
    }

    public function testSharedParametersCoverTheCatalogNames(): void
    {
        $params = self::spec()['components']['parameters'];
        $byName = [];
        foreach ($params as $component => $p) {
            if ($component === 'ConfirmOptional' || $component === 'IdempotencyKeyOptional') {
                // The allowed twins: the optional forms of Confirm and of IdempotencyKey (for
                // `x-ork-idempotent: optional` routes); a route uses one or the other.
                continue;
            }
            $this->assertArrayNotHasKey($p['in'] . ':' . $p['name'], $byName, "$component duplicates a name");
            $byName[$p['in'] . ':' . $p['name']] = $component;
        }
        $ids = ['player_id', 'kingdom_id', 'park_id', 'unit_id', 'event_id', 'court_id', 'line_id', 'artisan_id', 'milestone_id',
            'dues_id', 'park_day_id', 'kingdom_award_id', 'award_id', 'notification_id', 'granter_id', 'second_id', 'staff_id',
            'occurrence_id', 'recommendation_id', 'player_award_id', 'note_id', 'court_note_id', 'schedule_item_id',
            'calendar_item_id', 'unit_member_id', 'authorization_id', 'attendance_id', 'attendance_link_id', 'survey_id', 'survey_page_id',
            'survey_question_id', 'survey_image_id', 'qual_question_id', 'qual_set_id', 'qual_attempt_id',
            'bonus_credit_category_id', 'bonus_credit_id', 'qual_open_attempt_id'];
        foreach ($ids as $name) {
            $component = $byName["path:$name"] ?? null;
            $this->assertNotNull($component, $name);
            $this->assertSame(str_replace('_', '', ucwords($name, '_')), $component);
            $this->assertEquals(['type' => 'integer', 'format' => 'int64', 'minimum' => 1, 'maximum' => 4294967295, 'example' => 12], $params[$component]['schema']);
            $this->assertTrue($params[$component]['required']);
        }
        foreach (['link_token', 'role', 'type', 'kind', 'section', 'series', 'slug', 'username', 'key_prefix', 'week_start', 'date'] as $name) {
            $component = $byName["path:$name"] ?? null;
            $this->assertNotNull($component, $name);
            $schema = $params[$component]['schema'];
            $this->assertSame('string', $schema['type']);
            $this->assertTrue(isset($schema['enum']) || isset($schema['pattern']), "$name is neither an enum nor pattern-bound");
            if (isset($schema['pattern'])) {
                $this->assertNull(\Ork\Api\Kernel\Validation\PatternSubset::violation($schema['pattern']), $name);
            }
        }
        $this->assertSame('LinkToken', $byName['path:link_token']);
        $this->assertEquals(['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50, 'example' => 50], $params['Limit']['schema']);
        $this->assertSame('query', $params['Cursor']['in']);
        $this->assertSame(['Idempotency-Key', 'If-Match', 'If-None-Match'], [$params['IdempotencyKey']['name'], $params['IfMatch']['name'], $params['IfNoneMatch']['name']]);
        foreach (['IdempotencyKey', 'IfMatch', 'IfNoneMatch'] as $h) {
            $this->assertSame('header', $params[$h]['in']);
        }
        // The shared ?confirm=true of mass-destructive routes, read by WriteSupport::requireConfirm.
        $this->assertSame(['query', 'confirm', true], [$params['Confirm']['in'], $params['Confirm']['name'], $params['Confirm']['required']]);
        $this->assertSame('boolean', $params['Confirm']['schema']['type']);
        // Fix round 2: the optional form, for a route whose default is a dry run.
        $this->assertSame(['query', 'confirm', false, 'boolean'], [$params['ConfirmOptional']['in'], $params['ConfirmOptional']['name'], $params['ConfirmOptional']['required'] ?? false, $params['ConfirmOptional']['schema']['type']]);
    }

    // -------------------------------------------------- access line

    public function testAccessLineStatesTheEnforcedRule(): void
    {
        $paths = self::spec()['paths'];
        $last = static fn (array $op): string => substr($op['description'], (int) strrpos($op['description'], "\n\n") + 2);
        $table = static fn (array $rows): string => implode("\n", array_merge(['| Access | |', '|---|---|'], array_map(static fn (array $r): string => '| ' . $r[0] . ' | ' . $r[1] . ' |', $rows)));
        $this->assertStringStartsWith('Returns one fixture player', $paths['/v2/fixture-players/{player_id}']['get']['description']);
        $this->assertSame(
            $table([['Scope', 'none (public)'], ['Policy', 'public, no credentials needed'], ['Cost', '1'], ['Cache', '60 s without a login']]),
            $last($paths['/v2/fixture-players/{player_id}']['get'])
        );
        $this->assertSame(
            $table([['Scope', '`players:sensitive`'], ['Policy', 'any of: the player themself (player `path.player_id`); or an ORK admin'], ['Cost', '1'], ['`Idempotency-Key`', 'required'], ['Body', 'at most 16 KiB']]),
            $last($paths['/v2/fixture-players/{player_id}/notes']['post'])
        );
        $this->assertSame(
            $table([
                ['Scope', '`players:sensitive`'],
                ['Policy', "the player themself, an officer with edit authority over the player's home park or kingdom, or an ORK admin (player note.player_id of `path.note_id`, which must match `path.player_id`)"],
                ['Cost', '1'], ['`If-Match`', 'required'], ['Status', 'deprecated, sunset 2027-06-01'],
            ]),
            $last($paths['/v2/fixture-players/{player_id}/notes/{note_id}']['delete'])
        );
        $this->assertSame(
            $table([['Scope', '`players:sensitive`'], ['Policy', "officer with edit authority over the player's home park or its kingdom, or an ORK admin (player `path.player_id`)"], ['Cost', '1']]),
            SpecWriter::accessLine(['x-ork-scope' => 'players:sensitive', 'x-ork-policy' => ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit'], 'x-ork-cost' => 1], 'get')
        );
        $this->assertStringContainsString('| Cache | 300 s without a login (private cache only) |', SpecWriter::accessLine(['x-ork-scope' => 'public', 'x-ork-policy' => ['name' => 'key'], 'x-ork-cache' => 300], 'get'));
    }

    public function testActorAddsTextIsAppendedToTheDescriptionBeforeTheAccessLine(): void
    {
        $doc = (object) ['paths' => (object) ['/v2/x' => (object) ['get' => (object) [
            'description' => 'Lists things.', 'x-ork-actor-adds' => 'draft things the caller manages',
            'x-ork-scope' => 'public', 'x-ork-policy' => ['name' => 'public'], 'x-ork-cost' => 1,
        ]]]];
        $m = new \ReflectionMethod(SpecWriter::class, 'appendAccessLines');
        $m->invoke(null, $doc);
        $this->assertStringStartsWith("Lists things.\n\nWith a Bearer token: draft things the caller manages\n\n| Access | |", $doc->paths->{'/v2/x'}->get->description);
    }

    public function testEveryPolicyNameHasWording(): void
    {
        foreach (PolicyRegistry::NAMES as $name) {
            $this->assertStringStartsNotWith('`', SpecWriter::policyText(['name' => $name]), $name);
        }
    }

    public function testRealSourcesBuildDeterministically(): void
    {
        $sources = [self::ROOT . '/orkservice/Api/src/V2'];
        $a = SpecWriter::build($sources, self::ROOT . '/tools/api-spec/nav');
        $b = SpecWriter::build($sources, self::ROOT . '/tools/api-spec/nav');
        $this->assertSame($a, $b);
        $this->assertSame('3.1.0', json_decode($a[SpecWriter::SPEC_FILE], true)['openapi']);
    }

    // ------------------------------------------------------------ runtime purity

    public function testRuntimeNeverUsesSwaggerPhpOutsideAttributes(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/orkservice/Api', \FilesystemIterator::SKIP_DOTS));
        $scanned = 0;
        foreach ($it as $file) {
            if (!$file->isFile() || substr($file->getFilename(), -4) !== '.php') {
                continue;
            }
            foreach (file($file->getPathname()) as $n => $line) {
                if (strpos($line, 'OpenApi\\') === false) {
                    continue;
                }
                $this->assertSame(1, preg_match('/^use OpenApi\\\\Attributes as OA;$/', trim($line)), $file->getPathname() . ':' . ($n + 1) . ' uses swagger-php outside attributes');
            }
            $scanned++;
        }
        $this->assertGreaterThan(20, $scanned);
    }
}
