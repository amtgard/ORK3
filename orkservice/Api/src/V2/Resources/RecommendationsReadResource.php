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
 * Recommendations read, part 1 (catalog section 10, R-15.1): the list, the badge count, the dismissed list and the
 * "already recommended" peers.
 *
 * Viewer identity (why this is the Opus task): the viewer the domain filters for is ALWAYS the Principal. Every domain
 * call gets `Token => $ctx->token()` (RecommendationVisibility keys Monarchy Only rows on the token) and, where the
 * method takes one, `RequestedBy => $ctx->actorId()` (viewer flags and anonymous-recommender masking). No request
 * value is ever passed as a viewer, and `Search` is never passed (PlayerAwardRecommendationsPage puts it through
 * `addslashes`).
 *
 * The kingdom gate (P2-13): a kingdom whose `AwardRecsPublic` is off shows its recommendations only to its officers
 * (`kingdom(create)`, admins pass), as the website's report and panel do. The gate always runs through
 * `$ctx->authorize` with a fact reference to the request's id, never a resolved literal.
 */
final class RecommendationsReadResource extends RecommendationMapping
{
    /** GetPeerAwardRecommendations is capped at 5 by the domain. */
    private const MAX_PEERS = 5;

    #[OA\Get(
        path: '/v2/recommendations',
        operationId: 'listRecommendations',
        summary: 'List award recommendations for a kingdom, park or player',
        description: 'Returns the award recommendations of one kingdom (with its counted principalities), one park or one player, grouped by '
            . 'player, award and rank, oldest-first groups last (newest recommendation date first). Exactly one of `kingdom_id`, `park_id` or '
            . '`player_id` is required. A kingdom that has not made its recommendations public (its `award_recs_public` setting), or whose counted principalities include '
            . 'one that has not, shows them only to its officers with create authority and to admins: anyone else gets 401 without a session token and 403 (404 for a '
            . 'park or player scope) with one. Monarchy Only recommendations are listed only to the officers they are meant for. Dismissed '
            . 'recommendations are included only with `include_dismissed=true`, which needs the same officer authority. Pages use an offset '
            . 'held in the signed cursor: a recommendation added or removed while a client pages through may shift one row.',
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'List the recommendations of this kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'List the recommendations of players whose home park is this park.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'player_id', in: 'query', required: false, description: 'List the recommendations of this player.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12)),
            new OA\Parameter(name: 'include_dismissed', in: 'query', required: false, description: 'True also lists dismissed recommendations (officers only).', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of recommendation groups.', content: new OA\JsonContent(ref: '#/components/schemas/RecommendationGroupListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'recommendations:read',
            'ork-policy' => ['name' => 'key'],
            'ork-cost' => 5,
            'ork-person-level' => true,
            'ork-replaces' => ['Report/PlayerAwardRecommendations', 'Report/PlayerAwardRecommendationsPage'],
        ]
    )]
    public function list(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        [$scope, $id] = self::oneScope($q);
        $kingdomId = self::scopeKingdom($ctx, $scope, $id);
        $includeDismissed = !empty($q['include_dismissed']);
        $public = $scope === 'kingdom' ? self::rollupPublic($ctx, $kingdomId) : self::recsPublic($ctx, $kingdomId);
        if ($includeDismissed || !$public) {
            $ctx->authorize(self::kingdomCreate($scope));
        }

        $limit = (int) ($q['limit'] ?? 50);
        // The cursor holds only an offset into THIS viewer's visible groups (the domain applies the visibility predicate
        // in SQL before paging), so it carries nothing about a hidden row; it is bound to the scope and the viewer.
        $filters = ['scope' => $scope, 'id' => $id, 'include_dismissed' => $includeDismissed, 'viewer' => $ctx->actorId()];
        $offset = self::offsetFrom($q, 'listRecommendations', $filters);

        $report = $ctx->domain(\Report::class);
        if ($scope === 'player') {
            // PlayerAwardRecommendationsPage has no player filter (it would be unscoped), so a player's list is the
            // per-player reader, grouped the same way. Its cache is viewer-agnostic and the visibility filter runs
            // after the cache read (P2-34). One player has at most ~120 recommendations (dev snapshot max 117).
            $raw = DomainResult::raw($report->PlayerAwardRecommendations([
                'PlayerId' => $id,
                'KingdomId' => 0,
                'ParkId' => 0,
                'IncludeDismissed' => $includeDismissed,
                'Token' => $ctx->token(),
                'RequestedBy' => $ctx->actorId(),
            ]))->payload();
            $groups = $report->groupRecommendations((array) ($raw['AwardRecommendations'] ?? []));
            usort($groups, static fn (array $a, array $b): int => [(string) ($b['OldestDate'] ?? ''), (int) $b['RepRecId']] <=> [(string) ($a['OldestDate'] ?? ''), (int) $a['RepRecId']]);
            $page = array_slice($groups, $offset, $limit);
            $hasMore = $offset + $limit < count($groups);
            $nextOffset = $offset + count($page);
        } else {
            $res = DomainResult::raw($report->PlayerAwardRecommendationsPage([
                'KingdomId' => $scope === 'kingdom' ? $id : 0,
                'ParkId' => $scope === 'park' ? $id : 0,
                'Eligibility' => 'all',
                'SortKey' => 'date',
                'SortDir' => 'desc',
                'IncludeDismissed' => $includeDismissed,
                'Limit' => $limit,
                'Offset' => $offset,
                'SkipCount' => true,
                'Token' => $ctx->token(),
                'RequestedBy' => $ctx->actorId(),
            ]))->payload();
            $page = (array) ($res['Groups'] ?? []);
            $nextOffset = (int) ($res['NextOffset'] ?? $offset);
            $hasMore = !empty($res['HasMore']) && $nextOffset > $offset;
        }

        $admin = self::viewerIsAdmin($ctx);
        $items = array_map(static fn (array $g): array => self::group($g, $admin), $page);
        $next = $hasMore ? Cursor::encode(['offset' => $nextOffset], 'listRecommendations', $filters) : null;

        return Result::collection($items, 'RecommendationGroup', $next, static fn (array $g): Subject => Subject::player((int) $g['player_id']));
    }

    #[OA\Get(
        path: '/v2/recommendations/count',
        operationId: 'getRecommendationsCount',
        summary: 'Count a kingdom\'s live recommendations',
        description: 'Returns how many live recommendations of the kingdom (with its counted principalities) the caller may see: the number '
            . 'the website shows on the kingdom\'s Recommendations tab. When the kingdom keeps its recommendations private and the caller '
            . 'is not one of its officers with create authority (or an admin), only the caller\'s own recommendations are counted and '
            . '`mine_only` is true. Monarchy Only recommendations count only for the officers who may see them. Needs a signed-in caller.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: true, description: 'The kingdom to count.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The count.', content: new OA\JsonContent(ref: '#/components/schemas/RecommendationCountEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'recommendations:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1]
    )]
    public function count(Request $request, Context $ctx): Result
    {
        $kingdomId = (int) $request->input['query']['kingdom_id'];
        if ($ctx->domain(\ApiFacts::class)->kingdom_scope($kingdomId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found');
        }
        $all = self::rollupPublic($ctx, $kingdomId);
        if (!$all) {
            // Website parity (Kingdom profile): officers see the whole count, everyone else only their own recommendations.
            try {
                $ctx->authorize(self::kingdomCreate('kingdom'));
                $all = true;
            } catch (Problem $e) {
                if ($e->status !== 403) {
                    throw $e;
                }
            }
        }
        $req = ['KingdomId' => $kingdomId, 'Token' => $ctx->token()];
        if (!$all) {
            $req['RecommendedBy'] = $ctx->actorId();
        }
        $n = (int) DomainResult::raw($ctx->domain(\Report::class)->PlayerAwardRecommendationsCount($req))->payload();

        return Result::ok(['kingdom_id' => $kingdomId, 'count' => $n, 'mine_only' => !$all], 'RecommendationCount');
    }

    #[OA\Get(
        path: '/v2/recommendations/deleted',
        operationId: 'listRecommendationsDeleted',
        summary: 'List dismissed recommendations of a kingdom or park',
        description: 'Returns the dismissed (soft-deleted) recommendations of a kingdom (with its counted principalities) or a park, most '
            . 'recently dismissed first, with who dismissed them. For officers with create authority over that kingdom or park, and admins. '
            . 'Monarchy Only recommendations are listed only to the officers they are meant for. Pages use an offset held in the signed cursor.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'scope_type', in: 'query', required: true, description: 'Whether `scope_id` is a kingdom or a park.', schema: new OA\Schema(type: 'string', enum: ['kingdom', 'park'], example: 'kingdom')),
            new OA\Parameter(name: 'scope_id', in: 'query', required: true, description: 'Kingdom or park id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of dismissed recommendations.', content: new OA\JsonContent(ref: '#/components/schemas/RecommendationDismissalListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'recommendations:read',
            'ork-policy' => ['name' => 'org', 'type' => 'query.scope_type', 'id' => 'query.scope_id', 'role' => 'create'],
            'ork-cost' => 1,
        ]
    )]
    public function deleted(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $type = (string) $q['scope_type'];
        $id = (int) $q['scope_id'];
        $limit = (int) ($q['limit'] ?? 50);
        $filters = ['scope_type' => $type, 'scope_id' => $id, 'viewer' => $ctx->actorId()];
        $offset = self::offsetFrom($q, 'listRecommendationsDeleted', $filters);

        $res = DomainResult::raw($ctx->domain(\Report::class)->DeletedAwardRecommendations([
            'KingdomId' => $type === 'kingdom' ? $id : 0,
            'ParkId' => $type === 'park' ? $id : 0,
            'PlayerId' => 0,
            'Limit' => $limit,
            'Offset' => $offset,
            'Token' => $ctx->token(),
        ]))->payload();
        $rows = (array) ($res['AwardRecommendations'] ?? []);
        $admin = self::viewerIsAdmin($ctx);
        $items = array_map(static fn (array $r): array => self::dismissal($r, $admin), $rows);
        $next = count($rows) >= $limit ? Cursor::encode(['offset' => $offset + count($rows)], 'listRecommendationsDeleted', $filters) : null;

        return Result::collection($items, 'RecommendationDismissal', $next, static fn (array $r): Subject => Subject::player((int) $r['player_id']));
    }

    #[OA\Get(
        path: '/v2/recommendations/peers',
        operationId: 'listRecommendationsPeers',
        summary: 'List existing recommendations for the same award',
        description: 'Returns up to five live recommendations other players already made for this player, award and rank (the caller\'s own '
            . 'are left out), so a client can warn before a duplicate is filed, as the website\'s recommend form does. Anonymous '
            . 'recommenders are not named, and Monarchy Only recommendations are listed only to the officers they are meant for. Needs a '
            . 'signed-in caller. It answers in a kingdom that keeps its recommendations private too, as the website\'s recommend form does.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'player_id', in: 'query', required: true, description: 'The recommended player.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12)),
            new OA\Parameter(name: 'kingdom_award_id', in: 'query', required: true, description: 'The kingdom award recommended.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 512)),
            new OA\Parameter(name: 'rank', in: 'query', required: false, description: 'The rank recommended; 0 (the default) for an award without ranks.', schema: new OA\Schema(type: 'integer', minimum: 0, maximum: 100, default: 0, example: 4)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The existing recommendations (at most five).', content: new OA\JsonContent(ref: '#/components/schemas/RecommendationPeerListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'recommendations:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['Player/GetPeerAwardRecommendations']]
    )]
    public function peers(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $rows = DomainResult::raw($ctx->domain(\Player::class)->GetPeerAwardRecommendations(
            (int) $q['player_id'],
            (int) $q['kingdom_award_id'],
            (int) ($q['rank'] ?? 0),
            $ctx->actorId(),
            $ctx->token()
        ))->payload();
        $items = [];
        foreach (array_slice((array) $rows, 0, self::MAX_PEERS) as $r) {
            $anon = !empty($r['IsAnonymous']);
            $items[] = [
                'date_recommended' => self::date($r['DateRecommended'] ?? null),
                'is_anonymous' => $anon,
                'recommended_by_persona' => $anon ? null : self::text($r['RecommendedByName'] ?? null),
            ];
        }

        return Result::collection($items, 'RecommendationPeer', null, null, ['count' => count($items)]);
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /** @return array{0:string,1:int} the one scope the query names; 422 unless exactly one is given */
    private static function oneScope(array $q): array
    {
        $given = [];
        foreach (['kingdom' => 'kingdom_id', 'park' => 'park_id', 'player' => 'player_id'] as $scope => $name) {
            if (isset($q[$name])) {
                $given[$scope] = (int) $q[$name];
            }
        }
        if (count($given) !== 1) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Exactly one scope is required', null, [
                ['field' => 'query.kingdom_id', 'code' => 'one_of', 'message' => 'Give exactly one of kingdom_id, park_id or player_id.'],
            ]);
        }
        return [array_key_first($given), reset($given)];
    }

    /** The kingdom whose AwardRecsPublic setting governs the scope; 404 when the scope's row does not exist. */
    private static function scopeKingdom(Context $ctx, string $scope, int $id): int
    {
        $facts = $ctx->domain(\ApiFacts::class);
        $row = match ($scope) {
            'kingdom' => $facts->kingdom_scope($id) === null ? null : ['kingdom_id' => $id],
            'park' => $facts->park_scope($id),
            default => $facts->player_scope($id),
        };
        if ($row === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, ucfirst($scope) . ' not found');
        }
        return (int) $row['kingdom_id'];
    }

    private static function offsetFrom(array $q, string $opId, array $filters): int
    {
        if (!isset($q['cursor'])) {
            return 0;
        }
        $pos = Cursor::decode((string) $q['cursor'], $opId, $filters);
        if (!is_int($pos['offset'] ?? null) || $pos['offset'] < 0) {
            throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Malformed cursor.');
        }
        return $pos['offset'];
    }
}
