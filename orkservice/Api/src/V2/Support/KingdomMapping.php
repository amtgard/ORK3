<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;

/**
 * Kingdom output mapping shared by the Phase 2 reads and the Phase 3 writes (W-06, ruling P3-14): the kingdom detail
 * with its public configuration, the summary, the award catalogue row, the park title and the officer. Moved verbatim
 * out of `KingdomsResource` and `KingdomsCatalogueResource`; a write's 201 or 200 body is built by the same functions
 * as the matching GET, so the tiers are identical (J-5, J-7). Static, no SQL.
 */
final class KingdomMapping
{
    /**
     * The public configuration allow-list (P2-39): exactly these keys, nothing else. A key added here becomes
     * readable by every caller, so dues money, minimums and any future setting stay out unless reviewed.
     */
    public const PUBLIC_CONFIG_KEYS = [
        'AveragePeriod', 'DuesPeriod', 'AtlasColor', 'CountOnlineAttendance', 'AwardRecsPublic',
        'QualTestReeveEnabled', 'QualTestCorporaEnabled',
    ];

    /**
     * The `Kingdom` body of one kingdom row (`ApiDataKingdoms::kingdom_row`): the same data GET /kingdoms/{id} returns.
     * Reads the heraldry address and the public configuration itself; neither is cached.
     */
    public static function detail(Context $ctx, int $kingdomId, array $row): array
    {
        $heraldry = (int) $row['has_heraldry'] === 1
            ? Values::text($ctx->domain(\Heraldry::class)->GetHeraldryUrl(['Type' => 'Kingdom', 'Id' => $kingdomId])['Url'] ?? null)
            : null;
        $parent = Values::id($row['parent_kingdom_id']);

        return [
            'kingdom_id' => $kingdomId,
            'name' => (string) $row['name'],
            'abbreviation' => Values::text($row['abbreviation']),
            'parent_kingdom_id' => $parent,
            'active' => $row['active'] === 'Active',
            'is_principality' => $parent !== null,
            'description' => Values::text($row['description']),
            'url' => Values::text($row['url']),
            'heraldry_url' => $heraldry,
            'configuration' => self::publicConfiguration($ctx->domain(\ApiDataKingdoms::class)->public_configuration($kingdomId, self::PUBLIC_CONFIG_KEYS)),
        ];
    }

    /** @param array<string,string> $stored key => stored JSON text, only the allow-listed keys */
    public static function publicConfiguration(array $stored): array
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

    /**
     * The rows of `ApiDataKingdoms::full_configuration` as `KingdomConfiguration` items (the officer view).
     *
     * @param list<array{key:string,var_type:string,value:string,user_setting:int,allowed_values:string}> $rows
     * @return list<array<string,mixed>>
     */
    public static function configurationRows(array $rows): array
    {
        return array_map(static fn (array $r): array => [
            'key' => $r['key'],
            // legacy rows (Common::add_config) have a blank var_type, which the enum does not allow
            'value_type' => Values::text($r['var_type']),
            'value' => $r['value'],
            'user_setting' => $r['user_setting'] === 1,
            'allowed_values' => $r['allowed_values'],
        ], $rows);
    }

    /** One row of `ApiDataKingdoms::kingdom_list` as a `KingdomSummary`. */
    public static function summary(array $r): array
    {
        $parent = Values::id($r['parent_kingdom_id']);
        return [
            'kingdom_id' => (int) $r['kingdom_id'],
            'name' => (string) $r['name'],
            'abbreviation' => Values::text($r['abbreviation']),
            'parent_kingdom_id' => $parent,
            'active' => $r['active'] === 'Active',
        ];
    }

    /**
     * Domain award rows (PascalCase, as Kingdom::GetAwardList returns them) to KingdomAward.
     *
     * @param list<int> $pseudoLadderIds kingdom original ladders, which the catalogue does not mark
     */
    public static function awards(array $awards, array $pseudoLadderIds): array
    {
        $out = [];
        foreach ($awards as $a) {
            $awardId = (int) ($a['AwardId'] ?? 0);
            $role = (string) ($a['OfficerRole'] ?? 'none');
            $peerage = (string) ($a['Peerage'] ?? 'None');
            $out[] = [
                'kingdom_award_id' => (int) $a['KingdomAwardId'],
                'name' => (string) $a['KingdomAwardName'],
                'award_id' => $awardId > 0 ? $awardId : null,
                'award_name' => Values::text($a['AwardName'] ?? null),
                'reign_limit' => (int) ($a['ReignLimit'] ?? 0),
                'month_limit' => (int) ($a['MonthLimit'] ?? 0),
                'is_ladder' => (int) ($a['IsLadder'] ?? 0) === 1 || in_array((int) $a['KingdomAwardId'], $pseudoLadderIds, true),
                'is_title' => (int) ($a['IsTitle'] ?? 0) === 1,
                'title_class' => (int) ($a['TitleClass'] ?? 0),
                'officer_role' => in_array($role, ['', 'none'], true) ? null : $role,
                'peerage' => in_array($peerage, ['', 'None'], true) ? null : $peerage,
            ];
        }
        return $out;
    }

    /**
     * Domain park title rows (as Kingdom::GetKingdomParkTitles returns them) to KingdomParkTitle, highest class first.
     * The domain's "class desc" ordering is not applied by its reader; highest class first is part of the contract.
     *
     * @param list<array<string,mixed>> $titles
     * @return list<array<string,mixed>>
     */
    public static function parkTitles(array $titles): array
    {
        usort($titles, static fn (array $a, array $b): int => [(int) $b['Class'], (string) $a['Title']] <=> [(int) $a['Class'], (string) $b['Title']]);
        return array_map(static fn (array $t): array => [
            'park_title_id' => (int) $t['ParkTitleId'],
            'title' => (string) $t['Title'],
            'class' => (int) $t['Class'],
            'minimum_attendance' => (int) $t['MinimumAttendance'],
            'minimum_cutoff' => (int) $t['MinimumCutoff'],
            'period' => (string) $t['Period'],
            'period_length' => (int) $t['Length'],
        ], $titles);
    }

    /** One domain officer row (as Kingdom::GetOfficers returns it) to `Officer`; null for an office outside the five roles or a vacant seat. */
    public static function officer(array $o): ?array
    {
        $playerId = (int) ($o['MundaneId'] ?? 0);
        $role = OfficerRoles::map($o['OfficerRole'] ?? null);
        if ($role === null || $playerId <= 0) {
            return null;
        }
        return [
            'role' => $role,
            'player_id' => $playerId,
            'persona' => (string) ($o['Persona'] ?? ''),
            'given_name' => Values::text($o['GivenName'] ?? null),
            'surname' => Values::text($o['Surname'] ?? null),
        ];
    }

    /** The domain office name of an API role (`prime_minister` -> `Prime Minister`), or null for a role outside the five. */
    public static function officeName(string $role): ?string
    {
        $name = array_search($role, [
            'Monarch' => 'monarch', 'Regent' => 'regent', 'Prime Minister' => 'prime_minister', 'Champion' => 'champion', 'GMR' => 'gmr',
        ], true);
        return $name === false ? null : $name;
    }
}
