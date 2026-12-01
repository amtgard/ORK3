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
 * Kingdoms family, part 1 (catalog section 4): the kingdom list and detail, configuration, principalities and parks.
 * Part 2 (park titles, officers, awards, award options) is KingdomsCatalogueResource.
 *
 * A principality is a kingdom with a parent; there is no separate resource. Every route here is public except the
 * full configuration, which is officer only. A public route with a path id answers its own 404 (a public policy has
 * no fact reference), through kingdomRow().
 */
final class KingdomsResource
{
    /**
     * The public configuration allow-list (P2-39): exactly these keys, nothing else. A key added here becomes
     * readable by every caller, so dues money, minimums and any future setting stay out unless reviewed.
     */
    public const PUBLIC_CONFIG_KEYS = [
        'AveragePeriod', 'DuesPeriod', 'AtlasColor', 'CountOnlineAttendance', 'AwardRecsPublic',
        'QualTestReeveEnabled', 'QualTestCorporaEnabled',
    ];

    #[OA\Get(
        path: '/v2/kingdoms',
        operationId: 'listKingdoms',
        summary: 'List kingdoms and principalities',
        description: 'Returns every kingdom and principality, ordered by name (at most 1000; there are a few dozen). By default only '
            . 'active ones are listed, as on the website; `active=false` lists the retired ones. `q` keeps those whose name or '
            . 'abbreviation contains the text, ignoring case. A principality carries its parent\'s id. Anyone may call it, with or without a key.',
        tags: ['Kingdoms'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'Text to find in the kingdom name or abbreviation.', schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 100, example: 'rising')),
            new OA\Parameter(name: 'active', in: 'query', required: false, description: 'True (the default) lists active kingdoms, false lists retired ones.', schema: new OA\Schema(type: 'boolean', default: true, example: true)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The kingdoms.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomSummaryListEnvelope')),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-replaces' => ['Kingdom/GetKingdoms', 'Search/Kingdom'],
        ]
    )]
    public function list(Request $request, Context $ctx): Result
    {
        $query = $request->input['query'];
        $q = isset($query['q']) ? trim((string) $query['q']) : null;
        $rows = $ctx->domain(\ApiDataKingdoms::class)->kingdom_list($q === '' ? null : $q, (bool) ($query['active'] ?? true));

        return Result::collection(array_map(self::mapSummary(...), $rows), 'KingdomSummary', null, null, ['count' => count($rows)]);
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}',
        operationId: 'getKingdom',
        summary: 'Get a kingdom',
        description: 'Returns one kingdom or principality: name, abbreviation, parent, description, website, heraldry address and the '
            . 'public configuration settings (attendance and dues periods, Atlas colour and four feature flags). Dues amounts and '
            . 'every other setting are officer only (see the configuration operation). Parks, officers, awards and park titles '
            . 'are separate operations. Anyone may call it, with or without a key.',
        tags: ['Kingdoms'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The kingdom.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-replaces' => ['Kingdom/GetKingdomShortInfo', 'Kingdom/GetKingdomDetails'],
        ]
    )]
    public function get(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $row = $this->kingdomRow($ctx, $kingdomId);
        $heraldry = (int) $row['has_heraldry'] === 1
            ? self::text($ctx->domain(\Heraldry::class)->GetHeraldryUrl(['Type' => 'Kingdom', 'Id' => $kingdomId])['Url'] ?? null)
            : null;
        $parent = self::id($row['parent_kingdom_id']);

        return Result::ok([
            'kingdom_id' => $kingdomId,
            'name' => (string) $row['name'],
            'abbreviation' => self::text($row['abbreviation']),
            'parent_kingdom_id' => $parent,
            'active' => $row['active'] === 'Active',
            'is_principality' => $parent !== null,
            'description' => self::text($row['description']),
            'url' => self::text($row['url']),
            'heraldry_url' => $heraldry,
            'configuration' => $this->publicConfiguration($ctx->domain(\ApiDataKingdoms::class)->public_configuration($kingdomId, self::PUBLIC_CONFIG_KEYS)),
        ], 'Kingdom', Subject::kingdom($kingdomId));
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/configuration',
        operationId: 'listKingdomConfiguration',
        summary: 'List a kingdom\'s full configuration',
        description: 'Returns every configuration setting of the kingdom, dues amounts and attendance minimums included, ordered by key. '
            . 'Each value is the stored JSON as text. Only officers with edit authority over the kingdom (and ORK admins) may call '
            . 'this; the public subset is part of the kingdom itself.',
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The settings.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomConfigurationListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'org:write',
            'ork-policy' => ['name' => 'kingdom', 'id' => 'path.kingdom_id', 'role' => 'edit'],
            'ork-cost' => 1,
        ]
    )]
    public function listConfiguration(Request $request, Context $ctx): Result
    {
        $rows = $ctx->domain(\ApiDataKingdoms::class)->full_configuration($request->params['kingdom_id']);
        $items = array_map(static fn (array $r): array => [
            'key' => $r['key'],
            'value_type' => $r['var_type'],
            'value' => $r['value'],
            'user_setting' => $r['user_setting'] === 1,
            'allowed_values' => $r['allowed_values'],
        ], $rows);

        return Result::collection($items, 'KingdomConfiguration', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/principalities',
        operationId: 'listKingdomPrincipalities',
        summary: 'List a kingdom\'s principalities',
        description: 'Returns the active principalities whose parent is this kingdom, ordered by name. The list is empty when it has none. '
            . 'Anyone may call it, with or without a key.',
        tags: ['Kingdoms'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The principalities.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomSummaryListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-replaces' => ['Kingdom/GetPrincipalities'],
        ]
    )]
    public function listPrincipalities(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $this->kingdomRow($ctx, $kingdomId);
        // GetPrincipalities names the children (active ones) but not their abbreviations; the summaries are completed from the bound list.
        $found = DomainResult::nested($ctx->domain(\Kingdom::class)->GetPrincipalities(['KingdomId' => $kingdomId]))->orThrow()->payload();
        $ids = array_map(static fn (array $p): int => (int) $p['KingdomId'], (array) ($found['Principalities'] ?? []));
        $items = [];
        foreach ($ctx->domain(\ApiDataKingdoms::class)->kingdom_list(null, true) as $row) {
            if (in_array((int) $row['kingdom_id'], $ids, true)) {
                $items[] = self::mapSummary($row);
            }
        }

        return Result::collection($items, 'KingdomSummary', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/parks',
        operationId: 'listKingdomParks',
        summary: 'List a kingdom\'s parks',
        description: 'Returns the kingdom\'s parks, highest park title first and then by name. Retired parks are left out unless '
            . '`include_inactive=true`. The list is empty when the kingdom has no parks. Anyone may call it, with or without a key.',
        tags: ['Kingdoms'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/KingdomId'),
            new OA\Parameter(name: 'include_inactive', in: 'query', required: false, description: 'True also lists retired parks.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The parks.', content: new OA\JsonContent(ref: '#/components/schemas/ParkSummaryListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-replaces' => ['Kingdom/GetParks'],
        ]
    )]
    public function listParks(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $kingdom = $this->kingdomRow($ctx, $kingdomId);
        $includeInactive = (bool) ($request->input['query']['include_inactive'] ?? false);

        // GetParks answers status 4 (InvalidParameter) with an empty Parks list when there are no rows (P2-32): after the
        // existence check above that is an empty list, not an error. Any other refusal is mapped as usual.
        $r = $ctx->domain(\Kingdom::class)->GetParks(['KingdomId' => $kingdomId]);
        $parks = (array) ($r['Parks'] ?? []);
        if ($parks === [] && (int) ($r['Status']['Status'] ?? 1) === 4) {
            return Result::collection([], 'ParkSummary', null, null, ['count' => 0]);
        }
        $parks = (array) (DomainResult::nested($r)->orThrow()->payload()['Parks'] ?? []);

        $items = [];
        foreach ($parks as $p) {
            $active = ($p['Active'] ?? '') === 'Active';
            if (!$active && !$includeInactive) {
                continue;
            }
            $items[] = [
                'park_id' => (int) $p['ParkId'],
                'name' => (string) $p['Name'],
                'abbreviation' => self::text($p['Abbreviation'] ?? null),
                'kingdom_id' => $kingdomId,
                'kingdom_name' => (string) $kingdom['name'],
                'active' => $active,
            ];
        }

        return Result::collection($items, 'ParkSummary', null, null, ['count' => count($items)]);
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /** The kingdom's row, or 404: a public policy has no fact reference to do it. */
    private function kingdomRow(Context $ctx, int $kingdomId): array
    {
        $row = $ctx->domain(\ApiDataKingdoms::class)->kingdom_row($kingdomId);
        if ($row === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found');
        }
        return $row;
    }

    /** @param array<string,string> $stored key => stored JSON text, only the allow-listed keys */
    private function publicConfiguration(array $stored): array
    {
        $value = static function (string $key) use ($stored): mixed {
            if (!array_key_exists($key, $stored)) {
                return null;
            }
            $decoded = json_decode(stripslashes($stored[$key]), true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : $stored[$key];
        };
        $period = static function (mixed $v): array {
            $type = is_array($v) ? strtolower((string) ($v['Type'] ?? '')) : '';
            $len = is_array($v) && isset($v['Period']) && is_numeric($v['Period']) ? (int) $v['Period'] : null;
            return [in_array($type, ['month', 'week'], true) ? $type : null, $len];
        };
        // Flags are written bare (1) or JSON-quoted ("1"): read them as (int)Value === 1; a missing row takes the default.
        $flag = static fn (mixed $v, bool $whenMissing): bool => $v === null ? $whenMissing : (is_scalar($v) && (int) $v === 1);
        [$avgType, $avgLen] = $period($value('AveragePeriod'));
        [$duesType, $duesLen] = $period($value('DuesPeriod'));
        $color = $value('AtlasColor');

        return [
            'average_period_type' => $avgType,
            'average_period_length' => $avgLen,
            'dues_period_type' => $duesType,
            'dues_period_length' => $duesLen,
            'atlas_color' => is_string($color) && trim($color) !== '' ? $color : null,
            'count_online_attendance' => $flag($value('CountOnlineAttendance'), true),
            'award_recs_public' => $flag($value('AwardRecsPublic'), true),
            'qual_test_reeve_enabled' => $flag($value('QualTestReeveEnabled'), false),
            'qual_test_corpora_enabled' => $flag($value('QualTestCorporaEnabled'), false),
        ];
    }

    private static function mapSummary(array $r): array
    {
        $parent = self::id($r['parent_kingdom_id']);
        return [
            'kingdom_id' => (int) $r['kingdom_id'],
            'name' => (string) $r['name'],
            'abbreviation' => self::text($r['abbreviation']),
            'parent_kingdom_id' => $parent,
            'active' => $r['active'] === 'Active',
        ];
    }

    /** A legacy id: 0 means "none". */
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
