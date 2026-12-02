<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

/**
 * One award row (the shape of ApiDataPlayerRecords::awards_page and ApiDataAwards::award_row) as a PlayerAward. Moved
 * verbatim out of PlayerRecordsResource by W-03 (P3-14) so the award writes present the row exactly as
 * GET /players/{player_id}/awards does; the only change is that the id/text normalisers are the shared Values ones
 * (J-7) instead of the resource's private copies.
 */
final class PlayerAwardMapping
{
    private const PEERAGE = ['none', 'knight', 'squire', 'man_at_arms', 'page', 'lords_page', 'master', 'paragon', 'apprentice', 'kingdom_level_award'];
    private const OFFICER_ROLE = ['none', 'kingdom', 'park', 'principality', 'bod', 'other_officer'];

    public static function mapAward(array $r): array
    {
        $peerage = self::slug($r['peerage'] ?? null, self::PEERAGE);
        $role = self::slug($r['officer_role'] ?? null, self::OFFICER_ROLE);
        $rank = (int) ($r['rank'] ?? 0);
        $title = (int) ($r['title_class'] ?? 0);
        return [
            'player_award_id' => (int) $r['awards_id'],
            'award_id' => Values::id($r['award_id'] ?? null),
            'kingdom_award_id' => Values::id($r['kingdomaward_id'] ?? null),
            'name' => (string) ($r['display_name'] ?? ''),
            'rank' => $rank > 0 ? $rank : null,
            'date' => Values::text($r['date'] ?? null),
            'given_by_id' => Values::id($r['given_by_id'] ?? null),
            'given_by' => Values::text($r['given_by'] ?? null),
            'entered_by_id' => Values::id($r['by_whom_id'] ?? null),
            'entered_by' => Values::text($r['entered_by'] ?? null),
            'note' => Values::text($r['note'] ?? null),
            'park_id' => Values::id($r['at_park_id'] ?? null),
            'park_name' => Values::text($r['park_name'] ?? null),
            'kingdom_id' => Values::id($r['at_kingdom_id'] ?? null),
            'kingdom_name' => Values::text($r['kingdom_name'] ?? null),
            'event_id' => Values::id($r['at_event_id'] ?? null),
            'event_name' => Values::text($r['event_name'] ?? null),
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
}
