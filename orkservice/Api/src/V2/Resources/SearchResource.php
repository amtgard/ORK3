<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\SearchAuthority;

/**
 * Search (catalog section 14, ruling P2-12). Every query is a bound ApiDataSearch query; v2 never calls the legacy
 * SearchService::* methods (they leak usernames and restricted players' real names, concatenate the term into SQL
 * and cache by a truncated prefix).
 *
 * Players match by persona for every caller; real name and username only through SearchAuthority::names (an admin,
 * or an officer over the kingdom or park the request names, for that org's own players). A hit never carries
 * a real name or username, so the matching rule is the whole exposure.
 */
final class SearchResource
{
    /** How many hits of each kind an unfocused search returns, as the website's universal search does; focus gives one kind all 10. */
    private const BUDGET = ['player' => 4, 'park' => 3, 'kingdom' => 2, 'unit' => 3];
    private const FOCUS_BUDGET = 10;
    private const LOCATION_LIMIT = 4;

    #[OA\Get(
        path: '/v2/search',
        operationId: 'searchAll',
        summary: 'Search players, parks, kingdoms and units',
        description: 'Finds players (by persona), parks, kingdoms and units whose name contains the search text, as one flat list ordered by kind: '
            . 'players, parks, kingdoms, then units. A few hits of each kind are returned, or up to 10 of one kind with `focus`. '
            . 'Retired players, parks, kingdoms and units are left out unless `include_inactive` is true, suspended players unless `include_suspended` is true, and Legends unless `include_legends` is true. '
            . '`kingdom_id` and `park_id` only rank the results (that park, then that kingdom, first). A hit never contains a username, email or real name: '
            . 'players match by persona for everyone. Anyone may call it without a key; send a session token as well to widen the matching.',
        tags: ['Search'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: true, description: 'Search text, 2 to 100 characters, matched anywhere in the name.', schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 100, example: 'dragon')),
            new OA\Parameter(name: 'focus', in: 'query', required: false, description: 'Return up to 10 hits of this kind only.', schema: new OA\Schema(type: 'string', enum: ['player', 'park', 'kingdom', 'unit'], example: 'park')),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Rank this kingdom\'s parks and players first.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Rank this park\'s players and this park first.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'include_inactive', in: 'query', required: false, description: 'Also list retired players, parks, kingdoms and units.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
            new OA\Parameter(name: 'include_suspended', in: 'query', required: false, description: 'Also list suspended players.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
            new OA\Parameter(name: 'include_legends', in: 'query', required: false, description: 'Also list Legends (In Memoriam profiles). Hidden by default for every caller.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The hits.', content: new OA\JsonContent(ref: '#/components/schemas/SearchHitListEnvelope')),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 5, // four scans (players, parks, kingdoms, units); the linter allows only 1, 5 or 25
            'ork-person-level' => false,
            'ork-actor-adds' => 'players are also matched by given name, surname and username (never returned): an officer of the kingdom or park named by `kingdom_id` or `park_id` matches that org\'s own players, an admin with the admin:read scope matches everyone',
            'ork-replaces' => ['SearchService/UniversalSearch', 'Search/Universal'],
        ]
    )]
    public function all(Request $request, Context $ctx): Result
    {
        $query = $request->input['query'];
        $q = self::text($query['q'] ?? '');
        $focus = (string) ($query['focus'] ?? '');
        $kingdomId = (int) ($query['kingdom_id'] ?? 0);
        $parkId = (int) ($query['park_id'] ?? 0);
        $inactive = (bool) ($query['include_inactive'] ?? false);
        $suspended = (bool) ($query['include_suspended'] ?? false);
        $legends = (bool) ($query['include_legends'] ?? false);
        $budget = $focus === '' ? self::BUDGET : array_map(static fn (int $b): int => 0, self::BUDGET);
        if ($focus !== '') {
            $budget[$focus] = self::FOCUS_BUDGET;
        }

        $data = $ctx->domain(\ApiDataSearch::class);
        $hits = [];

        // Parks, kingdoms and units first: in an unfocused search what they leave unused goes to the players, as on
        // the website; a focused search returns that one kind only.
        $parks = $data->park_matches($q, $budget['park'], $inactive, $kingdomId, $parkId);
        $kingdoms = $data->kingdom_matches($q, $budget['kingdom'], $inactive);
        $units = $data->unit_matches($q, $budget['unit'], $inactive);
        $playerBudget = $budget['player'];
        if ($focus === '') {
            $playerBudget += ($budget['park'] - count($parks)) + ($budget['kingdom'] - count($kingdoms)) + ($budget['unit'] - count($units));
        }
        $names = SearchAuthority::names($ctx, $kingdomId, $parkId);
        $players = $data->player_matches($q, $playerBudget, $inactive, $suspended, $legends, 'global', $kingdomId, $parkId, $names['all'], $names['kingdom_id'], $names['park_id']);

        foreach ($players as $r) {
            $hits[] = self::hit('player', (int) $r['mundane_id'], (string) $r['persona'], null, $r['kingdom_id'], $r['kingdom_name'], $r['park_id'], $r['park_name'], null, (int) $r['active'] === 1);
        }
        foreach ($parks as $r) {
            $hits[] = self::hit('park', (int) $r['park_id'], (string) $r['name'], $r['abbreviation'], $r['kingdom_id'], $r['kingdom_name'], null, null, null, $r['active'] === 'Active');
        }
        foreach ($kingdoms as $r) {
            $hits[] = self::hit('kingdom', (int) $r['kingdom_id'], (string) $r['name'], $r['abbreviation'], null, null, null, null, null, $r['active'] === 'Active');
        }
        foreach ($units as $r) {
            $hits[] = self::hit('unit', (int) $r['unit_id'], (string) $r['name'], null, null, null, null, null, strtolower((string) $r['type']), $r['active'] === 'Active');
        }

        return Result::collection(
            $hits,
            'SearchHit',
            null,
            static fn (array $item): Subject => $item['kind'] === 'player' ? Subject::player($item['id']) : Subject::none(),
            ['count' => count($hits)]
        );
    }

    #[OA\Get(
        path: '/v2/search/locations',
        operationId: 'searchLocations',
        summary: 'Search places for a location picker',
        description: 'Finds kingdoms and parks by name (retired ones too, flagged `active: false`, since they matter for past dates), and published events that have an occurrence on the given date, for choosing where something happened. '
            . 'At most 4 of each kind. Draft events are never listed. The date defaults to today.',
        tags: ['Search'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: true, description: 'Search text, 2 to 100 characters, matched anywhere in the name.', schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 100, example: 'dragon')),
            new OA\Parameter(name: 'date', in: 'query', required: false, description: 'Only events with an occurrence on this day; today when omitted.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', example: '2026-11-24')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The places.', content: new OA\JsonContent(ref: '#/components/schemas/SearchLocationHitListEnvelope')),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-person-level' => false,
            'ork-replaces' => ['SearchService/Location', 'Search/Location'],
        ]
    )]
    public function locations(Request $request, Context $ctx): Result
    {
        $query = $request->input['query'];
        $q = self::text($query['q'] ?? '');
        $date = (string) ($query['date'] ?? date('Y-m-d'));

        $found = $ctx->domain(\ApiDataSearch::class)->location_matches($q, $date, self::LOCATION_LIMIT);
        $hits = [];
        foreach ($found['events'] as $r) {
            $hits[] = self::place('event', (string) $r['event_name'], $r['kingdom_id'], $r['kingdom_name'], $r['park_id'], $r['park_name'], (int) $r['event_id'], (string) $r['event_name'], (int) $r['event_calendardetail_id'], true);
        }
        foreach ($found['kingdoms'] as $r) {
            $hits[] = self::place('kingdom', (string) $r['kingdom_name'], $r['kingdom_id'], $r['kingdom_name'], null, null, null, null, null, $r['active'] === 'Active');
        }
        foreach ($found['parks'] as $r) {
            $hits[] = self::place('park', (string) $r['park_name'], $r['kingdom_id'], $r['kingdom_name'], $r['park_id'], $r['park_name'], null, null, null, $r['active'] === 'Active');
        }
        return Result::collection($hits, 'SearchLocationHit', null, null, ['count' => count($hits)]);
    }

    /** The trimmed search text; shorter than 2 characters after trimming is a 422 the schema's minLength cannot see. */
    private static function text(mixed $raw): string
    {
        $q = trim((string) $raw);
        if (mb_strlen($q) < 2) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'search text too short', null, [
                ['field' => 'query.q', 'code' => 'min_length', 'message' => 'Search text must be at least 2 characters after trimming.'],
            ]);
        }
        return $q;
    }

    private static function hit(string $kind, int $id, string $name, mixed $abbr, mixed $kingdomId, mixed $kingdomName, mixed $parkId, mixed $parkName, ?string $unitType, bool $active): array
    {
        return [
            'kind' => $kind,
            'id' => $id,
            'name' => $name,
            'abbreviation' => SearchAuthority::text($abbr),
            'kingdom_id' => SearchAuthority::id($kingdomId),
            'kingdom_name' => SearchAuthority::text($kingdomName),
            'park_id' => SearchAuthority::id($parkId),
            'park_name' => SearchAuthority::text($parkName),
            'unit_type' => $unitType === '' ? null : $unitType,
            'active' => $active,
        ];
    }

    private static function place(string $kind, string $name, mixed $kingdomId, mixed $kingdomName, mixed $parkId, mixed $parkName, ?int $eventId, ?string $eventName, ?int $occurrenceId, bool $active): array
    {
        $k = SearchAuthority::text($kingdomName);
        $p = SearchAuthority::text($parkName);
        $label = ($k ?? '') . ($p !== null ? ': ' . $p : '') . ($eventName !== null ? ': ' . $eventName : '');
        return [
            'kind' => $kind,
            'name' => $name,
            'label' => ltrim($label, ': '),
            'kingdom_id' => SearchAuthority::id($kingdomId),
            'kingdom_name' => $k,
            'park_id' => SearchAuthority::id($parkId),
            'park_name' => $p,
            'event_id' => $eventId,
            'event_name' => $eventName,
            'occurrence_id' => $occurrenceId,
            'active' => $active,
        ];
    }
}
