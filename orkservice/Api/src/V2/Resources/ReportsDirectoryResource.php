<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Cursor;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\Kernel\Tier;
use Ork\Api\RateLimit\Limits;
use Ork\Api\V2\Support\ReportSupport as RS;

/**
 * Reports family, aggregate reports B, part 2 (catalog section 13, R-13.2): closest-parks and unit-summary (keyless,
 * cached), player-awards (keyset pages over a new bound query) and custom-awards (signed-in). Same rules as
 * ReportsAwardsResource: policy before cache, compute under the report semaphore, legacy text never copied.
 */
final class ReportsDirectoryResource
{
    private const TTL = 600;
    private const MAX_LADDER_FLOOR = 7;

    #[OA\Get(
        path: '/v2/reports/closest-parks',
        operationId: 'listReportsClosestParks',
        summary: 'List the parks closest to a park',
        description: 'Returns the 25 active parks nearest to the given park, nearest first, with the great-circle distance in miles. '
            . 'A park with no geocoded location has none. `meta.origin_park` is the given park\'s name. Anyone may call it. Charged 5; cached on the server for 10 minutes.',
        tags: ['Reports'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'park_id', in: 'query', required: true, description: 'The park to measure from.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The nearest parks.', content: new OA\JsonContent(ref: '#/components/schemas/ReportClosestParkListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => 600, 'ork-person-level' => false, 'ork-list-meta' => ['origin_park' => ['type' => ['string', 'null'], 'description' => 'Name of the park the distances are from.', 'example' => 'Dragonspire']], 'ork-replaces' => ['Report/GetClosestParks']]
    )]
    public function closestParks(Request $request, Context $ctx): Result
    {
        $id = (int) $request->input['query']['park_id'];
        $res = RS::runObject($ctx, ['park_id' => $id], self::TTL, function () use ($ctx, $id): array {
            $r = $ctx->domain(\Report::class)->GetClosestParks(['ParkId' => $id]);
            $out = [
                'origin' => is_array($r) && isset($r['OriginPark']) ? (string) $r['OriginPark'] : null,
                'rows' => array_map(static fn (array $p): array => [
                    'park_id' => (int) $p['ParkId'],
                    'park_name' => (string) $p['ParkName'],
                    'kingdom_id' => RS::id($p['KingdomId'] ?? null),
                    'kingdom_name' => RS::text($p['KingdomName'] ?? null),
                    'city' => RS::text($p['City'] ?? null),
                    'province' => RS::text($p['Province'] ?? null),
                    'miles' => (float) ($p['Miles'] ?? 0),
                ], is_array($r) && is_array($r['Parks'] ?? null) ? array_values($r['Parks']) : []),
            ];
            // No origin means an unknown park or a failed query, which the legacy method cannot tell apart: answer 404 but never cache it.
            return $out['origin'] === null ? RS::uncached($out) : $out;
        });
        if ($res['origin'] === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Park not found');
        }

        return Result::collection($res['rows'], 'ReportClosestPark', null, static fn (): Subject => Subject::none(), ['count' => count($res['rows']), 'origin_park' => $res['origin']]);
    }

    #[OA\Get(
        path: '/v2/reports/unit-summary',
        operationId: 'listReportsUnitSummary',
        summary: 'List the largest units',
        description: 'Returns the largest units by roster size, optionally only those with members in one kingdom (and its counted principalities) or one park, of the chosen kinds. '
            . 'Retired units are left out unless `include_retired`. At most `limit` units (default 100). The unit list never names a member other than the active captains and lords. '
            . 'Anyone may call it. Charged 5; cached on the server for 10 minutes.',
        tags: ['Reports'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only units with members in this kingdom (and its counted principalities). Not with park_id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Only units with members in this park. Not with kingdom_id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'type', in: 'query', required: false, description: 'Which kind of unit to list.', schema: new OA\Schema(type: 'string', enum: ['all', 'company', 'household', 'event'], default: 'all', example: 'company')),
            new OA\Parameter(name: 'include_retired', in: 'query', required: false, description: 'Also list retired units.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
            new OA\Parameter(name: 'limit', in: 'query', required: false, description: 'Most units to return (the route is not paginated).', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 200, default: 100, example: 100)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The units, largest first.', content: new OA\JsonContent(ref: '#/components/schemas/ReportUnitSummaryListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => 600, 'ork-person-level' => false, 'ork-replaces' => ['Report/UnitSummary']]
    )]
    public function unitSummary(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        [$k, $p] = RS::scope($q);
        $type = (string) ($q['type'] ?? 'all');
        $retired = (bool) ($q['include_retired'] ?? false);
        $limit = (int) ($q['limit'] ?? 100);
        $res = RS::run($ctx, ['kingdom_id' => $k, 'park_id' => $p, 'type' => $type, 'retired' => $retired, 'limit' => $limit], self::TTL, function () use ($ctx, $k, $p, $type, $retired, $limit): array {
            // The fast roster-size path (TopBySize): the website's default list. Every key is passed with a typed value;
            // no free text (Name) and no MundaneId, whose row would add one arbitrary member's persona.
            $r = $ctx->domain(\Report::class)->UnitSummary([
                'KingdomId' => $k, 'ParkId' => $p, 'EventId' => 0, 'MundaneId' => 0,
                'IncludeCompanies' => $type === 'all' || $type === 'company' ? 1 : 0,
                'IncludeHouseHolds' => $type === 'all' || $type === 'household' ? 1 : 0,
                'IncludeEvents' => $type === 'all' || $type === 'event' ? 1 : 0,
                'IncludeRetired' => $retired ? 1 : 0, 'ActiveOnly' => 0, 'Lightweight' => 0, 'TopBySize' => 1, 'Limit' => $limit,
                'Name' => '', 'OrderBy' => 'u.name',
            ]);

            $units = is_array($r) && is_array($r['Units'] ?? null) ? array_values($r['Units']) : [];
            if ($units === []) {
                RS::uncached([]); // an empty roster list and a failed query look the same: never cached
            }

            return array_map(static fn (array $u): array => [
                'unit_id' => (int) $u['UnitId'],
                'type' => strtolower((string) $u['Type']),
                'name' => (string) $u['Name'],
                'active' => (string) ($u['Active'] ?? 'Active') !== 'Retired',
                'has_heraldry' => (int) ($u['HasHeraldry'] ?? 0) === 1,
                'url' => RS::text($u['Url'] ?? null),
                'member_count' => (int) ($u['MemberCount'] ?? 0),
                'total_member_count' => (int) ($u['TotalMemberCount'] ?? 0),
                'leader_names' => RS::text($u['LeaderNames'] ?? null),
            ], $units);
        });

        return Result::collection($res['rows'], 'ReportUnitSummary', null, static fn (): Subject => Subject::none(), ['count' => count($res['rows'])]);
    }

    #[OA\Get(
        path: '/v2/reports/player-awards',
        operationId: 'listReportsPlayerAwards',
        summary: 'List knighthoods, masterhoods, ladder awards and titles',
        description: 'Returns award records of active players (and Legends) that are knighthoods, masterhoods, ladder awards at or above `ladder_minimum`, or titles, as chosen, '
            . 'optionally of one kingdom (and its counted principalities) or one park; revoked awards are left out. Ordered by award record id and paginated by cursor. '
            . 'With no scope and no admin tier, `ladder_minimum` must be at least 7, as on the website. Names individual players, so a signed-in caller is required. '
            . 'Charged 5; each page is cached on the server for 10 minutes.',
        tags: ['Reports'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only players of this kingdom (and its counted principalities). Not with park_id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Only players of this park. Not with kingdom_id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'include_knights', in: 'query', required: false, description: 'List knighthoods.', schema: new OA\Schema(type: 'boolean', default: true, example: true)),
            new OA\Parameter(name: 'include_masters', in: 'query', required: false, description: 'List masterhoods.', schema: new OA\Schema(type: 'boolean', default: true, example: true)),
            new OA\Parameter(name: 'include_ladder', in: 'query', required: false, description: 'List ladder awards at or above `ladder_minimum`.', schema: new OA\Schema(type: 'boolean', default: true, example: true)),
            new OA\Parameter(name: 'ladder_minimum', in: 'query', required: false, description: 'Lowest ladder level to list.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 10, default: 7, example: 7)),
            new OA\Parameter(name: 'include_titles', in: 'query', required: false, description: 'List title awards.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'A page of award records.', content: new OA\JsonContent(ref: '#/components/schemas/ReportPlayerAwardListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'reports:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 5, 'ork-replaces' => ['Report/PlayerAwards']]
    )]
    public function playerAwards(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        [$k, $p] = RS::scope($q);
        $include = [
            'knights' => (bool) ($q['include_knights'] ?? true),
            'masters' => (bool) ($q['include_masters'] ?? true),
            'ladder' => (bool) ($q['include_ladder'] ?? true),
            'titles' => (bool) ($q['include_titles'] ?? false),
        ];
        if (!in_array(true, $include, true)) {
            throw RS::invalid('include_knights', 'Choose at least one kind of award to include.');
        }
        $min = (int) ($q['ladder_minimum'] ?? self::MAX_LADDER_FLOOR);
        // Validated before the cache, so a cached page never answers a caller this rule refuses. The admin tier needs admin:read (G-17).
        if ($include['ladder'] && $k === 0 && $p === 0 && $min < self::MAX_LADDER_FLOOR && !in_array(Tier::ADMIN, $ctx->tierFor(Subject::none()), true)) {
            throw RS::invalid('ladder_minimum', 'Without kingdom_id or park_id the ladder minimum is at least 7.');
        }
        $limit = (int) ($q['limit'] ?? 50);
        $filters = ['kingdom_id' => $k, 'park_id' => $p, 'include' => $include, 'ladder_minimum' => $min];
        $after = null;
        if (isset($q['cursor'])) {
            // The cursor holds only the id of the last award record returned; the rows are not filtered after the query.
            $pos = Cursor::decode((string) $q['cursor'], 'listReportsPlayerAwards', $filters);
            if (!is_int($pos['id'] ?? null) || array_keys($pos) !== ['id']) {
                throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Malformed cursor.');
            }
            $after = $pos['id'];
        }
        $page = RS::runObject($ctx, $filters + ['limit' => $limit, 'after' => $after], self::TTL, fn (): array => $ctx->domain(\ApiDataReports::class)->player_awards_page($k, $p, $include, $min, $limit, $after));
        $items = array_map(static fn (array $r): array => [
            'player_award_id' => $r['awards_id'],
            'player_id' => $r['player_id'],
            'persona' => $r['persona'],
            'park_id' => RS::id($r['park_id']),
            'park_name' => RS::text($r['park_name']),
            'kingdom_id' => RS::id($r['kingdom_id']),
            'kingdom_name' => RS::text($r['kingdom_name']),
            'award_name' => $r['award_name'],
            'peerage' => RS::text($r['peerage']),
            'rank' => $r['rank'],
            'date' => RS::date($r['date']),
            'suspended' => $r['suspended'],
            'is_legend' => $r['is_legend'],
            'entered_by_id' => RS::id($r['entered_by_id']),
            'entered_by' => RS::text($r['entered_by']),
        ], $page['items']);

        return Result::collection($items, 'ReportPlayerAward', $page['next'] === null ? null : Cursor::encode($page['next'], 'listReportsPlayerAwards', $filters), static fn (): Subject => Subject::none());
    }

    #[OA\Get(
        path: '/v2/reports/custom-awards',
        operationId: 'listReportsCustomAwards',
        summary: 'List custom-named awards',
        description: 'Returns the custom-named, non-ladder award records of active players who signed in during the last year (and Legends), optionally of one kingdom (and its counted principalities) or one park, '
            . 'with the giver and note. With no scope it lists every kingdom, cut at 2000 rows (`meta.truncated`). Names individual players, so a signed-in caller is required. '
            . 'Charged 5; cached on the server for 10 minutes.',
        tags: ['Reports'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only players of this kingdom (and its counted principalities). Not with park_id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Only players of this park. Not with kingdom_id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The custom awards.', content: new OA\JsonContent(ref: '#/components/schemas/ReportCustomAwardListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'reports:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 5, 'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the report held more rows than the 2000-row cap and was cut; narrow it with kingdom_id or park_id.', 'example' => false]], 'ork-replaces' => ['Report/CustomAwards']]
    )]
    public function customAwards(Request $request, Context $ctx): Result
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
                'custom_award_name' => (string) $r['CustomAwardName'],
                'date' => RS::date($r['Date'] ?? null),
                'note' => RS::text($r['Note'] ?? null),
                'given_by_id' => RS::id($r['GivenById'] ?? null),
                'given_by' => RS::text($r['GivenBy'] ?? null),
                'is_legend' => (int) ($r['IsLegend'] ?? 0) === 1,
            ],
            RS::legacyRows($ctx->domain(\Report::class)->CustomAwards(['KingdomId' => $k, 'ParkId' => $p]), 'Awards')
        ));

        return Result::collection($res['rows'], 'ReportCustomAward', null, static fn (): Subject => Subject::none(), ['count' => count($res['rows']), 'truncated' => $res['truncated']]);
    }
}
