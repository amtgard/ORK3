<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Spec;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Middleware\Idempotency;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\ApiSpec\Linter;
use Ork\ApiSpec\SchemaCompiler;
use Ork\ApiSpec\SpecWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

foreach (['BuildError', 'Scanner', 'SchemaCompiler', 'RouteCompiler', 'NavManifest', 'SpecWriter', 'Linter'] as $class) {
    require_once dirname(__DIR__, 4) . '/tools/api-spec/src/' . $class . '.php';
}

/** Handler stand-in: the signature OP-12 wants, and two wrong ones. */
final class LinterHandlers
{
    public function ok(Request $request, Context $ctx): Result
    {
        return Result::noContent();
    }

    public function wrongArgs(Request $request): Result
    {
        return Result::noContent();
    }

    public static function isStatic(Request $request, Context $ctx): Result
    {
        return Result::noContent();
    }
}

/**
 * The ORK lint rules (standard section 3). One clean document, then one
 * failing mutation per rule: a rule that cannot be made to fail is not a rule.
 */
final class LinterTest extends TestCase
{
    private const H = LinterHandlers::class;

    /** A document that passes every rule. */
    private static function baseline(): array
    {
        $problem = static fn (int $c): array => ['description' => "Problem $c", 'content' => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/Problem']]]];
        $err = static fn (int $c): array => ['$ref' => "#/components/responses/Problem$c"];
        $envelope = static fn (): array => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ThingEnvelope']]]];
        $pathId = ['$ref' => '#/components/parameters/PlayerId'];
        $bearer = [['orkKey' => [], 'bearer' => []]];
        $d = 'Does the documented thing for the compiler fixture and returns the result.';
        $prop = static fn (string $type, string $vis, mixed $example): array => ['type' => $type, 'description' => 'A property.', 'example' => $example, 'x-ork-visibility' => $vis];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '2.0.0'],
            'tags' => [['name' => 'Players', 'description' => 'x']],
            'paths' => [
                '/v2/things/{player_id}' => [
                    'get' => [
                        'operationId' => 'getThing', 'summary' => 'Get a thing', 'description' => $d, 'tags' => ['Players'],
                        'security' => [[], ['orkKey' => []]], 'parameters' => [$pathId],
                        'responses' => ['200' => $envelope(), '404' => $err(404)],
                        'x-ork-scope' => 'public', 'x-ork-policy' => ['name' => 'public'], 'x-ork-cost' => 1, 'x-ork-cache' => 60,
                        'x-ork-replaces' => ['Player/GetPlayer'],
                    ],
                    'patch' => [
                        'operationId' => 'updateThing', 'summary' => 'Change a thing', 'description' => $d, 'tags' => ['Players'],
                        'security' => $bearer, 'parameters' => [$pathId, ['$ref' => '#/components/parameters/IfMatch']],
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ThingInput']]]],
                        'responses' => ['200' => $envelope(), '401' => $err(401), '403' => $err(403), '404' => $err(404), '412' => $err(412), '422' => $err(422), '428' => $err(428)],
                        'x-ork-scope' => 'players:write', 'x-ork-policy' => ['name' => 'self', 'player' => 'path.player_id'], 'x-ork-cost' => 1, 'x-ork-if-match' => true,
                    ],
                ],
                '/v2/things/{player_id}/notes' => [
                    'post' => [
                        'operationId' => 'createThingNote', 'summary' => 'Create a note', 'description' => $d, 'tags' => ['Players'],
                        'security' => $bearer, 'parameters' => [$pathId, ['$ref' => '#/components/parameters/IdempotencyKey']],
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ThingInput']]]],
                        'responses' => [
                            '201' => ['description' => 'Created', 'headers' => ['Location' => ['schema' => ['type' => 'string']]], 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ThingEnvelope']]]],
                            '401' => $err(401), '403' => $err(403), '404' => $err(404), '409' => $err(409), '422' => $err(422),
                        ],
                        'x-ork-scope' => 'players:write',
                        'x-ork-policy' => ['any' => [['name' => 'self', 'player' => 'path.player_id'], ['name' => 'admin']]],
                        'x-ork-cost' => 5, 'x-ork-idempotent' => 'required',
                    ],
                ],
                '/v2/things/{player_id}/photo' => [
                    'post' => [
                        'operationId' => 'uploadThingPhoto', 'summary' => 'Upload a photo', 'description' => $d, 'tags' => ['Players'],
                        'security' => $bearer, 'parameters' => [$pathId],
                        'requestBody' => ['required' => true, 'content' => ['multipart/form-data' => ['schema' => ['$ref' => '#/components/schemas/ThingUpload']]]],
                        'responses' => ['200' => $envelope(), '401' => $err(401), '403' => $err(403), '404' => $err(404), '422' => $err(422)],
                        'x-ork-scope' => 'media:write', 'x-ork-policy' => ['name' => 'self', 'player' => 'path.player_id'], 'x-ork-cost' => 25, 'x-ork-max-body' => 1048576,
                    ],
                ],
                '/v2/things.csv' => [
                    'get' => [
                        'operationId' => 'exportThings', 'summary' => 'Export things', 'description' => $d, 'tags' => ['Players'],
                        'security' => [['orkKey' => []]],
                        'parameters' => [
                            ['$ref' => '#/components/parameters/Limit'],
                            ['name' => 'ids', 'in' => 'query', 'description' => 'Ids.', 'style' => 'form', 'explode' => false, 'schema' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'integer']]],
                            ['name' => 'q', 'in' => 'query', 'description' => 'Search.', 'schema' => ['type' => 'string', 'maxLength' => 50, 'pattern' => '^[a-z]+$']],
                        ],
                        'responses' => ['200' => ['description' => 'CSV', 'content' => ['text/csv' => ['schema' => ['type' => 'string']]]], '401' => $err(401), '403' => $err(403)],
                        'x-ork-scope' => 'reports:read', 'x-ork-policy' => ['name' => 'key'], 'x-ork-cost' => 25, 'x-ork-person-level' => false, 'x-ork-stream' => true,
                    ],
                ],
            ],
            'components' => [
                'parameters' => [
                    'PlayerId' => ['name' => 'player_id', 'in' => 'path', 'required' => true, 'description' => 'Player id.', 'schema' => ['type' => 'integer', 'format' => 'int64', 'minimum' => 1, 'maximum' => 4294967295, 'example' => 12]],
                    'Limit' => ['name' => 'limit', 'in' => 'query', 'description' => 'Page size.', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50]],
                    'IdempotencyKey' => ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => true, 'description' => 'Key.', 'schema' => ['type' => 'string', 'maxLength' => 255]],
                    'IfMatch' => ['name' => 'If-Match', 'in' => 'header', 'required' => true, 'description' => 'Etag.', 'schema' => ['type' => 'string', 'maxLength' => 255]],
                ],
                'responses' => [
                    'Problem401' => $problem(401), 'Problem403' => $problem(403), 'Problem404' => $problem(404), 'Problem409' => $problem(409),
                    'Problem412' => $problem(412), 'Problem422' => $problem(422), 'Problem428' => $problem(428),
                ],
                'schemas' => [
                    'Problem' => ['type' => 'object', 'description' => 'Problem.', 'required' => ['code'], 'properties' => ['code' => $prop('string', 'public', 'not_found')]],
                    'Thing' => [
                        'type' => 'object', 'description' => 'A thing.', 'required' => ['thing_id', 'name', 'kind'],
                        'properties' => [
                            'thing_id' => $prop('integer', 'public', 12),
                            'name' => $prop('string', 'public', 'Bob'),
                            'email' => $prop('string', 'officer', 'a@b.c'),
                            'kind' => ['type' => 'string', 'enum' => ['red_one', 'blue'], 'description' => 'Kind.', 'example' => 'blue', 'x-ork-visibility' => 'public'],
                            'parent' => ['oneOf' => [['$ref' => '#/components/schemas/Problem'], ['type' => 'null']], 'description' => 'Parent.', 'x-ork-visibility' => 'authenticated'],
                        ],
                    ],
                    'ThingEnvelope' => ['type' => 'object', 'description' => 'Envelope.', 'properties' => ['data' => ['$ref' => '#/components/schemas/Thing']]],
                    'ThingInput' => [
                        'type' => 'object', 'description' => 'Input.', 'additionalProperties' => false, 'example' => ['name' => 'Bob'],
                        'properties' => ['name' => ['type' => 'string', 'maxLength' => 40, 'pattern' => '^[A-Za-z ]+$', 'description' => 'Name.', 'example' => 'Bob']],
                    ],
                    'ThingUpload' => [
                        'type' => 'object', 'description' => 'Upload.', 'additionalProperties' => false,
                        'properties' => ['file' => ['type' => 'string', 'format' => 'binary', 'description' => 'File.', 'example' => 'x']],
                    ],
                ],
            ],
        ];
    }

    /** @return array<string, string> */
    private static function handlers(): array
    {
        $h = [];
        foreach (['getThing', 'updateThing', 'createThingNote', 'uploadThingPhoto', 'exportThings'] as $id) {
            $h[$id] = [self::H, 'ok'];
        }
        return $h;
    }

    /** @return list<string> rule ids reported */
    private static function rules(array $doc, ?array $handlers = null, ?string $dir = null, string $ns = ''): array
    {
        $v = Linter::lint($doc, $handlers ?? self::handlers(), $dir, $ns);
        return array_values(array_unique(array_map(static fn (array $x): string => $x['rule'], $v)));
    }

    public function testBaselineIsClean(): void
    {
        $this->assertSame('', Linter::format(Linter::lint(self::baseline(), self::handlers())));
    }

    /** OP-18 and OP-19: a flagged surveys:respond route and a redact list naming body properties lint clean. */
    public function testRespondentAndRedactDeclarationsAreClean(): void
    {
        $d = self::baseline();
        $note = &$d['paths']['/v2/things/{player_id}/notes']['post'];
        $note['x-ork-scope'] = 'surveys:respond';
        $note['x-ork-audit'] = 'respondent';
        $note['x-ork-redact'] = ['name'];
        unset($note);
        $this->assertSame('', Linter::format(Linter::lint($d, self::handlers())));
    }

    /** @return array<string, array{0: string, 1: callable}> */
    public static function failing(): array
    {
        $op = static function (callable $f, string $path = '/v2/things/{player_id}', string $m = 'get'): callable {
            return static function (array $d) use ($f, $path, $m): array {
                $d['paths'][$path][$m] = $f($d['paths'][$path][$m]);
                return $d;
            };
        };
        $unset = static fn (string $k): callable => static function (array $o) use ($k): array {
            unset($o[$k]);
            return $o;
        };
        $set = static fn (string $k, mixed $v): callable => static function (array $o) use ($k, $v): array {
            $o[$k] = $v;
            return $o;
        };
        $post = '/v2/things/{player_id}/notes';
        $upload = '/v2/things/{player_id}/photo';
        $csv = '/v2/things.csv';
        $schema = static fn (string $name, callable $f): callable => static function (array $d) use ($name, $f): array {
            $d['components']['schemas'][$name] = $f($d['components']['schemas'][$name]);
            return $d;
        };
        $dropResponse = static fn (string $code): callable => static function (array $o) use ($code): array {
            unset($o['responses'][$code]);
            return $o;
        };
        $thingProp = static fn (string $p, callable $f): callable => $schema('Thing', static function (array $s) use ($p, $f): array {
            $s['properties'][$p] = $f($s['properties'][$p]);
            return $s;
        });

        return [
            'OP-01 missing' => ['OP-01', $op($unset('operationId'))],
            'OP-01 shape' => ['OP-01', $op($set('operationId', 'Get_thing'))],
            'OP-01 duplicate' => ['OP-01', static function (array $d): array {
                $d['paths']['/v2/things/{player_id}']['patch']['operationId'] = 'getThing';
                return $d;
            }],
            'OP-02 summary long' => ['OP-02', $op($set('summary', str_repeat('x', 81)))],
            'OP-02 summary missing' => ['OP-02', $op($unset('summary'))],
            'OP-02 description short' => ['OP-02', $op($set('description', 'Too short.'))],
            'OP-02 description only access line' => ['OP-02', $op(static function (array $o): array {
                $o['description'] = SpecWriter::accessLine($o, 'get');
                return $o;
            })],
            'OP-02 short description plus access line' => ['OP-02', $op(static function (array $o): array {
                $o['description'] = "Too short.\n\n" . SpecWriter::accessLine($o, 'get');
                return $o;
            })],
            'OP-03 no tag' => ['OP-03', $op($set('tags', []))],
            'OP-03 undeclared tag' => ['OP-03', $op($set('tags', ['Nope']))],
            'OP-03 two tags' => ['OP-03', $op($set('tags', ['Players', 'Players']))],
            'OP-04 no security' => ['OP-04', $op($unset('security'))],
            'OP-04 empty requirement on a signed-in route' => ['OP-04', $op($set('security', [[], ['orkKey' => []]]), $post, 'post')],
            'OP-04 public with only an empty requirement' => ['OP-04', $op($set('security', [[]]))],
            'OP-04 three-element form without x-ork-actor-adds' => ['OP-04', $op($set('security', [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]]))],
            'OP-04 x-ork-actor-adds with the two-element form' => ['OP-04', $op($set('x-ork-actor-adds', 'Drafts.'))],
            'OP-04 empty x-ork-actor-adds' => ['OP-04', $op(static function (array $o): array {
                $o['security'] = [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]];
                $o['x-ork-actor-adds'] = '  ';
                return $o;
            })],
            'OP-04 three-element form on a signed-in route' => ['OP-04', $op($set('security', [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]]), $post, 'post')],
            'OP-04 empty requirement with an extra entry' => ['OP-04', $op($set('security', [[], ['orkKey' => []], ['orkKey' => []]]))],
            'OP-07 calendar_item.view with an empty requirement but a non-public scope' => ['OP-07', $op(static function (array $o): array {
                $o['x-ork-policy'] = ['name' => 'calendar_item.view', 'item' => 'path.player_id'];
                $o['x-ork-scope'] = 'players:read';
                unset($o['x-ork-cache']);
                return $o;
            })],
            'OP-07 calendar_item.view with scope public but no empty requirement' => ['OP-07', $op(static function (array $o): array {
                $o['x-ork-policy'] = ['name' => 'calendar_item.view', 'item' => 'path.player_id'];
                $o['security'] = [['orkKey' => []]];
                unset($o['x-ork-cache']);
                return $o;
            })],
            'OP-05 unknown scope' => ['OP-05', $op($set('x-ork-scope', 'players:everything'), $post, 'post')],
            'OP-05 missing scope' => ['OP-05', $op($unset('x-ork-scope'))],
            'OP-06 unknown policy' => ['OP-06', $op($set('x-ork-policy', ['name' => 'wizard']))],
            'OP-06 missing policy' => ['OP-06', $op($unset('x-ork-policy'))],
            'OP-06 unknown policy in any' => ['OP-06', $op($set('x-ork-policy', ['any' => [['name' => 'admin'], ['name' => 'wizard']]]), $post, 'post')],
            'OP-06 dangling path reference' => ['OP-06', $op($set('x-ork-policy', ['name' => 'self', 'player' => 'path.nope']), $post, 'post')],
            'OP-06 dangling body reference' => ['OP-06', $op($set('x-ork-policy', ['name' => 'self', 'player' => 'body.nope']), $post, 'post')],
            'OP-07 public policy with a scope' => ['OP-07', $op($set('x-ork-scope', 'players:read'))],
            'OP-07 scope public on a non-public policy' => ['OP-07', $op($set('x-ork-scope', 'public'), $post, 'post')],
            'OP-07 bearer missing' => ['OP-07', $op($set('security', [['orkKey' => []]]), $post, 'post')],
            'OP-08 cost' => ['OP-08', $op($set('x-ork-cost', 2))],
            'OP-08 cost missing' => ['OP-08', $op($unset('x-ork-cost'))],
            'OP-09 cache with a user policy' => ['OP-09', $op($set('x-ork-cache', 30), '/v2/things/{player_id}', 'patch')],
            'OP-09 cache on a user policy GET' => ['OP-09', $op($set('x-ork-policy', ['name' => 'authenticated']))],
            'OP-10 cache on POST' => ['OP-10', $op($set('x-ork-cache', 30), $post, 'post')],
            'OP-10 public scope on POST' => ['OP-10', $op($set('x-ork-scope', 'public'), $post, 'post')],
            'OP-13 key route without the flag' => ['OP-13', static function (array $d): array {
                unset($d['paths']['/v2/things.csv']['get']['x-ork-person-level']);
                return $d;
            }],
            'OP-16 flag on a public route' => ['OP-16', $op($set('x-ork-person-level', false))],
            'OP-16 flag on a user-policy route' => ['OP-16', $op($set('x-ork-person-level', true), '/v2/things/{player_id}', 'patch')],
            'OP-20 a type of the enum has no rule' => ['OP-20', self::byType(['player' => self::SELF_THING])],
            'OP-20 a rule for a type outside the enum' => ['OP-20', self::byType(['player' => self::SELF_THING, 'park' => self::SELF_THING, 'unit' => self::SELF_THING])],
            'OP-20 the parameter has no enum' => ['OP-20', $op($set('x-ork-policy', ['by' => 'path.player_id', 'when' => ['1' => self::SELF_THING]]), '/v2/things/{player_id}', 'patch')],
            'OP-20 not a path parameter' => ['OP-20', $op($set('x-ork-policy', ['by' => 'body.name', 'when' => ['a' => self::SELF_THING]]), '/v2/things/{player_id}', 'patch')],
            'OP-06 the rule of one type is checked' => ['OP-06', self::byType(['player' => self::SELF_THING, 'park' => ['name' => 'nope']])],
            'OP-18 a surveys:respond route without the respondent flag' => ['OP-18', $op($set('x-ork-scope', 'surveys:respond'), $post, 'post')],
            'OP-18 the respondent flag on another scope' => ['OP-18', $op($set('x-ork-audit', 'respondent'), $post, 'post')],
            'OP-18 an unknown audit mode' => ['OP-18', $op(static function (array $o): array {
                $o['x-ork-scope'] = 'surveys:respond';
                $o['x-ork-audit'] = 'quiet';
                return $o;
            }, $post, 'post')],
            'OP-19 redact names a property the body lacks' => ['OP-19', $op($set('x-ork-redact', ['code']), $post, 'post')],
            'OP-19 redact is not a list' => ['OP-19', $op($set('x-ork-redact', 'name'), $post, 'post')],
            'OP-19 redact is empty' => ['OP-19', $op($set('x-ork-redact', []), $post, 'post')],
            'OP-13 flag is not a boolean' => ['OP-13', static function (array $d): array {
                $d['paths']['/v2/things.csv']['get']['x-ork-person-level'] = 'yes';
                return $d;
            }],
            'OP-14 unknown argument' => ['OP-14', $op($set('x-ork-policy', ['name' => 'self', 'player' => 'path.player_id', 'plyer' => 'path.player_id']), '/v2/things/{player_id}', 'patch')],
            'OP-14 missing required argument' => ['OP-14', $op($set('x-ork-policy', ['name' => 'self']), '/v2/things/{player_id}', 'patch')],
            'OP-14 literal outside the enum' => ['OP-14', $op($set('x-ork-policy', ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'bogus']), '/v2/things/{player_id}', 'patch')],
            'OP-14 unknown argument inside any' => ['OP-14', $op($set('x-ork-policy', ['any' => [['name' => 'self', 'player' => 'path.player_id', 'plyer' => 1], ['name' => 'admin']]]), $post, 'post')],
            'OP-14 missing argument inside all' => ['OP-14', $op($set('x-ork-policy', ['all' => [['name' => 'self'], ['name' => 'admin']]]), $post, 'post')],
            'OP-14 enum literal inside any' => ['OP-14', $op($set('x-ork-policy', ['any' => [['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'nope'], ['name' => 'admin']]]), $post, 'post')],
            'OP-14 unknown argument holding a fact reference' => ['OP-14', $op($set('x-ork-policy', ['name' => 'self', 'player' => 'path.player_id', 'owner' => ['fact' => 'note', 'id' => 'path.player_id', 'field' => 'player_id']]), '/v2/things/{player_id}', 'patch')],
            'OP-14 fact reference with a misspelt parent' => ['OP-14', $op($set('x-ork-policy', ['name' => 'self', 'player' => ['fact' => 'note', 'id' => 'path.player_id', 'field' => 'player_id', 'paernt' => 'path.player_id']]), '/v2/things/{player_id}', 'patch')],
            'OP-14 fact reference used as a parent' => ['OP-14', $op($set('x-ork-policy', ['name' => 'self', 'player' => ['fact' => 'note', 'id' => 'path.player_id', 'field' => 'player_id', 'parent' => ['fact' => 'note', 'id' => 'path.player_id', 'field' => 'player_id']]]), '/v2/things/{player_id}', 'patch')],
            'OP-14 fact reference without a field' => ['OP-14', $op($set('x-ork-policy', ['name' => 'self', 'player' => ['fact' => 'note', 'id' => 'path.player_id']]), '/v2/things/{player_id}', 'patch')],
            'OP-14 fact reference with a non-string id' => ['OP-14', $op($set('x-ork-policy', ['name' => 'self', 'player' => ['fact' => 'note', 'id' => 5, 'field' => 'player_id']]), '/v2/things/{player_id}', 'patch')],
            'OP-06 fact reference whose parent does not resolve' => ['OP-06', $op($set('x-ork-policy', ['name' => 'self', 'player' => ['fact' => 'note', 'id' => 'path.player_id', 'field' => 'player_id', 'parent' => 'path.nope']]), '/v2/things/{player_id}', 'patch')],
            'OP-15 successor names its own operationId' => ['OP-15', $op(static function (array $o): array {
                $o['deprecated'] = true;
                $o['x-ork-successor'] = 'getThing';
                return $o;
            })],
            'OP-15 successor names its own path' => ['OP-15', $op(static function (array $o): array {
                $o['deprecated'] = true;
                $o['x-ork-successor'] = '/v2/things/{player_id}';
                return $o;
            })],
            'OP-15 successor is itself deprecated' => ['OP-15', static function (array $d): array {
                $d['paths']['/v2/things/{player_id}']['get']['deprecated'] = true;
                $d['paths']['/v2/things/{player_id}']['get']['x-ork-successor'] = 'exportThings';
                $d['paths']['/v2/things.csv']['get']['deprecated'] = true;
                $d['paths']['/v2/things.csv']['get']['x-ork-successor'] = 'updateThing';
                return $d;
            }],
            'OP-15 deprecated without a successor' => ['OP-15', $op($set('deprecated', true))],
            'OP-15 successor that is neither an operationId nor a path' => ['OP-15', $op(static function (array $o): array {
                $o['deprecated'] = true;
                $o['x-ork-successor'] = 'noSuchOperation';
                return $o;
            })],
            'OP-15 successor without deprecated' => ['OP-15', $op($set('x-ork-successor', 'updateThing'))],
            'OP-11 verb segment' => ['OP-11', static function (array $d): array {
                $d['paths']['/v2/things/get'] = $d['paths']['/v2/things.csv'];
                $d['paths']['/v2/things/get']['get']['operationId'] = 'getThingsGet';
                return $d;
            }],
            'OP-11 trailing slash' => ['OP-11', static function (array $d): array {
                $d['paths']['/v2/things/'] = $d['paths']['/v2/things.csv'];
                $d['paths']['/v2/things/']['get']['operationId'] = 'getThingsSlash';
                return $d;
            }],
            'OP-11 camel parameter' => ['OP-11', static function (array $d): array {
                $d['paths']['/v2/things/{thingId}'] = ['get' => $d['paths']['/v2/things/{player_id}']['get']];
                $d['paths']['/v2/things/{thingId}']['get']['operationId'] = 'getThingCamel';
                return $d;
            }],
            'PA-01 parameter without description' => ['PA-01', static function (array $d): array {
                unset($d['components']['parameters']['PlayerId']['description']);
                return $d;
            }],
            'PA-01 path parameter not required' => ['PA-01', static function (array $d): array {
                $d['components']['parameters']['PlayerId']['required'] = false;
                return $d;
            }],
            'PA-01 unbound string path parameter' => ['PA-01', static function (array $d): array {
                $d['components']['parameters']['PlayerId']['schema'] = ['type' => 'string', 'maxLength' => 9];
                return $d;
            }],
            'PA-02 unbounded number' => ['PA-02', static function (array $d): array {
                unset($d['components']['parameters']['Limit']['schema']['minimum']);
                return $d;
            }],
            'PA-02 limit over 200' => ['PA-02', static function (array $d): array {
                $d['components']['parameters']['Limit']['schema']['maximum'] = 500;
                return $d;
            }],
            'PA-02 unbounded string' => ['PA-02', $op(static function (array $o): array {
                unset($o['parameters'][2]['schema']['maxLength']);
                return $o;
            }, $csv)],
            'PA-03 denied query parameter' => ['PA-03', $op(static function (array $o): array {
                $o['parameters'][] = ['name' => 'User_ID', 'in' => 'query', 'description' => 'Who.', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 9]];
                return $o;
            }, $csv)],
            'PA-03 denied body property' => ['PA-03', $schema('ThingInput', static function (array $s): array {
                $s['properties']['actorId'] = ['type' => 'integer', 'description' => 'x', 'example' => 1];
                return $s;
            })],
            'PA-04 inline path parameter' => ['PA-04', $op(static function (array $o): array {
                $o['parameters'][0] = ['name' => 'player_id', 'in' => 'path', 'required' => true, 'description' => 'x', 'schema' => ['type' => 'integer']];
                return $o;
            })],
            'PA-04 one name, two shared parameters' => ['PA-04', static function (array $d): array {
                $d['components']['parameters']['OtherPlayerId'] = $d['components']['parameters']['PlayerId'];
                $d['paths']['/v2/things/{player_id}']['patch']['parameters'][0] = ['$ref' => '#/components/parameters/OtherPlayerId'];
                return $d;
            }],
            'PA-05 array without style' => ['PA-05', $op(static function (array $o): array {
                unset($o['parameters'][1]['style']);
                return $o;
            }, $csv)],
            'PA-05 array without maxItems' => ['PA-05', $op(static function (array $o): array {
                unset($o['parameters'][1]['schema']['maxItems']);
                return $o;
            }, $csv)],
            'RB-01 open body' => ['RB-01', $schema('ThingInput', static function (array $s): array {
                unset($s['additionalProperties']);
                return $s;
            })],
            'RB-01 no example' => ['RB-01', $schema('ThingInput', static function (array $s): array {
                unset($s['example']);
                return $s;
            })],
            'RB-02 unsupported keyword' => ['RB-02', $schema('ThingInput', static function (array $s): array {
                $s['properties']['name']['multipleOf'] = 2;
                return $s;
            })],
            'RB-02 oneOf in a request' => ['RB-02', $schema('ThingInput', static function (array $s): array {
                $s['properties']['name'] = ['oneOf' => [['type' => 'string'], ['type' => 'integer']], 'description' => 'x', 'example' => 'a'];
                return $s;
            })],
            'RB-02 pattern outside the subset' => ['RB-02', $schema('ThingInput', static function (array $s): array {
                $s['properties']['name']['pattern'] = '^\\d+$';
                return $s;
            })],
            'RB-02 unknown format' => ['RB-02', $schema('ThingInput', static function (array $s): array {
                $s['properties']['name']['format'] = 'uuid';
                return $s;
            })],
            'RB-03 upload without multipart' => ['RB-03', $op(static function (array $o): array {
                $o['requestBody']['content']['text/plain'] = $o['requestBody']['content']['multipart/form-data'];
                unset($o['requestBody']['content']['multipart/form-data']);
                return $o;
            }, $upload, 'post')],
            'RB-03 upload too large' => ['RB-03', $op($set('x-ork-max-body', Linter::MAX_UPLOAD_BODY + 1), $upload, 'post')],
            'RB-03 upload without a limit' => ['RB-03', $op($unset('x-ork-max-body'), $upload, 'post')],
            'RS-01 no 2xx' => ['RS-01', $op(static function (array $o): array {
                unset($o['responses']['200']);
                return $o;
            })],
            'RS-01 bare data schema instead of an envelope' => ['RS-01', $op(static function (array $o): array {
                $o['responses']['200']['content']['application/json']['schema']['$ref'] = '#/components/schemas/Thing';
                return $o;
            })],
            'RS-01 inline schema' => ['RS-01', $op(static function (array $o): array {
                $o['responses']['200']['content']['application/json']['schema'] = ['type' => 'object'];
                return $o;
            })],
            'RS-01 stream without a media type' => ['RS-01', $op(static function (array $o): array {
                $o['responses']['200']['content'] = ['application/json' => ['schema' => ['type' => 'string']]];
                return $o;
            }, $csv)],
            'RS-01 201 without Location' => ['RS-01', $op(static function (array $o): array {
                unset($o['responses']['201']['headers']);
                return $o;
            }, $post, 'post')],
            'RS-02 inline error response' => ['RS-02', $op(static function (array $o): array {
                $o['responses']['404'] = ['description' => 'Not found'];
                return $o;
            })],
            'RS-02 missing 401' => ['RS-02', $op($dropResponse('401'), $post, 'post')],
            'RS-02 missing 404 for a path parameter' => ['RS-02', $op($dropResponse('404'))],
            'RS-02 missing 422 for a body' => ['RS-02', $op($dropResponse('422'), $post, 'post')],
            'RS-03 idempotent without the header' => ['RS-03', $op(static function (array $o): array {
                array_pop($o['parameters']);
                return $o;
            }, $post, 'post')],
            'RS-03 idempotent without 409' => ['RS-03', $op($dropResponse('409'), $post, 'post')],
            'RS-03 if-match without 428' => ['RS-03', $op($dropResponse('428'), '/v2/things/{player_id}', 'patch')],
            'RS-03 if-match without the header' => ['RS-03', $op(static function (array $o): array {
                array_pop($o['parameters']);
                return $o;
            }, '/v2/things/{player_id}', 'patch')],
            'SC-01 no description' => ['SC-01', $thingProp('name', $unset('description'))],
            'SC-01 no type' => ['SC-01', $thingProp('name', $unset('type'))],
            'SC-01 no example' => ['SC-01', $thingProp('name', $unset('example'))],
            'SC-02 no visibility' => ['SC-02', $thingProp('name', $unset('x-ork-visibility'))],
            'SC-02 unknown visibility' => ['SC-02', $thingProp('name', $set('x-ork-visibility', 'staff'))],
            'SC-03 password in a response' => ['SC-03', $schema('Thing', static function (array $s): array {
                $s['properties']['password'] = ['type' => 'string', 'description' => 'x', 'example' => 'x', 'x-ork-visibility' => 'admin'];
                return $s;
            })],
            'SC-04 lower-case name' => ['SC-04', static function (array $d): array {
                $d['components']['schemas']['thing'] = $d['components']['schemas']['ThingInput'];
                return $d;
            }],
            'SC-04 names that differ only by case' => ['SC-04', static function (array $d): array {
                $d['components']['schemas']['THING'] = $d['components']['schemas']['ThingInput'];
                return $d;
            }],
            'SC-04 inline object in a response' => ['SC-04', $schema('Thing', static function (array $s): array {
                $s['properties']['inner'] = ['type' => 'object', 'description' => 'x', 'x-ork-visibility' => 'authenticated', 'properties' => ['a' => ['type' => 'string', 'description' => 'x', 'example' => 'a', 'x-ork-visibility' => 'authenticated']]];
                return $s;
            })],
            'SC-05 public property not required' => ['SC-05', $schema('Thing', static function (array $s): array {
                $s['required'] = ['thing_id'];
                return $s;
            })],
            'SC-05 officer property required' => ['SC-05', $schema('Thing', static function (array $s): array {
                $s['required'][] = 'email';
                return $s;
            })],
            'SC-06 anyOf' => ['SC-06', $thingProp('name', static function (array $p): array {
                unset($p['type']);
                $p['anyOf'] = [['type' => 'string'], ['type' => 'integer']];
                return $p;
            })],
            'SC-06 oneOf that is not a nullable reference' => ['SC-06', $thingProp('parent', static function (array $p): array {
                $p['oneOf'] = [['$ref' => '#/components/schemas/Problem'], ['$ref' => '#/components/schemas/Thing']];
                return $p;
            })],
            'SC-06 nullable reference with a third branch' => ['SC-06', $thingProp('parent', static function (array $p): array {
                $p['oneOf'][] = ['type' => 'string'];
                return $p;
            })],
            'SC-06 allOf' => ['SC-06', $schema('ThingUpload', static fn (array $s): array => $s + ['allOf' => [['type' => 'object']]])],
            'SC-06 enum value shape' => ['SC-06', $thingProp('kind', $set('enum', ['Red One']))],
            'DOC-02 version' => ['DOC-02', static function (array $d): array {
                $d['info']['version'] = '1.0.0';
                return $d;
            }],
            'MAP-01 shape' => ['MAP-01', $op($set('x-ork-replaces', ['Player.Get']))],
            'MAP-01 repeat' => ['MAP-01', $op($set('x-ork-replaces', ['Player/GetPlayer', 'Player/GetPlayer']))],
        ];
    }

    #[DataProvider('failing')]
    public function testRuleRejects(string $rule, callable $mutate): void
    {
        $doc = $mutate(self::baseline());
        $this->assertContains($rule, self::rules($doc), Linter::format(Linter::lint($doc, self::handlers())));
    }

    public function testEveryRuleOfTheStandardHasAFailingFixture(): void
    {
        $standard = (string) file_get_contents(dirname(__DIR__, 4) . '/docs/api-v2/plan/04-standards.md');
        preg_match_all('/^\| ((?:OP|PA|RB|RS|SC|DOC|MAP)-\d\d) \|/m', $standard, $m);
        $covered = array_map(static fn (array $case): string => $case[0], self::failing());
        $covered = array_merge($covered, ['OP-12', 'DOC-01', 'DOC-03']); // the three with their own tests below
        $covered[] = 'OP-17'; // Linter::sourceTags, over the scanned document: NavManifestTest
        foreach ($m[1] as $rule) {
            $this->assertContains($rule, $covered, "$rule has no failing fixture");
        }
    }

    private const SELF_THING = ['name' => 'self', 'player' => 'path.player_id'];

    /** The baseline with a path that serves players and parks, its policy and scope chosen by the type. */
    private static function byType(array $policies): callable
    {
        return static function (array $d) use ($policies): array {
            $op = $d['paths']['/v2/things/{player_id}']['patch'];
            $op['operationId'] = 'updateTypedThing';
            $op['parameters'][] = ['$ref' => '#/components/parameters/ThingType'];
            $d['components']['parameters']['ThingType'] = ['name' => 'thing_type', 'in' => 'path', 'required' => true, 'description' => 'The kind of thing.', 'schema' => ['type' => 'string', 'enum' => ['player', 'park']]];
            $op['x-ork-policy'] = ['by' => 'path.thing_type', 'when' => $policies];
            $op['x-ork-scope'] = ['by' => 'path.thing_type', 'when' => ['player' => 'players:write', 'park' => 'org:write']];
            $d['paths']['/v2/typed/{thing_type}/{player_id}'] = ['patch' => $op];
            return $d;
        };
    }

    public function testRulesChosenByAPathTypePass(): void
    {
        $doc = self::byType(['player' => self::SELF_THING, 'park' => ['name' => 'park', 'id' => 'path.player_id', 'role' => 'edit']])(self::baseline());
        $handlers = self::handlers() + ['updateTypedThing' => [self::H, 'ok']];
        $this->assertSame('', Linter::format(Linter::lint($doc, $handlers)));
        $op = $doc['paths']['/v2/typed/{thing_type}/{player_id}']['patch'];
        $this->assertStringContainsString('by `thing_type`. `player`: `players:write`. `park`: `org:write`', SpecWriter::accessLine($op, 'patch'));
    }

    public function testValidPolicyArgumentsAndSuccessorsPass(): void
    {
        $doc = self::baseline();
        $doc['paths']['/v2/things/{player_id}']['patch']['x-ork-policy'] = ['any' => [
            ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit'],
            ['name' => 'self', 'player' => ['fact' => 'note', 'id' => 'path.player_id', 'field' => 'player_id']],
        ]];
        $doc['paths']['/v2/things/{player_id}']['get']['deprecated'] = true;
        $doc['paths']['/v2/things/{player_id}']['get']['x-ork-successor'] = 'updateThing';
        $doc['paths']['/v2/things.csv']['get']['deprecated'] = true;
        $doc['paths']['/v2/things.csv']['get']['x-ork-successor'] = '/v2/things/{player_id}';
        $this->assertSame('', Linter::format(Linter::lint($doc, self::handlers())));
    }

    public function testSelfDecidingPoliciesAndTheOptionalBearerFormPass(): void
    {
        $three = [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]];
        $doc = self::baseline();
        $get = &$doc['paths']['/v2/things/{player_id}']['get'];
        $get['security'] = $three;
        $get['x-ork-actor-adds'] = 'the response also lists the drafts the caller manages';
        $this->assertSame('', Linter::format(Linter::lint($doc, self::handlers())), 'public, three-element form with the annotation');

        foreach ([[[], ['orkKey' => []]], $three] as $security) {
            $doc = self::baseline();
            $get = &$doc['paths']['/v2/things/{player_id}']['get'];
            $get['x-ork-policy'] = ['name' => 'calendar_item.view', 'item' => 'path.player_id'];
            $get['security'] = $security;
            count($security) === 3 && $get['x-ork-actor-adds'] = 'private fields';
            unset($get['x-ork-cache']);
            $get['responses'] += ['401' => ['$ref' => '#/components/responses/Problem401'], '403' => ['$ref' => '#/components/responses/Problem403']];
            $this->assertSame('', Linter::format(Linter::lint($doc, self::handlers())), 'calendar_item.view, scope public, ' . count($security) . ' entries');
        }
    }

    /** A policy that decides for itself needs no 401/403 declared (the route cannot produce them). */
    public function testSelfDecidingPoliciesNeedNoAuthResponses(): void
    {
        foreach ([['name' => 'calendar_item.view', 'item' => 'path.player_id'], ['name' => 'link_token', 'token' => 'path.player_id']] as $policy) {
            $doc = self::baseline();
            $get = &$doc['paths']['/v2/things/{player_id}']['get'];
            $get['x-ork-policy'] = $policy;
            $get['security'] = [[], ['orkKey' => []]];
            unset($get['x-ork-cache'], $get['x-ork-replaces']);
            $this->assertNotContains('RS-02', self::rules($doc), json_encode($policy) . "\n" . Linter::format(Linter::lint($doc, self::handlers())));
        }
        // a combinator of self-deciding leaves still decides for itself; one that includes an actor policy does not
        $doc = self::baseline();
        $post = &$doc['paths']['/v2/things/{player_id}/notes']['post'];
        unset($post['responses']['401'], $post['responses']['403']);
        $this->assertContains('RS-02', self::rules($doc), 'an any(self, admin) route still needs 401 and 403');
    }

    /** A document whose getThing is a list with declared extra meta, as the build publishes it. */
    private static function withListMeta(array $declared): array
    {
        $doc = self::baseline();
        $get = &$doc['paths']['/v2/things/{player_id}']['get'];
        $get['x-ork-list-meta'] = $declared;
        $get['responses']['200']['content']['application/json']['schema'] = ['allOf' => [
            ['$ref' => '#/components/schemas/ThingListEnvelope'],
            ['type' => 'object', 'properties' => ['meta' => ['type' => 'object', 'properties' => $declared]]],
        ]];
        return $doc;
    }

    /** @return array<string, array{0: array}> */
    public static function badListMeta(): array
    {
        $ok = ['type' => 'boolean', 'description' => 'True when the list was cut.', 'example' => true];
        return [
            'reserved key' => [['count' => $ok]],
            'camelCase key' => [['noPrefs' => $ok]],
            'no type' => [['truncated' => ['description' => $ok['description'], 'example' => true]]],
            'unknown type' => [['truncated' => ['type' => 'bool'] + $ok]],
            'no description' => [['truncated' => ['type' => 'boolean', 'example' => true]]],
            'no example' => [['truncated' => ['type' => 'boolean', 'description' => $ok['description']]]],
            'null example on a non-null type' => [['truncated' => ['example' => null] + $ok]],
            'a list, not an object' => [[$ok]],
        ];
    }

    public function testDeclaredListMetaPasses(): void
    {
        $declared = [
            'truncated' => ['type' => 'boolean', 'description' => 'True when the list was cut.', 'example' => true],
            'unread' => ['type' => ['integer', 'null'], 'description' => 'Unread items for the caller.', 'example' => null],
        ];
        $this->assertSame('', Linter::format(Linter::lint(self::withListMeta($declared), self::handlers())));
    }

    #[DataProvider('badListMeta')]
    public function testBadListMetaIsRejected(array $declared): void
    {
        $doc = self::withListMeta($declared);
        $this->assertContains('RS-01', self::rules($doc), Linter::format(Linter::lint($doc, self::handlers())));
    }

    public function testListMetaAndItsPublishedShapeMustAgree(): void
    {
        $declared = ['truncated' => ['type' => 'boolean', 'description' => 'True when the list was cut.', 'example' => true]];
        $doc = self::withListMeta($declared);
        unset($doc['paths']['/v2/things/{player_id}']['get']['x-ork-list-meta']);
        $this->assertContains('RS-01', self::rules($doc), 'a hand-written allOf');
        $doc = self::withListMeta($declared);
        $doc['paths']['/v2/things/{player_id}']['get']['responses']['200']['content']['application/json']['schema'] = ['$ref' => '#/components/schemas/ThingListEnvelope'];
        $this->assertContains('RS-01', self::rules($doc), 'a declaration the response does not carry');
        $doc = self::withListMeta($declared);
        $doc['paths']['/v2/things/{player_id}']['get']['responses']['200']['content']['application/json']['schema']['allOf'][0]['$ref'] = '#/components/schemas/ThingEnvelope';
        $this->assertContains('RS-01', self::rules($doc), 'extra meta on a single-resource envelope');
    }

    public function testHandlerRules(): void
    {
        $h = self::handlers();
        $this->assertSame([], Linter::lint(self::baseline(), $h));
        $h['getThing'] = [self::H, 'wrongArgs'];
        $this->assertSame(['OP-12'], self::rules(self::baseline(), $h));
        $h['getThing'] = [self::H, 'isStatic'];
        $this->assertSame(['OP-12'], self::rules(self::baseline(), $h));
        $h['getThing'] = [self::H, 'missing'];
        $this->assertSame(['OP-12'], self::rules(self::baseline(), $h));
        unset($h['getThing']);
        $this->assertSame(['OP-12'], self::rules(self::baseline(), $h));
    }

    public function testPublicMethodWithoutAnOperationIsAnError(): void
    {
        $dir = sys_get_temp_dir() . '/f19-resources-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $ns = 'Tests\\Unit\\Api\\Spec\\Tmp' . bin2hex(random_bytes(3));
        file_put_contents($dir . '/StrayResource.php', "<?php\nnamespace $ns;\nfinal class StrayResource\n{\n    public function __construct() {}\n    public function stray(): void {}\n    private function helper(): void {}\n}\n");
        try {
            require_once $dir . '/StrayResource.php';
            $violations = Linter::lint(self::baseline(), self::handlers(), $dir, $ns);
            $this->assertSame(['DOC-01'], array_unique(array_column($violations, 'rule')));
            $this->assertStringContainsString('StrayResource::stray', $violations[0]['where']);
            $this->assertCount(1, $violations);
        } finally {
            unlink($dir . '/StrayResource.php');
            rmdir($dir);
        }
    }

    public function testNeverStoreNamesCannotDriftFromTheSpec(): void
    {
        $this->assertSame([], Linter::lint(self::baseline(), self::handlers()), 'reserved and absent names are accepted');

        // A session operation whose id is not in NEVER_STORE would be stored by the idempotency middleware.
        $doc = self::baseline();
        $doc['paths']['/v2/sessions']['post'] = $doc['paths']['/v2/things/{player_id}/notes']['post'];
        $doc['paths']['/v2/sessions']['post']['operationId'] = 'openSession';
        unset($doc['paths']['/v2/sessions']['post']['parameters'][0], $doc['paths']['/v2/sessions']['post']['responses']['404']);
        $doc['paths']['/v2/sessions']['post']['parameters'] = array_values($doc['paths']['/v2/sessions']['post']['parameters']);
        $h = self::handlers() + ['openSession' => [self::H, 'ok']];
        $violations = Linter::lint($doc, $h);
        $this->assertContains('DOC-03', array_column($violations, 'rule'));

        $doc['paths']['/v2/sessions']['post']['operationId'] = 'createSession';
        $this->assertNotContains('DOC-03', array_column(Linter::lint($doc, ['createSession' => [self::H, 'ok']] + self::handlers()), 'rule'));
    }

    public function testEveryNeverStoreNameIsAccountedFor(): void
    {
        foreach (Idempotency::NEVER_STORE as $name) {
            $this->assertContains($name, Linter::RESERVED_NEVER_STORE, "$name must be reserved until it is a compiled operation id");
        }
    }

    public function testNullableReferenceAgreesWithTheCompiler(): void
    {
        $compiler = new SchemaCompiler(['X' => ['type' => 'object', 'properties' => []]]);
        $shapes = [
            'exact' => [['oneOf' => [['$ref' => '#/components/schemas/X'], ['type' => 'null']], 'x-ork-visibility' => 'public'], true],
            'reversed' => [['oneOf' => [['type' => 'null'], ['$ref' => '#/components/schemas/X']]], false],
            'three' => [['oneOf' => [['$ref' => '#/components/schemas/X'], ['type' => 'null'], ['type' => 'string']]], false],
            'nullable beside' => [['oneOf' => [['$ref' => '#/components/schemas/X'], ['type' => 'null']], 'nullable' => true], false],
            'anyOf' => [['anyOf' => [['$ref' => '#/components/schemas/X'], ['type' => 'null']]], false],
        ];
        foreach ($shapes as $label => [$schema, $isNullableRef]) {
            $doc = self::baseline();
            $doc['components']['schemas']['Thing']['properties']['parent'] = $schema + ['description' => 'Parent.'];
            $doc['components']['schemas']['X'] = ['type' => 'object', 'description' => 'x', 'properties' => []];
            $sc06 = array_filter(Linter::lint($doc, self::handlers()), static fn (array $v): bool => $v['rule'] === 'SC-06');
            $this->assertSame($isNullableRef, $sc06 === [], "$label: the linter and the compiler must agree");
            $this->assertSame($isNullableRef, $compiler->nullableRef($schema) !== null, $label);
        }
    }

    public function testGeneratedAccessLineDoesNotCountTowardsTheDescription(): void
    {
        $doc = self::baseline();
        $op = &$doc['paths']['/v2/things/{player_id}']['get'];
        $op['description'] .= "\n\n" . SpecWriter::accessLine($op, 'get');
        $this->assertSame([], Linter::lint($doc, self::handlers()));
    }

    public function testViolationsAreReportedTogetherAndFormatted(): void
    {
        $doc = self::baseline();
        unset($doc['paths']['/v2/things/{player_id}']['get']['summary'], $doc['paths']['/v2/things/{player_id}']['get']['x-ork-cost']);
        $violations = Linter::lint($doc, self::handlers());
        $this->assertCount(2, $violations);
        $text = Linter::format($violations);
        $this->assertStringContainsString('OP-02 GET /v2/things/{player_id} (getThing): summary', $text);
        $this->assertStringContainsString('OP-08 GET /v2/things/{player_id} (getThing)', $text);
    }
}
