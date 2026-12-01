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
 * Players read II, the records every profile visitor sees (catalog section 3, task R-09): awards, classes,
 * milestones, ladder progress and the voting badge. Every route is policy `key` with a `player` argument, so an
 * unknown player is 404 before the handler runs. The sensitive reads (dues, dietary preferences, grants, beltline,
 * revoked awards, officer roles) are in PlayerPrivateResource.
 *
 * Source shapes (P2-41), so no handler reads the wrong one: GetPlayerClasses is NESTED; GetPlayerMilestones and
 * GetLadderProgress are FLAT with the list in `Detail` (DomainResult::detail()); GetVotingEligibleForPlayer is RAW.
 */
final class PlayerRecordsResource
{
    private const DEFAULT_LIMIT = 50;
    private const PEERAGE = ['none', 'knight', 'squire', 'man_at_arms', 'page', 'lords_page', 'master', 'paragon', 'apprentice', 'kingdom_level_award'];
    private const OFFICER_ROLE = ['none', 'kingdom', 'park', 'principality', 'bod', 'other_officer'];

    #[OA\Get(
        path: '/v2/players/{player_id}/awards',
        operationId: 'listPlayerAwards',
        summary: 'List a player\'s awards',
        description: 'Returns the awards and titles the player holds, newest first (by date, then by record id), one page at a time: '
            . 'the award, rank, who gave it and where, and the note the public profile shows (plain text). A few legacy records are '
            . 'flagged revoked yet still held by the player; like the website, this list keeps them. Awards stripped from the '
            . 'player are not listed here; their own list is restricted to officers. Pages are stable: records added while a client pages '
            . 'through never repeat or shift a row. Any application key may call it.',
        tags: ['Players'],
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PlayerId'),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of awards.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerAwardListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'players:read',
            'ork-policy' => ['name' => 'key', 'player' => 'path.player_id'],
            'ork-cost' => 1,
            'ork-person-level' => true,
            'ork-replaces' => ['Player/AwardsForPlayer', 'Search/PlayerAward'],
        ]
    )]
    public function listAwards(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $query = $request->input['query'];
        $limit = (int) ($query['limit'] ?? self::DEFAULT_LIMIT);

        // Every row of the query is returned to the caller, so the cursor is the last returned row's (date, id): both
        // are public on this route (wave 2A cursor rule).
        $filters = ['player_id' => $playerId];
        $after = null;
        if (isset($query['cursor'])) {
            $pos = Cursor::decode((string) $query['cursor'], 'listPlayerAwards', $filters);
            if (!is_string($pos['date'] ?? null) || !is_int($pos['id'] ?? null)) {
                throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Malformed cursor.');
            }
            $after = ['date' => $pos['date'], 'id' => $pos['id']];
        }
        $page = $ctx->domain(\ApiDataPlayerRecords::class)->awards_page($playerId, $limit, $after);
        $next = $page['next'] === null ? null : Cursor::encode($page['next'], 'listPlayerAwards', $filters);

        return Result::collection(
            array_map(self::mapAward(...), $page['rows']),
            'PlayerAward',
            $next,
            static fn (): Subject => Subject::player($playerId)
        );
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/classes',
        operationId: 'listPlayerClasses',
        summary: 'List a player\'s classes and credits',
        description: 'Returns every active class with the weeks and sign-ins the player has as that class and the credits toward its levels '
            . '(attendance plus bonus credits; reconciled credits are separate). Classes the player never played are listed with zeros. '
            . 'Any application key may call it; there is no keyless access. Cached for a minute.',
        tags: ['Players'],
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 200, description: 'The classes.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerClassListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'players:read',
            'ork-policy' => ['name' => 'key', 'player' => 'path.player_id'],
            'ork-cost' => 1,
            'ork-cache' => 60,
            'ork-person-level' => true,
            'ork-replaces' => ['Player/GetPlayerClasses'],
        ]
    )]
    public function listClasses(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        // NESTED status; the list is keyed by class id. The domain cache is keyed by player only and holds no
        // viewer-dependent data, so it is safe to call.
        $r = DomainResult::nested($ctx->domain(\Player::class)->GetPlayerClasses(['MundaneId' => $playerId]))->orThrow();
        $items = [];
        foreach ((array) ($r->payload()['Classes'] ?? []) as $c) {
            $items[] = [
                'class_id' => (int) $c['ClassId'],
                'class_name' => (string) $c['ClassName'],
                'weeks' => (int) $c['Weeks'],
                'attendances' => (int) $c['Attendances'],
                'credits' => (float) $c['Credits'],
                'bonus_credits' => (float) $c['BonusCredits'],
                'reconciled_credits' => $c['Reconciled'] === null ? null : (float) $c['Reconciled'],
            ];
        }
        usort($items, static fn (array $a, array $b): int => $a['class_id'] <=> $b['class_id']);
        return Result::collection($items, 'PlayerClass', null, static fn (): Subject => Subject::player($playerId), ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/milestones',
        operationId: 'listPlayerMilestones',
        summary: 'List a player\'s milestones',
        description: 'Returns the player\'s timeline, oldest first: their first sign-in, knighthood, master and paragon awards, titles, offices '
            . 'and the custom milestones they added. Milestone types the player switched off on their profile (custom ones included) are left out for every viewer. Beltline relationships are not part of it (they are a restricted read). Any application key may call it.',
        tags: ['Players'],
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 200, description: 'The milestones.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerMilestoneListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'players:read',
            'ork-policy' => ['name' => 'key', 'player' => 'path.player_id'],
            'ork-cost' => 1,
            'ork-person-level' => true,
            'ork-replaces' => ['Player/GetPlayerMilestones'],
        ]
    )]
    public function listMilestones(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        // FLAT: the list is the result's Detail (P2-41). No beltline rows are passed, so no associate milestones.
        $rows = DomainResult::flat($ctx->domain(\Player::class)->GetPlayerMilestones(['MundaneId' => $playerId, 'Awards' => $this->awardRows($ctx, $playerId)]))->orThrow()->detail();
        // The player's own hide settings apply to every viewer, custom milestones included (profile template).
        $hidden = $ctx->domain(\ApiDataPlayerRecords::class)->milestone_hidden_types($playerId);
        $items = [];
        foreach (is_array($rows) ? $rows : [] as $m) {
            if (in_array((string) ($m['type'] ?? 'custom'), $hidden, true)) {
                continue;
            }
            $items[] = [
                'type' => (string) ($m['type'] ?? 'custom'),
                'date' => self::text($m['date'] ?? null),
                'icon' => (string) ($m['icon'] ?? ''),
                'description' => (string) ($m['description'] ?? ''),
                'milestone_id' => self::id($m['milestoneId'] ?? null),
            ];
        }
        return Result::collection($items, 'PlayerMilestone', null, static fn (): Subject => Subject::player($playerId), ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/ladder-progress',
        operationId: 'listPlayerLadderProgress',
        summary: 'List a player\'s ladder progress',
        description: 'Returns the player\'s progress on each ladder award they hold or have mastered: the rank reached, the ladder\'s maximum, '
            . 'whether they hold the Master award, and the ids of their award records that count. The rank is flagged approximate when it is inferred from '
            . 'the number of awards rather than a recorded rank. Any application key may call it.',
        tags: ['Players'],
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 200, description: 'The ladders.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerLadderProgressListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'players:read',
            'ork-policy' => ['name' => 'key', 'player' => 'path.player_id'],
            'ork-cost' => 1,
            'ork-person-level' => true,
            'ork-replaces' => ['Player/GetLadderProgress'],
        ]
    )]
    public function listLadderProgress(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        // FLAT: the tiles are the result's Detail (P2-41).
        $rows = DomainResult::flat($ctx->domain(\Player::class)->GetLadderProgress(['MundaneId' => $playerId, 'Awards' => $this->awardRows($ctx, $playerId)]))->orThrow()->detail();
        $items = [];
        foreach (is_array($rows) ? $rows : [] as $t) {
            $items[] = [
                'award_id' => (int) $t['AwardId'],
                'name' => (string) $t['Name'],
                'short_name' => (string) $t['Short'],
                'rank' => (int) $t['Rank'],
                'max_rank' => (int) $t['MaxRank'],
                'has_master' => (bool) $t['HasMaster'],
                'approximate' => (bool) $t['Approx'],
                'player_award_ids' => array_values(array_map('intval', (array) ($t['AwardsIds'] ?? []))),
            ];
        }
        return Result::collection($items, 'PlayerLadderProgress', null, static fn (): Subject => Subject::player($playerId), ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/voting-eligibility',
        operationId: 'getPlayerVotingEligibility',
        summary: 'Get a player\'s voting-eligibility badge',
        description: 'Returns the booleans the public profile\'s voting badge shows: whether the kingdom has voting rules, whether the player is eligible under '
            . 'them, and the province, active-knight and active-member flags. It never shows attendance counts, dues or waiver status. `kingdom_id` checks '
            . 'the player against another kingdom\'s rules; by default their home kingdom is used. A retired player is never eligible. Any application key may call it.',
        tags: ['Players'],
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PlayerId'),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Check the player against this kingdom\'s rules instead of their home kingdom.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 3)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The badge.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerVotingEligibilityEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'players:read',
            'ork-policy' => ['name' => 'key', 'player' => 'path.player_id'],
            'ork-cost' => 1,
            'ork-person-level' => false, // badge booleans only, the same the logged-out profile shows
            'ork-replaces' => ['Report/GetVotingEligibleForPlayer'],
        ]
    )]
    public function getVotingEligibility(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $report = $ctx->domain(\Report::class);
        // RAW: a bare array; deliberately ungated on the website (the badge is on the public profile), empty for inactive players.
        $r = $report->GetVotingEligibleForPlayer(['MundaneId' => $playerId, 'KingdomId' => (int) ($request->input['query']['kingdom_id'] ?? 0)]);
        $kingdomId = (int) ($r['KingdomId'] ?? 0);
        $supported = $kingdomId > 0 && in_array($kingdomId, array_map('intval', (array) ($report->GetVotingRules(['KingdomId' => 0])['SupportedKingdomIds'] ?? [])), true);
        $p = $supported ? (array) (($r['Players'] ?? [])[0] ?? []) : [];
        $member = $p['ActiveMember'] ?? null;
        return Result::ok([
            'kingdom_id' => $kingdomId > 0 ? $kingdomId : null,
            'supported' => $supported,
            'eligible' => !empty($p['VotingEligible']),
            'province_mode' => $supported && !empty($r['ProvinceMode']),
            'province_eligible' => !empty($p['ProvinceEligible']),
            'active_knight' => !empty($p['ActiveKnight']),
            'active_member' => $member === null ? null : (bool) $member,
            'exclude_online' => $supported && !empty($r['ExcludeOnline']),
        ], 'PlayerVotingEligibility', Subject::player($playerId));
    }

    /** The player's award rows for the domain's milestone and ladder computations (AwardsId 0: no single-row lookup). */
    private function awardRows(Context $ctx, int $playerId): array
    {
        $r = $ctx->domain(\Player::class)->AwardsForPlayer(['MundaneId' => $playerId, 'AwardsId' => 0]);
        return is_array($r['Awards'] ?? null) ? $r['Awards'] : [];
    }

    // ---- mapping ----------------------------------------------------------------------------------------------

    private static function mapAward(array $r): array
    {
        $peerage = self::slug($r['peerage'] ?? null, self::PEERAGE);
        $role = self::slug($r['officer_role'] ?? null, self::OFFICER_ROLE);
        $rank = (int) ($r['rank'] ?? 0);
        $title = (int) ($r['title_class'] ?? 0);
        return [
            'player_award_id' => (int) $r['awards_id'],
            'award_id' => self::id($r['award_id'] ?? null),
            'kingdom_award_id' => self::id($r['kingdomaward_id'] ?? null),
            'name' => (string) ($r['display_name'] ?? ''),
            'rank' => $rank > 0 ? $rank : null,
            'date' => self::text($r['date'] ?? null),
            'given_by_id' => self::id($r['given_by_id'] ?? null),
            'given_by' => self::text($r['given_by'] ?? null),
            'entered_by_id' => self::id($r['by_whom_id'] ?? null),
            'entered_by' => self::text($r['entered_by'] ?? null),
            'note' => self::text($r['note'] ?? null),
            'park_id' => self::id($r['at_park_id'] ?? null),
            'park_name' => self::text($r['park_name'] ?? null),
            'kingdom_id' => self::id($r['at_kingdom_id'] ?? null),
            'kingdom_name' => self::text($r['kingdom_name'] ?? null),
            'event_id' => self::id($r['at_event_id'] ?? null),
            'event_name' => self::text($r['event_name'] ?? null),
            'is_ladder' => (int) ($r['is_ladder'] ?? 0) === 1,
            'is_title' => (int) ($r['is_title'] ?? 0) === 1,
            'title_class' => $title > 0 ? $title : null,
            'officer_role' => $role,
            'peerage' => $peerage,
        ];
    }

    /** A domain enum word ('Man-At-Arms', 'other-officer') as the API's snake_case value; anything unknown is 'none'. */
    private static function slug(mixed $v, array $allowed): string
    {
        $s = str_replace('-', '_', strtolower(trim((string) $v)));
        return in_array($s, $allowed, true) ? $s : 'none';
    }

    private static function id(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    private static function text(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = (string) $v;
        return trim($s) === '' ? null : $s;
    }
}
