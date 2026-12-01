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
use Ork\Api\V2\Support\OfficerRoles;

/**
 * Rosters family, part 1 (catalog sections 4, 5 and 13): the kingdom and park rosters and the officer directory.
 * Part 2 (the officer reports) is RostersReportsResource.
 *
 * Source notes (P2-22, P2-34): the rosters are the bound keyset query ApiDataRosters::roster_page, never
 * Report::GetPlayerRoster (which clears expired suspensions site-wide as a side effect of a read). The directory is
 * ApiDataRosters::officer_directory, never Report::KingdomOfficerDirectory (interpolated SQL, returns the username).
 * Nothing here uses a server cache: the rows carry viewer-tiered fields, which the Presenter filters per request.
 */
final class RostersResource
{
    private const DEFAULT_LIMIT = 50;

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/players',
        operationId: 'listKingdomPlayers',
        summary: 'List a kingdom\'s player roster',
        description: 'Returns the players whose home is in the kingdom (and, when the kingdom counts its principalities in its statistics, '
            . 'in those principalities), ordered by player id, one page at a time: persona, home park, status, last sign-in and the kingdom '
            . 'offices each holds. Active players only unless `include_inactive=true`; Legends (whatever their active flag) only with `include_legends=true`; `suspended` '
            . 'narrows to players under a current suspension (true) or the others (false). Real names follow each player\'s own rules '
            . '(always for officers over that player\'s home park or kingdom and admins); the waiver flag is for the player, those officers '
            . 'and admins only (rule `player.self_or_officer`) and the ban flag for those officers and admins only. There is no email and never a username. A read only: nothing is written. Any application key with '
            . '`reports:read` may call it.',
        tags: ['Kingdoms'],
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/KingdomId'),
            new OA\Parameter(name: 'include_inactive', in: 'query', required: false, description: 'True also lists retired (inactive) players.', schema: new OA\Schema(type: 'boolean', example: false)),
            new OA\Parameter(name: 'include_legends', in: 'query', required: false, description: 'True also lists Legends (In Memoriam profiles), retired or not; other retired players still need `include_inactive`.', schema: new OA\Schema(type: 'boolean', example: false)),
            new OA\Parameter(name: 'suspended', in: 'query', required: false, description: 'True keeps only players under a current suspension; false keeps only the others.', schema: new OA\Schema(type: 'boolean', example: true)),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of the roster.', content: new OA\JsonContent(ref: '#/components/schemas/RosterPlayerListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'reports:read',
            'ork-policy' => ['name' => 'key'],
            'ork-cost' => 1,
            'ork-person-level' => true,
            'ork-replaces' => ['Report/GetPlayerRoster'],
        ]
    )]
    public function listKingdomPlayers(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        if ($ctx->domain(\ApiFacts::class)->kingdom_scope($kingdomId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found');
        }
        return $this->roster($ctx, 'listKingdomPlayers', 'kingdom', $kingdomId, $request->input['query']);
    }

    #[OA\Get(
        path: '/v2/parks/{park_id}/players',
        operationId: 'listParkPlayers',
        summary: 'List a park\'s player roster',
        description: 'Returns the players whose home park is the park, ordered by player id, one page at a time: persona, status, last '
            . 'sign-in and the park offices each holds. Active players only unless `include_inactive=true`; Legends (whatever their active flag) only with '
            . '`include_legends=true`; `suspended` narrows to players under a current suspension (true) or the others (false). Real names '
            . 'follow each player\'s own rules (always for officers over that player\'s home park or kingdom and admins); the waiver flag is for the player, those officers and admins only '
            . '(rule `player.self_or_officer`) and the ban flag for those officers and admins only. There is no email and never a username. A read only: nothing is written. '
            . 'Any application key with `reports:read` may call it.',
        tags: ['Parks'],
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/ParkId'),
            new OA\Parameter(name: 'include_inactive', in: 'query', required: false, description: 'True also lists retired (inactive) players.', schema: new OA\Schema(type: 'boolean', example: false)),
            new OA\Parameter(name: 'include_legends', in: 'query', required: false, description: 'True also lists Legends (In Memoriam profiles), retired or not; other retired players still need `include_inactive`.', schema: new OA\Schema(type: 'boolean', example: false)),
            new OA\Parameter(name: 'suspended', in: 'query', required: false, description: 'True keeps only players under a current suspension; false keeps only the others.', schema: new OA\Schema(type: 'boolean', example: true)),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of the roster.', content: new OA\JsonContent(ref: '#/components/schemas/RosterPlayerListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'reports:read',
            'ork-policy' => ['name' => 'key'],
            'ork-cost' => 1,
            'ork-person-level' => true,
            'ork-replaces' => ['Report/GetPlayerRoster'],
        ]
    )]
    public function listParkPlayers(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        if ($ctx->domain(\ApiFacts::class)->park_scope($parkId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Park not found');
        }
        return $this->roster($ctx, 'listParkPlayers', 'park', $parkId, $request->input['query']);
    }

    #[OA\Get(
        path: '/v2/reports/officer-directory',
        operationId: 'listReportsOfficerDirectory',
        summary: 'List the officer directory',
        description: 'Returns every held office with its holder. Without `kingdom_id`: the kingdom-seat officers (monarch, regent, prime '
            . 'minister, champion, GMR) of every active top-level kingdom except the Freeholds, by kingdom name. With `kingdom_id`: the '
            . 'officers of each active park of that kingdom and, when it counts them in its statistics, of its principalities, the '
            . 'kingdom\'s own parks first, then by park name. A vacant office is not listed; at most 1000 rows. Office, org and persona '
            . 'are public; real names and email are shown only to ORK admins on a key that holds `admin:read`. Never a username. Any '
            . 'application key with `reports:read` may call it.',
        tags: ['Reports'],
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'List the park officers of this kingdom instead of the kingdom seats.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The directory.', content: new OA\JsonContent(ref: '#/components/schemas/OfficerDirectoryEntryListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'reports:read',
            'ork-policy' => ['name' => 'key'],
            'ork-cost' => 1,
            // HTTP cache only (J-2): the keyless body is the same for every viewer; with a Bearer it is private, no-store.
            'ork-cache' => 300,
            'ork-person-level' => true,
            'ork-replaces' => ['Report/KingdomOfficerDirectory', 'Report/GetKingdomOfficerDirectoryMerged'],
        ]
    )]
    public function listOfficerDirectory(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $kingdomId = isset($q['kingdom_id']) ? (int) $q['kingdom_id'] : null;
        if ($kingdomId !== null && $ctx->domain(\ApiFacts::class)->kingdom_scope($kingdomId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found');
        }

        $items = [];
        foreach ($ctx->domain(\ApiDataRosters::class)->officer_directory($kingdomId) as $r) {
            $role = OfficerRoles::map($r['role'] ?? null);
            $playerId = (int) ($r['mundane_id'] ?? 0);
            if ($role === null || $playerId <= 0) {
                continue; // an office outside the five shared roles, or a row whose holder is gone (J-2)
            }
            $parkId = (int) ($r['park_id'] ?? 0);
            $items[] = [
                'org_type' => $r['org_type'] === 'park' ? 'park' : 'kingdom',
                'kingdom_id' => (int) $r['kingdom_id'],
                'kingdom_name' => (string) $r['kingdom_name'],
                'park_id' => $parkId > 0 ? $parkId : null,
                'park_name' => $parkId > 0 ? (string) $r['park_name'] : null,
                'role' => $role,
                'player_id' => $playerId,
                'persona' => (string) ($r['persona'] ?? ''),
                'given_name' => self::text($r['given_name'] ?? null),
                'surname' => self::text($r['surname'] ?? null),
                'email' => self::text($r['email'] ?? null),
            ];
        }

        // J-2: an org officer list is presented against the org (the kingdom seat or the park), never the player.
        // The names and email are admin tier, which does not depend on the Subject; the org Subject only keeps the
        // officer-tier semantics of the shared officer lists should a field ever be added at that tier.
        return Result::collection(
            $items,
            'OfficerDirectoryEntry',
            null,
            static fn (array $e): Subject => $e['park_id'] !== null ? Subject::park((int) $e['park_id']) : Subject::kingdom((int) $e['kingdom_id']),
            ['count' => count($items)]
        );
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /** One roster page, cursor bound to the operation, the org and the filters. */
    private function roster(Context $ctx, string $opId, string $scopeType, int $scopeId, array $q): Result
    {
        $filters = [
            'scope_id' => $scopeId,
            'include_inactive' => (bool) ($q['include_inactive'] ?? false),
            'include_legends' => (bool) ($q['include_legends'] ?? false),
            'suspended' => isset($q['suspended']) ? (bool) $q['suspended'] : null,
        ];
        $after = null;
        if (isset($q['cursor'])) {
            // The cursor holds only the id of the last row returned (J-3); every row of a page is returned.
            $pos = Cursor::decode((string) $q['cursor'], $opId, $filters);
            if (!is_int($pos['id'] ?? null)) {
                throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Malformed cursor.');
            }
            $after = ['id' => $pos['id']];
        }
        $page = $ctx->domain(\ApiDataRosters::class)->roster_page($scopeType, $scopeId, $filters, (int) ($q['limit'] ?? self::DEFAULT_LIMIT), $after);
        $next = $page['next'] === null ? null : Cursor::encode($page['next'], $opId, $filters);

        // P2-16: a list of people is a per-person collection, so the name rules and the officer tier are evaluated
        // against each player.
        return Result::collection(
            array_map(self::mapRosterPlayer(...), $page['items']),
            'RosterPlayer',
            $next,
            static fn (array $p): Subject => Subject::player((int) $p['player_id'])
        );
    }

    private static function mapRosterPlayer(array $r): array
    {
        $parkId = (int) ($r['park_id'] ?? 0);
        $kingdomId = (int) ($r['kingdom_id'] ?? 0);
        $suspended = (int) ($r['suspended_now'] ?? 0) === 1;
        $roles = [];
        foreach ((array) ($r['officer_roles'] ?? []) as $office) {
            $role = OfficerRoles::map($office);
            if ($role !== null) {
                $roles[] = $role;
            }
        }
        return [
            'player_id' => (int) $r['mundane_id'],
            'persona' => (string) ($r['persona'] ?? ''),
            'given_name' => self::text($r['given_name'] ?? null),
            'surname' => self::text($r['surname'] ?? null),
            'park_id' => $parkId > 0 ? $parkId : null,
            'park_name' => $parkId > 0 ? self::text($r['park_name'] ?? null) : null,
            'kingdom_id' => $kingdomId > 0 ? $kingdomId : null,
            'kingdom_name' => $kingdomId > 0 ? self::text($r['kingdom_name'] ?? null) : null,
            'active' => (int) ($r['active'] ?? 0) === 1,
            'suspended' => $suspended,
            'suspended_until' => $suspended ? self::date($r['suspended_until'] ?? null) : null,
            'is_legend' => (int) ($r['is_legend'] ?? 0) === 1,
            'last_sign_in' => self::date($r['last_sign_in'] ?? null),
            'officer_roles' => $roles,
            'waivered' => (int) ($r['waivered'] ?? 0) === 1,
            'banned' => (int) ($r['penalty_box'] ?? 0) === 1,
        ];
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
