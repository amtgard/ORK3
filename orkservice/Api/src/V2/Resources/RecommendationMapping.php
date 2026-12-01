<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Subject;
use Ork\Api\Kernel\Tier;

/** Value mapping and the kingdom gate shared by the recommendation read resources (R-15). No handlers, no SQL. */
abstract class RecommendationMapping
{
    private const LEVELS = [0 => 'public', 1 => 'park', 2 => 'kingdom'];

    /**
     * The admin TIER, not the raw admin grant: an admin whose key lacks admin:read is capped at officer (G-17), so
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
            'park_id' => self::id($g['ParkId'] ?? 0),
            'kingdom_award_id' => self::id($g['KingdomAwardId'] ?? 0),
            'award_name' => self::text($g['AwardName'] ?? null),
            'rank' => self::id($g['Rank'] ?? 0),
            'is_ladder' => !empty($g['IsLadder']),
            'already_has' => !empty($g['AlreadyHas']),
            'covered_by_master' => !empty($g['CoveredByMaster']),
            'current_rank' => self::id($g['CurrentRank'] ?? 0),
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
            'park_id' => self::id($r['ParkId'] ?? 0),
            'park_name' => self::text($r['ParkName'] ?? null),
            'kingdom_id' => self::id($r['KingdomId'] ?? 0),
            'kingdom_name' => self::text($r['KingdomName'] ?? null),
            'award_id' => self::id($r['AwardId'] ?? 0),
            'kingdom_award_id' => self::id($r['KingdomAwardId'] ?? 0),
            'award_name' => self::text($r['AwardName'] ?? null),
            'rank' => self::id($r['Rank'] ?? 0),
            'is_ladder' => !empty($r['IsLadder']),
            'date_recommended' => self::date($r['DateRecommended'] ?? null),
            'reason' => self::text($r['Reason'] ?? null),
            'is_anonymous' => $anon,
            'recommended_by_id' => $hide ? null : self::id($r['RecommendedById'] ?? 0),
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
            'park_id' => self::id($r['ParkId'] ?? 0),
            'park_name' => self::text($r['ParkName'] ?? null),
            'kingdom_id' => self::id($r['KingdomId'] ?? 0),
            'kingdom_name' => self::text($r['KingdomName'] ?? null),
            'award_id' => self::id($r['AwardId'] ?? 0),
            'kingdom_award_id' => self::id($r['KingdomAwardId'] ?? 0),
            'award_name' => self::text($r['AwardName'] ?? null),
            'rank' => self::id($r['Rank'] ?? 0),
            'date_recommended' => self::date($r['DateRecommended'] ?? null),
            'reason' => self::text($r['Reason'] ?? null),
            'is_anonymous' => $anon,
            'recommended_by_id' => $hide ? null : self::id($r['RecommendedById'] ?? 0),
            'recommended_by_persona' => $hide ? null : self::text($r['RecommendedByName'] ?? null),
            'dismissed_at' => self::text($r['DeletedAt'] ?? null),
            'dismissed_by_id' => self::id($r['DeletedById'] ?? 0),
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
            'created_at' => self::text($s['CreatedAt'] ?? null),
            'updated_at' => self::text($s['UpdatedAt'] ?? null),
        ];
    }

    protected static function level(mixed $v): string
    {
        return self::LEVELS[(int) $v] ?? 'kingdom';
    }

    protected static function id(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    protected static function text(mixed $v): ?string
    {
        return $v === null || trim((string) $v) === '' ? null : (string) $v;
    }

    /** 'Y-m-d' (or a datetime) to 'Y-m-d'; empty and zero dates to null (P2-31). */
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
     * public; one private principality makes the whole rollup officer-only (review I-1). Officers of the parent pass,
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
}
