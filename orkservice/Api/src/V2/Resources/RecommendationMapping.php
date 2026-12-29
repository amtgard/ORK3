<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Subject;
use Ork\Api\Kernel\Tier;
use Ork\Api\V2\Support\Values;

/**
 * Value mapping, the kingdom gate and the single-recommendation gate shared by the recommendation read resources
 * and write resources. No handlers, no SQL.
 */
abstract class RecommendationMapping
{
    private const LEVELS = [0 => 'public', 1 => 'park', 2 => 'kingdom'];

    /**
     * The admin TIER, not the raw admin grant: an admin whose key lacks admin:read is capped at officer, so
     * anonymous recommenders stay masked for them although the domain (which sees only the actor id) unmasked them.
     */
    protected static function viewerIsAdmin(Context $ctx): bool
    {
        return in_array(Tier::ADMIN, $ctx->tierFor(Subject::none()), true);
    }

    protected static function group(array $g, bool $admin): array
    {
        $members = array_map(static fn (array $m): array => self::recommendation($m, $admin), (array) ($g['Members'] ?? []));
        return [
            'player_id' => (int) $g['MundaneId'],
            'persona' => (string) ($g['Persona'] ?? ''),
            'park_id' => Values::id($g['ParkId'] ?? 0),
            'kingdom_award_id' => Values::id($g['KingdomAwardId'] ?? 0),
            'award_name' => self::text($g['AwardName'] ?? null),
            'rank' => Values::id($g['Rank'] ?? 0),
            'is_ladder' => !empty($g['IsLadder']),
            'already_has' => !empty($g['AlreadyHas']),
            'covered_by_master' => !empty($g['CoveredByMaster']),
            'current_rank' => Values::id($g['CurrentRank'] ?? 0),
            'is_retired' => !empty($g['IsRetired']),
            'is_legend' => !empty($g['IsLegend']),
            'oldest_date' => self::date($g['OldestDate'] ?? null),
            'oldest_age_days' => (int) ($g['OldestAgeDays'] ?? 0),
            'support_count' => (int) ($g['SupportCount'] ?? 0),
            'passed_to_local' => !empty($g['PassedToLocal']),
            'monarchy_only' => self::level($g['MonarchyOnlyLevel'] ?? 0),
            'is_dismissed' => !empty($g['IsDismissed']),
            'dismissed_at' => self::text($g['DismissedAt'] ?? null),
            'is_snoozed' => !empty($g['IsSnoozed']),
            'recommendation_ids' => array_map('intval', (array) ($g['MemberRecIds'] ?? [])),
            'members' => $members,
        ];
    }

    /** One row of Report::PlayerAwardRecommendations (already visibility-filtered by the domain). */
    protected static function recommendation(array $r, bool $admin): array
    {
        $anon = !empty($r['IsAnonymous']);
        $hide = $anon && !$admin;
        return [
            'recommendation_id' => (int) $r['RecommendationsId'],
            'player_id' => (int) $r['MundaneId'],
            'persona' => (string) ($r['Persona'] ?? ''),
            'park_id' => Values::id($r['ParkId'] ?? 0),
            'park_name' => self::text($r['ParkName'] ?? null),
            'kingdom_id' => Values::id($r['KingdomId'] ?? 0),
            'kingdom_name' => self::text($r['KingdomName'] ?? null),
            'award_id' => Values::id($r['AwardId'] ?? 0),
            'kingdom_award_id' => Values::id($r['KingdomAwardId'] ?? 0),
            'award_name' => self::text($r['AwardName'] ?? null),
            'rank' => Values::id($r['Rank'] ?? 0),
            'is_ladder' => !empty($r['IsLadder']),
            'date_recommended' => self::date($r['DateRecommended'] ?? null),
            'reason' => self::text($r['Reason'] ?? null),
            'is_anonymous' => $anon,
            'recommended_by_id' => $hide ? null : Values::id($r['RecommendedById'] ?? 0),
            'recommended_by_persona' => $hide ? null : self::text($r['RecommendedByName'] ?? null),
            'passed_to_local' => !empty($r['PassedToLocal']),
            'monarchy_only' => self::level($r['MonarchyOnlyLevel'] ?? 0),
            'already_has' => !empty($r['AlreadyHas']),
            'is_retired' => !empty($r['IsRetired']),
            'is_legend' => !empty($r['IsLegend']),
            'seconds_count' => (int) ($r['SecondsCount'] ?? 0),
            'is_dismissed' => !empty($r['IsDismissed']),
            'dismissed_at' => !empty($r['IsDismissed']) ? self::text($r['DismissedAt'] ?? null) : null,
            'is_snoozed' => !empty($r['IsSnoozed']),
            'is_on_court' => !empty($r['IsOnCourt']),
        ];
    }

    /** One row of Report::DeletedAwardRecommendations, which does not mask anonymous recommenders itself. */
    protected static function dismissal(array $r, bool $admin): array
    {
        $anon = (int) ($r['MaskGiver'] ?? 0) === 1;
        $hide = $anon && !$admin;
        return [
            'recommendation_id' => (int) $r['RecommendationsId'],
            'player_id' => (int) $r['MundaneId'],
            'persona' => self::text($r['Persona'] ?? null),
            'park_id' => Values::id($r['ParkId'] ?? 0),
            'park_name' => self::text($r['ParkName'] ?? null),
            'kingdom_id' => Values::id($r['KingdomId'] ?? 0),
            'kingdom_name' => self::text($r['KingdomName'] ?? null),
            'award_id' => Values::id($r['AwardId'] ?? 0),
            'kingdom_award_id' => Values::id($r['KingdomAwardId'] ?? 0),
            'award_name' => self::text($r['AwardName'] ?? null),
            'rank' => Values::id($r['Rank'] ?? 0),
            'date_recommended' => self::date($r['DateRecommended'] ?? null),
            'reason' => self::text($r['Reason'] ?? null),
            'is_anonymous' => $anon,
            'recommended_by_id' => $hide ? null : Values::id($r['RecommendedById'] ?? 0),
            'recommended_by_persona' => $hide ? null : self::text($r['RecommendedByName'] ?? null),
            'dismissed_at' => self::text($r['DeletedAt'] ?? null),
            'dismissed_by_id' => Values::id($r['DeletedById'] ?? 0),
            'dismissed_by_persona' => self::text($r['DeletedByName'] ?? null),
        ];
    }

    /** One row of Player::seconds_for_recommendations. */
    protected static function second(array $s): array
    {
        return [
            'second_id' => (int) $s['RecommendationSecondsId'],
            'supporter_id' => (int) $s['SupporterMundaneId'],
            'supporter_persona' => self::text($s['SupporterName'] ?? null),
            'notes' => self::text($s['Notes'] ?? null),
            'created_at' => Values::utc($s['CreatedAt'] ?? null), // the column default, where updated_at is PHP's date()
            'updated_at' => self::text($s['UpdatedAt'] ?? null),
        ];
    }

    protected static function level(mixed $v): string
    {
        return self::LEVELS[(int) $v] ?? 'kingdom';
    }

    protected static function text(mixed $v): ?string
    {
        return $v === null || trim((string) $v) === '' ? null : (string) $v;
    }

    /** 'Y-m-d' (or a datetime) to 'Y-m-d'; empty and zero dates to null. */
    protected static function date(mixed $v): ?string
    {
        $s = trim((string) $v);
        return $s === '' || str_starts_with($s, '0000-00-00') ? null : substr($s, 0, 10);
    }

    /** `kingdom(create)` over the scope's kingdom, through a fact reference to the request's own id. */
    protected static function kingdomCreate(string $scope): array
    {
        $id = match ($scope) {
            'kingdom' => 'query.kingdom_id',
            'park' => ['fact' => 'park', 'id' => 'query.park_id', 'field' => 'kingdom_id'],
            default => ['fact' => 'player', 'id' => 'query.player_id', 'field' => 'kingdom_id'],
        };
        return ['name' => 'kingdom', 'id' => $id, 'role' => 'create'];
    }

    /** `AwardRecsPublic` of the kingdom: true when the row is missing (website default); a player with no kingdom has no setting. */
    protected static function recsPublic(Context $ctx, int $kingdomId): bool
    {
        if ($kingdomId <= 0) {
            return true;
        }
        static $memo = null; // a batch asks once per recommendation
        $memo ??= new \WeakMap();
        $known = $memo[$ctx] ?? [];
        if (!isset($known[$kingdomId])) {
            $known[$kingdomId] = self::readRecsPublic($ctx, $kingdomId);
            $memo[$ctx] = $known;
        }
        return $known[$kingdomId];
    }

    private static function readRecsPublic(Context $ctx, int $kingdomId): bool
    {
        $stored = $ctx->domain(\ApiDataKingdoms::class)->public_configuration($kingdomId, ['AwardRecsPublic']);
        if (!array_key_exists('AwardRecsPublic', $stored)) {
            return true;
        }
        $v = json_decode(stripslashes((string) $stored['AwardRecsPublic']), true);
        $v = json_last_error() === JSON_ERROR_NONE ? $v : $stored['AwardRecsPublic'];
        return is_scalar($v) && (int) $v === 1;
    }

    /**
     * A kingdom scope reads the kingdom together with the principalities the domain rolls into it
     * (Kingdom::GetStatsKingdomIds, when IncludePrincipalityInStatistics is on). Every kingdom in that set must be
     * public; one private principality makes the whole rollup officer-only. Officers of the parent pass,
     * since their authority covers its principalities.
     */
    protected static function rollupPublic(Context $ctx, int $kingdomId): bool
    {
        foreach ((array) $ctx->domain(\Kingdom::class)->GetStatsKingdomIds($kingdomId) as $kid) {
            if (!self::recsPublic($ctx, (int) $kid)) {
                return false;
            }
        }
        return self::recsPublic($ctx, $kingdomId);
    }

    /**
     * Throws 404 unless the actor may see this recommendation (moved from RecommendationsItemResource::visible,
     * so the writes run the same gate). It answers 404, never 403, so it is no existence oracle:
     *   1. RecommendationVisibility::canSeeRecId(actor, id) (Monarchy Only, measured against the recipient's own kingdom
     *      and park; the actor is the Principal, never a request value);
     *   2. a dismissed recommendation (unless `$dismissed`, for restore), or one about a suspended player
     *      (mundane.suspended, as the readers filter), is not live and answers 404;
     *   3. the private-kingdom gate on the recipient's kingdom: when it keeps its recommendations private, only the
     *      author and officers with create authority (and admins) see it, through `$ctx->authorize` with a fact
     *      reference to the recommendation and `hidden: true`.
     * `$idRef` is the fact reference's id: the path parameter on a `/{recommendation_id}` route, the literal id for a
     * batch member. `$kingdomMemo` (a batch) keeps step 3's answer per kingdom, which depends on the kingdom alone, so a
     * batch asks it (and records a refusal) once per kingdom, not once per id. Returns RecommendationVisibility::loadRec's
     * row.
     */
    protected static function requireVisible(Context $ctx, int $recId, mixed $idRef = 'path.recommendation_id', bool $dismissed = false, ?array &$kingdomMemo = null): array
    {
        $vis = $ctx->domain(\RecommendationVisibility::class);
        if (!$vis->canSeeRecId($ctx->actorId(), $recId)) {
            throw self::recNotFound();
        }
        $rec = $vis->loadRec($recId);
        if ($rec === null || ($rec['Deleted'] && !$dismissed)) {
            throw self::recNotFound();
        }
        // A suspended recipient's recommendations are not live (the readers exclude them), so /seconds answers 404 as /{id} does.
        $recipient = $ctx->domain(\ApiFacts::class)->account_state((int) $rec['MundaneId']);
        if ($recipient === null || $recipient['suspended']) {
            throw self::recNotFound();
        }
        if ($ctx->actorId() !== (int) $rec['RecommendedById'] && !self::recsPublic($ctx, (int) $rec['KingdomId'])) {
            $kid = (int) $rec['KingdomId'];
            if ($kingdomMemo !== null && array_key_exists($kid, $kingdomMemo)) {
                if (!$kingdomMemo[$kid]) {
                    throw self::recNotFound();
                }
                return $rec;
            }
            try {
                $ctx->authorize([
                    'name' => 'kingdom',
                    'id' => ['fact' => 'recommendation', 'id' => $idRef, 'field' => 'kingdom_id'],
                    'role' => 'create',
                ], true);
            } catch (Problem $e) {
                if ($kingdomMemo !== null) {
                    $kingdomMemo[$kid] = false;
                }
                throw $e;
            }
            if ($kingdomMemo !== null) {
                $kingdomMemo[$kid] = true;
            }
        }
        return $rec;
    }

    /**
     * One live recommendation as Report::PlayerAwardRecommendations returns it to the actor (uncached), or null when
     * the reader does not return it. Moved from RecommendationsItemResource::get: the writes read back through it.
     */
    protected static function recommendationRow(Context $ctx, int $recId): ?array
    {
        $res = DomainResult::raw($ctx->domain(\Report::class)->PlayerAwardRecommendations([
            'KingdomId' => 0,
            'ParkId' => 0,
            'PlayerId' => 0,
            'RecommendationsIdIn' => [$recId],
            'SkipCache' => true,
            'Token' => $ctx->token(),
            'RequestedBy' => $ctx->actorId(),
        ]))->payload();
        foreach ((array) ($res['AwardRecommendations'] ?? []) as $row) {
            if ((int) $row['RecommendationsId'] === $recId) {
                return $row;
            }
        }
        return null;
    }

    /** A write's read-back: the recommendation as GET /recommendations/{id} returns it to the actor, and its Subject. */
    protected static function readBack(Context $ctx, int $recId): array
    {
        $row = self::recommendationRow($ctx, $recId);
        if ($row === null) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'recommendation missing after the write');
        }
        return [self::recommendation($row, self::viewerIsAdmin($ctx)), Subject::player((int) $row['MundaneId'])];
    }

    protected static function recNotFound(): Problem
    {
        return new Problem(404, ErrorCodes::NOT_FOUND, 'Recommendation not found');
    }
}
