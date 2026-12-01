<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;

/**
 * Rosters family, part 3 (catalog section 13): the ladder award grid. Parts 1 and 2 are RostersResource and
 * RostersReportsResource.
 *
 * Source: Report::GetLadderAwardGrid. Its ghettocache holds only the grid rows, keyed by scope and the award columns;
 * they are persona-level award data, the same for every signed-in viewer (the token only gates the call), so the
 * cache does not depend on the viewer (P2-34). The rows are a per-person collection (P2-16); no `cached()`.
 */
final class RostersLadderGridResource
{
    /** Hard cap on the rows of one grid (production: about 2000 ladder holders in the largest kingdom). */
    private const MAX_ROWS = 2500;

    #[OA\Get(
        path: '/v2/reports/ladder-grid',
        operationId: 'listReportsLadderGrid',
        summary: 'List the ladder award grid of a kingdom or park',
        description: 'Returns one row per active player (and Legend) of the kingdom or park who holds at least one ladder award, with their '
            . 'standing in each ladder column, ordered by persona, at most 2500 '
            . '(the largest kingdom has about 2000; when the cap cuts the list `meta.truncated` is true and `meta.count` holds the full number); '
            . '`meta.columns` describes the columns (the kingdom\'s ladders, kingdom-original '
            . 'ones included) and `meta.scope_name` names the scope. Pass exactly one of `kingdom_id` and `park_id`. Persona-level award data '
            . 'that player profiles already show. Any signed-in caller may call it, as on the website.',
        tags: ['Reports'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'The kingdom whose players to list.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'The park whose players to list.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The grid.', content: new OA\JsonContent(ref: '#/components/schemas/RosterLadderGridRowListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'reports:read',
            'ork-policy' => ['name' => 'authenticated'],
            'ork-cost' => 1,
            'ork-replaces' => ['Report/GetLadderAwardGrid'],
            'ork-list-meta' => [
                'truncated' => ['type' => 'boolean', 'description' => 'True when the grid was cut at 2500 rows; `count` is then the full number of rows.', 'example' => false],
                'scope_name' => ['type' => 'string', 'description' => 'Name of the kingdom, or "kingdom — park" for a park.', 'example' => 'Rising Winds — Dragonspire'],
                'columns' => [
                    'type' => 'array', 'description' => 'The ladder columns, in display order.',
                    'example' => [['key' => '25', 'name' => 'Order of the Rose', 'display_name' => 'Rose', 'knight_group' => 'crown']],
                    'items' => ['type' => 'object', 'properties' => [
                        'key' => ['type' => 'string', 'description' => 'Column key, as `ranks[].column`.', 'example' => '25'],
                        'name' => ['type' => 'string', 'description' => 'Full award name.', 'example' => 'Order of the Rose'],
                        'display_name' => ['type' => 'string', 'description' => 'Short name without "Order of the".', 'example' => 'Rose'],
                        'knight_group' => ['type' => ['string', 'null'], 'description' => 'The knighthood this ladder leads to; null when none.', 'example' => 'crown'],
                    ]],
                ],
            ],
        ]
    )]
    public function listLadderGrid(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $kingdomId = isset($q['kingdom_id']) ? (int) $q['kingdom_id'] : 0;
        $parkId = isset($q['park_id']) ? (int) $q['park_id'] : 0;
        if (($kingdomId > 0) === ($parkId > 0)) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Invalid scope', null, [
                ['field' => 'query.kingdom_id', 'code' => 'required', 'message' => 'Pass exactly one of `kingdom_id` and `park_id`.'],
            ]);
        }
        $facts = $ctx->domain(\ApiFacts::class);
        if ($parkId > 0 ? $facts->park_scope($parkId) === null : $facts->kingdom_scope($kingdomId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, $parkId > 0 ? 'Park not found' : 'Kingdom not found');
        }
        // GetLadderAwardGrid: RAW on success (ScopeName, LadderAwards, GridRows), a nested error Status otherwise.
        $r = $ctx->domain(\Report::class)->GetLadderAwardGrid(['KingdomId' => $kingdomId, 'ParkId' => $parkId, 'Token' => $ctx->token()]);
        if (is_array($r['Status'] ?? null)) {
            DomainResult::nested($r)->orThrow();
        }

        $columns = [];
        foreach ((array) ($r['LadderAwards'] ?? []) as $key => $c) {
            $group = strtolower((string) ($c['KnightGroup'] ?? ''));
            $columns[] = [
                'key' => (string) $key,
                'name' => (string) ($c['Name'] ?? ''),
                'display_name' => (string) ($c['DisplayName'] ?? ''),
                'knight_group' => $group === '' ? null : $group,
            ];
        }
        $knights = ['battle', 'sword', 'crown', 'flame', 'serpent'];
        $rows = (array) ($r['GridRows'] ?? []);
        $total = count($rows);
        $items = [];
        foreach (array_slice($rows, 0, self::MAX_ROWS) as $row) {
            $ranks = [];
            foreach ((array) ($row['Awards'] ?? []) as $col => $a) {
                $ranks[] = [
                    'column' => (string) $col,
                    'rank' => isset($a['Rank']) ? (int) $a['Rank'] : null,
                    'is_master' => (bool) ($a['IsMaster'] ?? false),
                    'last_date' => self::date($a['Date'] ?? null),
                ];
            }
            $parkId = (int) ($row['ParkId'] ?? 0);
            $items[] = [
                'player_id' => (int) $row['MundaneId'],
                'persona' => (string) ($row['Persona'] ?? ''),
                'park_id' => $parkId > 0 ? $parkId : null,
                'park_name' => $parkId > 0 ? self::text($row['ParkName'] ?? null) : null,
                'suspended' => (int) ($row['Suspended'] ?? 0) === 1,
                'is_legend' => (int) ($row['IsLegend'] ?? 0) === 1,
                'recent_sign_in' => (bool) ($row['RecentSignIn'] ?? false),
                'last_sign_in' => self::date($row['LastSignIn'] ?? null),
                'last_award_date' => self::date($row['LastAwardDate'] ?? null),
                'knight_groups' => array_values(array_intersect($knights, array_map('strtolower', array_keys((array) ($row['KnightGroups'] ?? []))))),
                'ranks' => $ranks,
            ];
        }
        return Result::collection($items, 'RosterLadderGridRow', null, self::perPlayer(...), [
            'count' => $total, 'truncated' => $total > count($items), 'scope_name' => (string) ($r['ScopeName'] ?? ''), 'columns' => $columns,
        ]);
    }


    // ---- helpers ------------------------------------------------------------------------------------------------

    /** P2-16: a list of people is evaluated against each person. */
    private static function perPlayer(array $item): Subject
    {
        return Subject::player((int) $item['player_id']);
    }

    /** A legacy date column: a zero or empty date is null. */
    private static function date(mixed $v): ?string
    {
        $s = substr(trim((string) $v), 0, 10);
        return ($s === '' || str_starts_with($s, '0000')) ? null : $s;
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
