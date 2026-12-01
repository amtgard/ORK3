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
use Ork\Api\V2\Support\OfficerRoles;

/**
 * Rosters family, part 2 (catalog section 13): the officer reports over a park's or kingdom's players.
 * Part 1 (rosters, officer directory) is RostersResource; part 3 (the ladder grid) is RostersLadderGridResource.
 *
 * Sources (P2-22): authorizations are Report::GetAuthorizations (NESTED; its username is never mapped); dues paid is
 * Report::GetDuesPaidList (the `ork_dues` source; RAW: a bare [] when nothing is paid, else rows plus a status);
 * voting eligibility is Report::GetVotingEligible (RAW, no status on success); the status reconciliation is the bound
 * query ApiDataRosters::status_reconciliation_page (the legacy method's cache key collides park and kingdom ids).
 * Every list of people is a per-person collection (P2-16). No handler here uses `cached()`.
 */
final class RostersReportsResource
{
    private const DEFAULT_LIMIT = 50;
    /** Hard cap on the authorization roster (production: at most 16 holders on one org). */
    private const MAX_AUTHORIZATIONS = 500;
    /** Hard cap on the dues-paid list (production: at most 294 paid players in one kingdom). */
    private const MAX_DUES = 2000;
    /** Hard cap on the voting-eligible list (one kingdom's active players; production: at most about 6000). */
    private const MAX_VOTING = 20000;

    #[OA\Get(
        path: '/v2/reports/rosters/authorizations',
        operationId: 'listReportsRostersAuthorizations',
        summary: 'List the authorization grants over a park, kingdom, event or unit',
        description: 'Returns every grant held over the org named by `scope_type` and `scope_id` (at most 500; an org has about 16): the role, '
            . 'the holder\'s persona and the office it backs, if any. Real names are shown to officers over the org the '
            . 'report is for (whatever the holder\'s home park) and to admins. Never a username. Only officers with edit authority over the org (and admins) may call it.',
        tags: ['Reports'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'scope_type', in: 'query', required: true, description: 'The kind of org.', schema: new OA\Schema(type: 'string', enum: ['park', 'kingdom', 'event', 'unit'], example: 'park')),
            new OA\Parameter(name: 'scope_id', in: 'query', required: true, description: 'Id of that park, kingdom, event or unit.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The grants.', content: new OA\JsonContent(ref: '#/components/schemas/RosterAuthorizationListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'reports:read',
            'ork-policy' => ['name' => 'org', 'type' => 'query.scope_type', 'id' => 'query.scope_id', 'role' => 'edit'],
            'ork-cost' => 1,
            'ork-replaces' => ['Report/GetAuthorizations'],
        ]
    )]
    public function listAuthorizations(Request $request, Context $ctx): Result
    {
        [$type, $id] = $this->scope($ctx, $request->input['query']);
        $authType = ['park' => AUTH_PARK, 'kingdom' => AUTH_KINGDOM, 'event' => AUTH_EVENT, 'unit' => AUTH_UNIT][$type];
        // GetAuthorizations: NESTED status; Type and Id are a constant and an int, `Officers` is passed explicitly.
        $payload = DomainResult::nested($ctx->domain(\Report::class)->GetAuthorizations([
            'Type' => $authType, 'Id' => $id, 'Officers' => 'Both', 'Token' => $ctx->token(),
        ]))->orThrow()->payload();

        $items = [];
        foreach ((array) ($payload['Authorizations'] ?? []) as $a) {
            $playerId = (int) ($a['MundaneId'] ?? 0);
            $role = (string) ($a['Role'] ?? '');
            if ($playerId <= 0 || !in_array($role, ['edit', 'create', 'admin'], true)) {
                continue; // a grant without a holder
            }
            $items[] = [
                'authorization_id' => (int) $a['AuthorizationId'],
                'role' => $role,
                'player_id' => $playerId,
                'persona' => (string) ($a['Persona'] ?? ''),
                'officer_role' => OfficerRoles::map($a['OfficerRole'] ?? null),
                // The domain blanks names for a restricted holder; the Presenter applies the officer tier per holder.
                'given_name' => self::text($a['GivenName'] ?? null),
                'surname' => self::text($a['Surname'] ?? null),
                // UserName is never mapped (P2-22).
            ];
            if (count($items) >= self::MAX_AUTHORIZATIONS) {
                break;
            }
        }
        return Result::collection($items, 'RosterAuthorization', null, self::orgSubject($type, $id), ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/reports/rosters/dues-paid',
        operationId: 'listReportsRostersDuesPaid',
        summary: 'List the players with dues paid in a park or kingdom',
        description: 'Returns each player whose dues paid to the park or kingdom are current or for life (at most 2000; production has at most '
            . 'about 300), with the latest paid-through date; Legends and revoked dues are left out. Names, waiver and dues are shown to officers '
            . 'over the org the report is for (whatever the player\'s home park) and to admins. Only officers with edit authority over the org (and admins) may call it.',
        tags: ['Reports'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'scope_type', in: 'query', required: true, description: 'Whether `scope_id` is a park or a kingdom.', schema: new OA\Schema(type: 'string', enum: ['park', 'kingdom'], example: 'park')),
            new OA\Parameter(name: 'scope_id', in: 'query', required: true, description: 'Id of that park or kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The paid players.', content: new OA\JsonContent(ref: '#/components/schemas/DuesPaidEntryListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'reports:read',
            'ork-policy' => ['name' => 'org', 'type' => 'query.scope_type', 'id' => 'query.scope_id', 'role' => 'edit'],
            'ork-cost' => 1,
            'ork-replaces' => ['Report/GetDuesPaidList'],
        ]
    )]
    public function listDuesPaid(Request $request, Context $ctx): Result
    {
        [$type, $id] = $this->scope($ctx, $request->input['query']);
        // GetDuesPaidList is RAW: a bare [] when nothing is paid, else ['DuesPaidList' => rows, 'Status' => ...]. A read.
        $r = DomainResult::raw($ctx->domain(\Report::class)->GetDuesPaidList([
            'Type' => $type === 'park' ? AUTH_PARK : AUTH_KINGDOM, 'Id' => $id, 'Token' => $ctx->token(),
        ]))->orThrow()->payload();

        $items = [];
        foreach ((array) ($r['DuesPaidList'] ?? []) as $d) {
            $playerId = (int) ($d['MundaneId'] ?? 0);
            if ($playerId <= 0) {
                continue;
            }
            $kingdomId = (int) ($d['KingdomId'] ?? 0);
            $parkId = (int) ($d['ParkId'] ?? 0);
            $forLife = (int) ($d['DuesForLife'] ?? 0) === 1;
            $items[] = [
                'dues_id' => (int) $d['DuesId'],
                'player_id' => $playerId,
                'persona' => (string) ($d['Persona'] ?? ''),
                'kingdom_id' => $kingdomId > 0 ? $kingdomId : null,
                'kingdom_name' => $kingdomId > 0 ? self::text($d['KingdomName'] ?? null) : null,
                'park_id' => $parkId > 0 ? $parkId : null,
                'park_name' => $parkId > 0 ? self::text($d['ParkName'] ?? null) : null,
                'dues_from' => self::date($d['DuesFrom'] ?? null),
                'dues_until' => $forLife ? null : self::date($d['DuesUntil'] ?? null),
                'dues_for_life' => $forLife,
                'waivered' => (int) ($d['Waivered'] ?? 0) === 1,
                'given_name' => self::text($d['GivenName'] ?? null),
                'surname' => self::text($d['Surname'] ?? null),
            ];
            if (count($items) >= self::MAX_DUES) {
                break;
            }
        }
        return Result::collection($items, 'DuesPaidEntry', null, self::orgSubject($type, $id), ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/reports/voting-eligible',
        operationId: 'listReportsVotingEligible',
        summary: 'List a park\'s or kingdom\'s players against the voting rules',
        description: 'Returns every active player living in the park or kingdom, evaluated against the kingdom\'s stored voting rules: '
            . 'attendance in the window, membership time, waiver, dues and suspension, and whether that makes them eligible. '
            . '`meta.supported` is false (and the list empty) for a kingdom with no stored voting rules, as on the website. The waiver and '
            . 'dues columns are officer tier. Only officers with edit authority over the org (and admins) may call it.',
        tags: ['Reports'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'scope_type', in: 'query', required: true, description: 'Whether `scope_id` is a park or a kingdom.', schema: new OA\Schema(type: 'string', enum: ['park', 'kingdom'], example: 'kingdom')),
            new OA\Parameter(name: 'scope_id', in: 'query', required: true, description: 'Id of that park or kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The players.', content: new OA\JsonContent(ref: '#/components/schemas/VotingEligiblePlayerListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'reports:read',
            'ork-policy' => ['name' => 'org', 'type' => 'query.scope_type', 'id' => 'query.scope_id', 'role' => 'edit'],
            'ork-cost' => 5,
            'ork-replaces' => ['Report/GetVotingEligible'],
            'ork-list-meta' => [
                'supported' => ['type' => 'boolean', 'description' => 'False when the kingdom has no stored voting rules (the list is then empty).', 'example' => true],
            ],
        ]
    )]
    public function listVotingEligible(Request $request, Context $ctx): Result
    {
        [$type, $id] = $this->scope($ctx, $request->input['query']);
        $kingdomId = $type === 'kingdom' ? $id : (int) ($ctx->domain(\ApiFacts::class)->park_scope($id)['kingdom_id'] ?? 0);
        if (!in_array($kingdomId, array_map('intval', \VotingRules::supportedKingdomIds()), true)) {
            return Result::collection([], 'VotingEligiblePlayer', null, null, ['count' => 0, 'supported' => false]);
        }
        // GetVotingEligible is RAW with no Status on success (P2-22); only typed ids are passed, and no rule flag, so
        // the kingdom's stored rules apply.
        $r = DomainResult::raw($ctx->domain(\Report::class)->GetVotingEligible([
            'KingdomId' => $kingdomId, 'ParkId' => $type === 'park' ? $id : 0,
        ]))->orThrow()->payload();

        $items = [];
        foreach ((array) ($r['Players'] ?? []) as $p) {
            $duesUntil = self::date($p['DuesUntil'] ?? null);
            $items[] = [
                'player_id' => (int) $p['MundaneId'],
                'persona' => (string) ($p['Persona'] ?? ''),
                'park_id' => (int) $p['ParkId'],
                'park_name' => (string) ($p['ParkName'] ?? ''),
                'kingdom_id' => (int) $p['KingdomId'],
                'kingdom_name' => (string) ($p['KingdomName'] ?? ''),
                'eligible' => (bool) ($p['VotingEligible'] ?? false),
                'attendance_count' => (int) ($p['AttCount'] ?? 0),
                'member_since' => self::date($p['MemberSince'] ?? null),
                'membership_ok' => (bool) ($p['MembershipOk'] ?? false),
                'suspended' => (bool) ($p['Suspended'] ?? false),
                'suspended_until' => !empty($p['Suspended']) ? self::date($p['SuspendedUntil'] ?? null) : null,
                'province_eligible' => isset($p['ProvinceEligible']) ? (bool) $p['ProvinceEligible'] : null,
                'active_member' => isset($p['ActiveMember']) ? (bool) $p['ActiveMember'] : null,
                'active_knight' => (bool) ($p['ActiveKnight'] ?? false),
                'waivered' => (int) ($p['Waivered'] ?? 0) === 1,
                'dues_paid' => (bool) ($p['DuesOk'] ?? false),
                'dues_until' => $duesUntil === '9999-12-31' ? null : $duesUntil,
            ];
            if (count($items) >= self::MAX_VOTING) {
                break;
            }
        }
        return Result::collection($items, 'VotingEligiblePlayer', null, self::orgSubject($type, $id), ['count' => count($items), 'supported' => true]);
    }

    #[OA\Get(
        path: '/v2/reports/player-status-reconciliation',
        operationId: 'listReportsPlayerStatusReconciliation',
        summary: 'List players whose active flag disagrees with their attendance',
        description: 'Returns, one page at a time ordered by player id, the players of the park or kingdom (principalities included where it '
            . 'counts them in its statistics) in one `category`: `inactive_with_attendance` (marked inactive, but signed in during the last 6 '
            . 'months) or `active_without_attendance` (marked active, no sign-in for 24 months, member for longer than that). Legends, '
            . 'suspended players and players without a persona are left out. Real names are shown to officers over the org the report is '
            . 'for (whatever the player\'s home park) and to admins. Only officers with edit authority over the org (and admins) may call it.',
        tags: ['Reports'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'scope_type', in: 'query', required: true, description: 'Whether `scope_id` is a park or a kingdom.', schema: new OA\Schema(type: 'string', enum: ['park', 'kingdom'], example: 'park')),
            new OA\Parameter(name: 'scope_id', in: 'query', required: true, description: 'Id of that park or kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'category', in: 'query', required: true, description: 'Which mismatch to list.', schema: new OA\Schema(type: 'string', enum: ['inactive_with_attendance', 'active_without_attendance'], example: 'inactive_with_attendance')),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of players.', content: new OA\JsonContent(ref: '#/components/schemas/RosterStatusEntryListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'reports:read',
            'ork-policy' => ['name' => 'org', 'type' => 'query.scope_type', 'id' => 'query.scope_id', 'role' => 'edit'],
            'ork-cost' => 5,
            'ork-replaces' => ['Report/GetPlayerStatusReconciliation'],
        ]
    )]
    public function listStatusReconciliation(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        [$type, $id] = $this->scope($ctx, $q);
        $category = (string) $q['category'];
        $opId = 'listReportsPlayerStatusReconciliation';
        $filters = ['scope_type' => $type, 'scope_id' => $id, 'category' => $category];
        $after = null;
        if (isset($q['cursor'])) {
            $pos = Cursor::decode((string) $q['cursor'], $opId, $filters);
            if (!is_int($pos['id'] ?? null)) {
                throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Malformed cursor.');
            }
            $after = ['id' => $pos['id']];
        }
        $page = $ctx->domain(\ApiDataRosters::class)->status_reconciliation_page($type, $id, $category, (int) ($q['limit'] ?? self::DEFAULT_LIMIT), $after);
        $next = $page['next'] === null ? null : Cursor::encode($page['next'], $opId, $filters);

        $items = array_map(static function (array $r): array {
            $parkId = (int) ($r['park_id'] ?? 0);
            $kingdomId = (int) ($r['kingdom_id'] ?? 0);
            return [
                'player_id' => (int) $r['mundane_id'],
                'persona' => (string) $r['persona'],
                'park_id' => $parkId > 0 ? $parkId : null,
                'park_name' => $parkId > 0 ? self::text($r['park_name'] ?? null) : null,
                'kingdom_id' => $kingdomId > 0 ? $kingdomId : null,
                'kingdom_name' => $kingdomId > 0 ? self::text($r['kingdom_name'] ?? null) : null,
                'last_sign_in' => self::date($r['last_sign_in'] ?? null),
                'sign_in_count' => $r['sign_in_count'] === null ? null : (int) $r['sign_in_count'],
                'member_since' => self::date($r['member_since'] ?? null),
                'given_name' => self::text($r['given_name'] ?? null),
                'surname' => self::text($r['surname'] ?? null),
            ];
        }, $page['items']);
        return Result::collection($items, 'RosterStatusEntry', $next, self::orgSubject($type, $id));
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /**
     * The validated org of an `org(query.scope_type, query.scope_id, edit)` route. The policy has already allowed the
     * caller; an admin may still name an org that does not exist, which is a 404.
     *
     * @return array{0:string,1:int}
     */
    private function scope(Context $ctx, array $q): array
    {
        $type = (string) $q['scope_type'];
        $id = (int) $q['scope_id'];
        $facts = $ctx->domain(\ApiFacts::class);
        $found = match ($type) {
            'park' => $facts->park_scope($id),
            'kingdom' => $facts->kingdom_scope($id),
            'event' => $facts->event_scope($id),
            'unit' => $facts->unit_scope($id),
            default => null,
        };
        if ($found === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, ucfirst($type) . ' not found');
        }
        return [$type, $id];
    }

    /**
     * J-5: these reports are officer-only for the org the route names (`org(edit)`), so every row is evaluated against
     * that org: a park officer sees the names, waiver and dues of every row of their park's report, wherever the
     * player is homed.
     *
     * @return \Closure(array):Subject
     */
    private static function orgSubject(string $type, int $id): \Closure
    {
        $subject = match ($type) {
            'park' => Subject::park($id),
            'kingdom' => Subject::kingdom($id),
            'event' => Subject::event($id),
            default => Subject::unit($id),
        };
        return static fn (array $item): Subject => $subject;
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
