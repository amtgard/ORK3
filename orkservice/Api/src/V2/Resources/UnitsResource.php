<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Cursor;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;

/**
 * Units family, read routes (catalog section 6): the list, activity counts, one unit and its members.
 *
 * Source notes (P2-12, P2-40): v2 never calls SearchService. The list is the bound keyset query
 * ApiDataUnits::unit_page; the member list is ApiDataUnits::member_list (there is no unit-member reader and
 * Report::GetPlayerRoster(AUTH_UNIT) is a write-capable method that returns real names); the activity counts are
 * ApiDataUnits::unit_activity_counts, the same figure as SearchService::GetUnitActivityCounts. One unit is
 * Unit::GetUnit (a NESTED status: ['Status' => ['Status' => 0, ...], 'Unit' => [...]]; an unknown id answers
 * status 4, which this handler turns into 404 itself because the route is public).
 */
final class UnitsResource
{
    private const DEFAULT_LIMIT = 50;

    #[OA\Get(
        path: '/v2/units',
        operationId: 'listUnits',
        summary: 'List and search units',
        description: 'Returns active units ordered by name, one page at a time: id, name, type. Filter by a name fragment (`q`), '
            . 'and by `kingdom_id` or `park_id`, which keep the units that have at least one active member whose home kingdom '
            . '(principalities included where the kingdom counts them in its statistics) or home park matches. Retired units are '
            . 'not listed; fetch one by id to see it. Pages are stable while units are added. Anyone may call it, with or without a key.',
        tags: ['Units'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'Part of the unit name.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: 100, example: 'silver')),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Keep units with an active member living in this kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Keep units with an active member living in this park.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of units.', content: new OA\JsonContent(ref: '#/components/schemas/UnitSummaryListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-person-level' => false,
            'ork-replaces' => ['Search/Unit'],
        ]
    )]
    public function list(Request $request, Context $ctx): Result
    {
        $query = $request->input['query'];
        $limit = (int) ($query['limit'] ?? self::DEFAULT_LIMIT);
        $q = isset($query['q']) && trim((string) $query['q']) !== '' ? trim((string) $query['q']) : null;
        $kingdomId = isset($query['kingdom_id']) ? (int) $query['kingdom_id'] : null;
        $parkId = isset($query['park_id']) ? (int) $query['park_id'] : null;

        // The cursor is signed and bound to this operation and its filters, so a cursor from another search is 400.
        $filters = ['q' => $q, 'kingdom_id' => $kingdomId, 'park_id' => $parkId];
        $after = null;
        if (isset($query['cursor'])) {
            $pos = Cursor::decode((string) $query['cursor'], 'listUnits', $filters);
            if (!is_string($pos['name'] ?? null) || !is_int($pos['id'] ?? null)) {
                throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Malformed cursor.');
            }
            $after = ['name' => $pos['name'], 'id' => $pos['id']];
        }

        $page = $ctx->domain(\ApiDataUnits::class)->unit_page($q, $kingdomId, $parkId, $limit, $after);
        $next = $page['next'] === null ? null : Cursor::encode($page['next'], 'listUnits', $filters);

        return Result::collection(array_map(self::mapSummary(...), $page['items']), 'UnitSummary', $next);
    }

    #[OA\Get(
        path: '/v2/units/activity',
        operationId: 'listUnitsActivity',
        summary: 'Get recent activity of several units',
        description: 'Returns, for up to 25 units named in `ids`, how many distinct members signed in during the last twelve months. '
            . 'Unknown unit ids are left out; a unit nobody signed in for reads 0. Results are shared for five minutes. '
            . 'Anyone may call it, with or without a key.',
        tags: ['Units'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'ids', in: 'query', required: true, description: 'Comma-separated unit ids, at most 25.', style: 'form', explode: false, schema: new OA\Schema(type: 'array', minItems: 1, maxItems: 25, items: new OA\Items(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295), example: [21, 22])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Activity counts by unit.', content: new OA\JsonContent(ref: '#/components/schemas/UnitActivityListEnvelope')),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-person-level' => false,
        ]
    )]
    public function activity(Request $request, Context $ctx): Result
    {
        $ids = array_values(array_unique(array_map('intval', (array) ($request->input['query']['ids'] ?? []))));
        sort($ids);
        // Viewer independent counts, shared for the same 300 s the route advertises.
        $counts = $ctx->cached(['ids' => $ids], 300, fn (): array => $ctx->domain(\ApiDataUnits::class)->unit_activity_counts($ids));
        $items = [];
        foreach ($counts as $unitId => $count) {
            $items[] = ['unit_id' => (int) $unitId, 'active_member_count' => (int) $count];
        }

        return Result::collection($items, 'UnitActivity', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/units/{unit_id}',
        operationId: 'getUnit',
        summary: 'Get a unit',
        description: 'Returns one unit: name, type, whether it is retired, its description and history (Markdown), its link and its heraldry '
            . 'image. The roster is `/units/{unit_id}/members`. A retired unit can still be fetched. Anyone may call it, with or without a key.',
        tags: ['Units'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        responses: [
            new OA\Response(response: 200, description: 'The unit.', content: new OA\JsonContent(ref: '#/components/schemas/UnitEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-person-level' => false,
            'ork-replaces' => ['Unit/GetUnit'],
        ]
    )]
    public function get(Request $request, Context $ctx): Result
    {
        $unitId = $request->params['unit_id'];
        $raw = $ctx->domain(\Unit::class)->GetUnit(['UnitId' => $unitId]);
        // A public route answers its own 404: GetUnit reports an unknown id as status 4 (which would map to 422).
        if (!is_array($raw['Status'] ?? null) || (int) ($raw['Status']['Status'] ?? 1) === 4) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Unit not found');
        }
        $u = (array) (DomainResult::nested($raw)->orThrow()->payload()['Unit'] ?? []);

        $heraldry = null;
        if ((int) ($u['HasHeraldry'] ?? 0) === 1) {
            $heraldry = self::text($ctx->domain(\Heraldry::class)->GetHeraldryUrl(['Type' => 'Unit', 'Id' => $unitId])['Url'] ?? null);
        }

        return Result::ok([
            'unit_id' => (int) ($u['UnitId'] ?? $unitId),
            'name' => (string) ($u['Name'] ?? ''),
            'type' => self::type($u['Type'] ?? null),
            'active' => (string) ($u['Active'] ?? 'Active') !== 'Retired',
            'description' => self::text($u['Description'] ?? null),
            'history' => self::text($u['History'] ?? null),
            'url' => self::text($u['Url'] ?? null),
            'heraldry_url' => $heraldry,
        ], 'Unit');
    }

    #[OA\Get(
        path: '/v2/units/{unit_id}/members',
        operationId: 'listUnitMembers',
        summary: 'List the members of a unit',
        description: 'Returns the unit\'s active members, ordered by persona: the unit role and title, and who they are (persona, home park and '
            . 'kingdom, status flags). Real names and emails are never included. A Legend stays on the list, flagged. The list holds at most '
            . '1000 members. Anyone may call it, with or without a key.',
        tags: ['Units'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/UnitId')],
        responses: [
            new OA\Response(response: 200, description: 'The members.', content: new OA\JsonContent(ref: '#/components/schemas/UnitMemberListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-person-level' => false,
            'ork-actor-adds' => 'the banned flag of each member the caller is an officer over',
        ]
    )]
    public function listMembers(Request $request, Context $ctx): Result
    {
        $rows = $ctx->domain(\ApiDataUnits::class)->member_list($request->params['unit_id']);
        if ($rows === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Unit not found');
        }
        $items = array_map(self::mapMember(...), $rows);

        // A per-person collection (P2-16): tiers and opt-ins are evaluated against each member, not the unit.
        return Result::collection(
            $items,
            'UnitMember',
            null,
            static fn (array $item): Subject => Subject::player((int) $item['player']['player_id']),
            ['count' => count($items)]
        );
    }

    private static function mapSummary(array $r): array
    {
        return [
            'unit_id' => (int) $r['unit_id'],
            'name' => (string) $r['name'],
            'type' => self::type($r['type'] ?? null),
        ];
    }

    private static function mapMember(array $r): array
    {
        return [
            'unit_member_id' => (int) $r['unit_mundane_id'],
            'role' => (string) $r['role'],
            'title' => self::text($r['title'] ?? null),
            'player' => [
                'player_id' => (int) $r['mundane_id'],
                'persona' => (string) $r['persona'],
                'park_id' => self::id($r['park_id'] ?? null),
                'park_name' => self::id($r['park_id'] ?? null) === null ? null : self::text($r['park_name'] ?? null),
                'kingdom_id' => self::id($r['kingdom_id'] ?? null),
                'kingdom_name' => self::id($r['kingdom_id'] ?? null) === null ? null : self::text($r['kingdom_name'] ?? null),
                'active' => (int) ($r['active'] ?? 0) === 1,
                'suspended' => (int) ($r['suspended'] ?? 0) === 1,
                'is_legend' => (int) ($r['is_legend'] ?? 0) === 1,
                'banned' => (int) ($r['penalty_box'] ?? 0) === 1,
            ],
        ];
    }

    /** The stored enum ('Company') as the API enum; an empty value is "none". */
    private static function type(mixed $v): ?string
    {
        $t = strtolower(trim((string) $v));
        return in_array($t, ['company', 'household', 'event'], true) ? $t : null;
    }

    private static function id(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    /** A legacy text column: '' means "none". */
    private static function text(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = (string) $v;
        return trim($s) === '' ? null : $s;
    }
}
