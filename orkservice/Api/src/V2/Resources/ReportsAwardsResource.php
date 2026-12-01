<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\ReportSupport as RS;

/**
 * Reports family, aggregate reports B, the signed-in player lists (catalog section 13, R-13.1 and R-13.2). Each is a thin
 * wrapper over the real `Report` method (P2-21): only ints reach it, an empty or failed legacy answer is an empty list
 * (never the legacy text), the policy runs before the server cache (U-P2-1), and the compute runs under the report
 * semaphore (P2-35). Persona is public; the rest of a person's row is authenticated. Rows are capped at 2000 with
 * `meta.truncated`.
 */
final class ReportsAwardsResource
{
    private const TTL = 600;

    #[OA\Get(
        path: '/v2/reports/class-masters',
        operationId: 'listReportsClassMasters',
        summary: 'List class masters and paragons',
        description: 'Returns the active players (and Legends) holding a Master or Paragon award, optionally of one kingdom (and its counted principalities) or one park, '
            . 'ordered by kingdom, park and persona. With no scope it lists every kingdom, cut at 2000 rows (`meta.truncated`). Names individual players, so a signed-in caller is required. '
            . 'Charged 5; the result is cached on the server for 10 minutes.',
        tags: ['Reports'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only players of this kingdom (and its counted principalities). Not with park_id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Only players of this park. Not with kingdom_id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The class masters.', content: new OA\JsonContent(ref: '#/components/schemas/ReportClassMasterListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'reports:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 5, 'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the report held more rows than the 2000-row cap and was cut; narrow it with kingdom_id or park_id.', 'example' => false]], 'ork-replaces' => ['Report/ClassMasters']]
    )]
    public function classMasters(Request $request, Context $ctx): Result
    {
        [$k, $p] = RS::scope($request->input['query']);
        $res = RS::run($ctx, ['kingdom_id' => $k, 'park_id' => $p], self::TTL, fn (): array => array_map(
            static fn (array $r): array => [
                'player_id' => (int) $r['MundaneId'],
                'persona' => (string) $r['Persona'],
                'park_id' => RS::id($r['ParkId'] ?? null),
                'park_name' => RS::text($r['ParkName'] ?? null),
                'kingdom_id' => RS::id($r['KingdomId'] ?? null),
                'kingdom_name' => RS::text($r['KingdomName'] ?? null),
                'award_name' => (string) $r['AwardName'],
                'rank' => (int) ($r['Rank'] ?? 0),
                'date' => RS::date($r['Date'] ?? null),
                'last_attended' => RS::date($r['LastAttended'] ?? null),
                'suspended' => (int) ($r['Suspended'] ?? 0) === 1,
                'is_legend' => (int) ($r['IsLegend'] ?? 0) === 1,
            ],
            RS::legacyRows($ctx->domain(\Report::class)->ClassMasters(['KingdomId' => $k, 'ParkId' => $p]), 'Awards')
        ));

        return self::list($res, 'ReportClassMaster');
    }

    #[OA\Get(
        path: '/v2/reports/crown-qualified',
        operationId: 'listReportsCrownQualified',
        summary: 'List crown-qualified players of a kingdom',
        description: 'Returns the players of one kingdom (and its counted principalities) whose kingdom and ducal crown points reach the crown-qualified threshold '
            . '(4 kingdom points, or 6 combined or ducal points), with the points. Legends are not listed. Names individual players, so a signed-in caller is required. '
            . 'Charged 5; the result is cached on the server for 10 minutes.',
        tags: ['Reports'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: true, description: 'The kingdom to report on.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The crown-qualified players.', content: new OA\JsonContent(ref: '#/components/schemas/ReportCrownQualifiedListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'reports:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 5, 'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the report held more rows than the 2000-row cap and was cut.', 'example' => false]], 'ork-replaces' => ['Report/CrownQualed']]
    )]
    public function crownQualified(Request $request, Context $ctx): Result
    {
        $k = (int) $request->input['query']['kingdom_id'];
        $res = RS::run($ctx, ['kingdom_id' => $k], self::TTL, function () use ($ctx, $k): array {
            // CrownQualed answers false for an invalid id (never here: the schema bounds it) and the usual status otherwise.
            return array_map(static fn (array $r): array => [
                'player_id' => (int) $r['MundaneId'],
                'persona' => (string) $r['Persona'],
                'kingdom_points' => (int) ($r['KingdomPoints'] ?? 0),
                'ducal_points' => (int) ($r['DucalPoints'] ?? 0),
                'award_name' => (string) ($r['AwardName'] ?? ''),
            ], RS::legacyRows($ctx->domain(\Report::class)->CrownQualed($k), 'Awards'));
        });

        return self::list($res, 'ReportCrownQualified');
    }

    #[OA\Get(
        path: '/v2/reports/guilds',
        operationId: 'listReportsGuilds',
        summary: 'List class (guild) attendance of a kingdom or park',
        description: 'Returns, for each player and class, how many sign-ins in that class a kingdom\'s (and its counted principalities\') or one park\'s unsuspended players have in the last `months` months, '
            . 'keeping those with at least `min_attendance`. A scope is required, as on the website. Cut at 2000 rows (`meta.truncated`). Names individual players, so a signed-in caller is required. '
            . 'Charged 5; the result is cached on the server for 10 minutes.',
        tags: ['Reports'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'The kingdom to report on. Exactly one of kingdom_id and park_id is required.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'The park to report on. Exactly one of kingdom_id and park_id is required.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'months', in: 'query', required: false, description: 'How many months back to count.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 24, default: 6, example: 6)),
            new OA\Parameter(name: 'min_attendance', in: 'query', required: false, description: 'Fewest sign-ins in a class for a player to be listed.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 1, example: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The class attendance rows.', content: new OA\JsonContent(ref: '#/components/schemas/ReportGuildEntryListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'reports:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 5, 'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the report held more rows than the 2000-row cap and was cut.', 'example' => false]], 'ork-replaces' => ['Report/Guilds']]
    )]
    public function guilds(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        [$k, $p] = RS::scope($q);
        if ($k === 0 && $p === 0) {
            throw RS::invalid('kingdom_id', 'Give kingdom_id or park_id.');
        }
        $months = (int) ($q['months'] ?? 6);
        $min = (int) ($q['min_attendance'] ?? 1);
        $res = RS::run($ctx, ['kingdom_id' => $k, 'park_id' => $p, 'months' => $months, 'min' => $min], self::TTL, fn (): array => array_map(
            static fn (array $r): array => [
                'player_id' => (int) $r['MundaneId'],
                'persona' => (string) $r['Persona'],
                'park_id' => RS::id($r['ParkId'] ?? null),
                'park_name' => RS::text($r['ParkName'] ?? null),
                'kingdom_id' => RS::id($r['KingdomId'] ?? null),
                'kingdom_name' => RS::text($r['KingdomName'] ?? null),
                'class_id' => (int) $r['ClassId'],
                'class_name' => (string) $r['ClassName'],
                'attendance_count' => (int) $r['AttendanceCount'],
            ],
            // Every key is passed with a typed value: MundaneId 0 (no player filter), PerWeeks 0, PerMonths 1 (the website's call).
            RS::legacyRows($ctx->domain(\Report::class)->Guilds([
                'KingdomId' => $k, 'ParkId' => $p, 'MundaneId' => 0, 'PerWeeks' => 0, 'PerMonths' => 1,
                'Periods' => $months, 'MinimumAttendanceRequirement' => $min,
            ]), 'Guilds')
        ));

        return self::list($res, 'ReportGuildEntry');
    }

    #[OA\Get(
        path: '/v2/reports/heraldry',
        operationId: 'listReportsHeraldry',
        summary: 'List heraldry of players, parks, kingdoms, units or events',
        description: 'Returns the name and heraldry image of every player (not suspended), park (not retired), kingdom, unit or published event, by `type`. `show` picks those with heraldry (default), all, or those still missing it. '
            . '`kingdom_id` and `park_id` narrow players, parks and events (`park_id` not kingdoms; neither for units); any other combination is a 422. Players are listed by persona, so `type=player` needs a signed-in caller and a scope; '
            . 'the other types are open to any key. Cut at 2000 rows (`meta.truncated`). Charged 5; cached on the server for 10 minutes, and publicly for 10 minutes when the caller has no token.',
        tags: ['Reports'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'type', in: 'query', required: true, description: 'What to list.', schema: new OA\Schema(type: 'string', enum: ['player', 'park', 'kingdom', 'unit', 'event'], example: 'park')),
            new OA\Parameter(name: 'show', in: 'query', required: false, description: 'Which rows: those with heraldry, all, or those without.', schema: new OA\Schema(type: 'string', enum: ['with', 'all', 'missing'], default: 'with', example: 'with')),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only of this kingdom (players, parks, kingdoms, events).', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Only of this park (players, parks, events).', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The heraldry rows.', content: new OA\JsonContent(ref: '#/components/schemas/ReportHeraldryEntryListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => 600, 'ork-person-level' => false, 'ork-actor-adds' => 'the player list (type=player), which needs a signed-in caller', 'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the report held more rows than the 2000-row cap and was cut.', 'example' => false]], 'ork-replaces' => ['Report/HeraldryReport']]
    )]
    public function heraldry(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $type = (string) $q['type'];
        $show = (string) ($q['show'] ?? 'with');
        [$k, $p] = RS::scope($q);
        $data = $ctx->domain(\ApiDataReports::class);
        $scopes = $data->heraldry_scopes($type);
        if ($k > 0 && !in_array('kingdom_id', $scopes, true)) {
            throw RS::invalid('kingdom_id', 'kingdom_id does not apply to type ' . $type . '.');
        }
        if ($p > 0 && !in_array('park_id', $scopes, true)) {
            throw RS::invalid('park_id', 'park_id does not apply to type ' . $type . '.');
        }
        if ($type === 'player') {
            // Player personas are members-only on the website (U-P2-1): the policy first, then the cache.
            $ctx->authorize(['name' => 'authenticated']);
            if ($k === 0 && $p === 0) {
                throw RS::invalid('kingdom_id', 'The player list needs kingdom_id or park_id.');
            }
        }
        $res = RS::run($ctx, ['type' => $type, 'show' => $show, 'kingdom_id' => $k, 'park_id' => $p], self::TTL, fn (): array => $data->heraldry_rows($type, $show, $k, $p, RS::MAX_ROWS + 1));

        return self::list($res, 'ReportHeraldryEntry');
    }

    #[OA\Get(
        path: '/v2/reports/reeve-qualified',
        operationId: 'listReportsReeveQualified',
        summary: 'List reeve-qualified players',
        description: 'Returns the unsuspended, non-Legend players whose reeve qualification has not expired, optionally of one kingdom (and its counted principalities) or one park, '
            . 'with the date it runs to. With no scope it lists every kingdom, cut at 2000 rows (`meta.truncated`). Names individual players, so a signed-in caller is required. '
            . 'Charged 5; the result is cached on the server for 10 minutes.',
        tags: ['Reports'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only players of this kingdom (and its counted principalities). Not with park_id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Only players of this park. Not with kingdom_id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The reeve-qualified players.', content: new OA\JsonContent(ref: '#/components/schemas/ReportQualifiedPlayerListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'reports:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 5, 'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the report held more rows than the 2000-row cap and was cut; narrow it with kingdom_id or park_id.', 'example' => false]], 'ork-replaces' => ['Report/GetReeveQualified']]
    )]
    public function reeveQualified(Request $request, Context $ctx): Result
    {
        return $this->qualified($request, $ctx, 'GetReeveQualified', 'ReeveQualified', 'ReeveQualifiedUntil');
    }

    #[OA\Get(
        path: '/v2/reports/corpora-qualified',
        operationId: 'listReportsCorporaQualified',
        summary: 'List corpora-qualified players',
        description: 'Returns the unsuspended, non-Legend players whose corpora qualification has not expired, optionally of one kingdom (and its counted principalities) or one park, '
            . 'with the date it runs to. With no scope it lists every kingdom, cut at 2000 rows (`meta.truncated`). Names individual players, so a signed-in caller is required. '
            . 'Charged 5; the result is cached on the server for 10 minutes.',
        tags: ['Reports'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only players of this kingdom (and its counted principalities). Not with park_id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Only players of this park. Not with kingdom_id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The corpora-qualified players.', content: new OA\JsonContent(ref: '#/components/schemas/ReportQualifiedPlayerListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'reports:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 5, 'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the report held more rows than the 2000-row cap and was cut; narrow it with kingdom_id or park_id.', 'example' => false]], 'ork-replaces' => ['Report/GetCorporaQualified']]
    )]
    public function corporaQualified(Request $request, Context $ctx): Result
    {
        return $this->qualified($request, $ctx, 'GetCorporaQualified', 'CorporaQualified', 'CorporaQualifiedUntil');
    }

    /** Shared by reeve and corpora: same query shape and the same row. */
    private function qualified(Request $request, Context $ctx, string $method, string $key, string $untilKey): Result
    {
        [$k, $p] = RS::scope($request->input['query']);
        $res = RS::run($ctx, ['kingdom_id' => $k, 'park_id' => $p], self::TTL, fn (): array => array_map(
            static fn (array $r): array => [
                'player_id' => (int) $r['MundaneId'],
                'persona' => (string) $r['Persona'],
                'park_id' => RS::id($r['ParkId'] ?? null),
                'park_name' => RS::text($r['ParkName'] ?? null),
                'kingdom_id' => RS::id($r['KingdomId'] ?? null),
                'kingdom_name' => RS::text($r['KingdomName'] ?? null),
                'qualified_until' => RS::date($r[$untilKey] ?? null),
            ],
            RS::legacyRows($ctx->domain(\Report::class)->$method(['KingdomId' => $k, 'ParkId' => $p]), $key)
        ));

        return self::list($res, 'ReportQualifiedPlayer');
    }

    /** @param array{rows:array<int,array<string,mixed>>,truncated:bool} $res */
    private static function list(array $res, string $schema): Result
    {
        return Result::collection($res['rows'], $schema, null, static fn (): Subject => Subject::none(), ['count' => count($res['rows']), 'truncated' => $res['truncated']]);
    }
}
