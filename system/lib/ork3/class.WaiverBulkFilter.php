<?php

/**
 * Expire Waivers tool: the pure filter logic (no database). normalize() validates
 * the officer's selection; toSql() turns a normalized filter into one SELECT over
 * the candidate players (spec §14).
 *
 * Filters combine with AND. "Last sign-in" is the player's most recent
 * ork_attendance.date (any park, kingdom or event), compared strictly before the
 * chosen date; "waiver signed" is the active ork_waiver.signed_at, compared
 * strictly before the chosen date. Legends and non-active rows are never selected.
 *
 * startup.php instantiates this class with no arguments; it is all-static.
 */
final class WaiverBulkFilter
{
    /**
     * @param array<string,mixed> $in AllParks (kingdom scope only: every player of the kingdom, whatever their park),
     *   ParkIds (kingdom scope only; a listed park id, active or retired, or 0 = "No park / other": players of the
     *   kingdom whose park is not one of the kingdom's parks), SigninBefore, IncludeNeverSignedIn (default true),
     *   SignedBefore, IncludeLegacyUnsigned (default true), Notify (default false)
     * @param list<int> $allowedParkIds the scope's park ids, active AND retired (park scope: [$parkId])
     * @return array{Status:0, Filter:array<string,mixed>}|array{Status:1, Error:string}
     */
    public static function normalize(array $in, string $scope, int $scopeId, array $allowedParkIds, string $today): array
    {
        if (!in_array($scope, ['kingdom', 'park'], true) || $scopeId <= 0) {
            return ['Status' => 1, 'Error' => 'Unknown scope.'];
        }
        $dates = [];
        foreach (['SigninBefore' => 'last sign-in', 'SignedBefore' => 'waiver signed'] as $key => $label) {
            $raw = isset($in[$key]) ? trim((string) $in[$key]) : '';
            if ($raw === '') {
                $dates[$key] = null;
                continue;
            }
            $dt = DateTime::createFromFormat('!Y-m-d', $raw);
            if (!$dt || $dt->format('Y-m-d') !== $raw) {
                return ['Status' => 1, 'Error' => "The $label date is not a valid date."];
            }
            if ($raw > $today) {
                return ['Status' => 1, 'Error' => "The $label date cannot be in the future."];
            }
            $dates[$key] = $raw;
        }
        $allParks = false;
        $other = false;
        if ($scope === 'park') {
            $parkIds = [$scopeId];
        } elseif (!empty($in['AllParks'])) {
            $allParks = true;
            $parkIds = [];
        } else {
            $allowed = array_map('intval', $allowedParkIds);
            $parkIds = [];
            $given = isset($in['ParkIds']) ? (array) $in['ParkIds'] : [];
            foreach ($given as $p) {
                if (!is_scalar($p) || !preg_match('/^\d+$/', (string) $p)) {
                    return ['Status' => 1, 'Error' => 'A selected park is not in this kingdom.'];
                }
                $p = (int) $p;
                if ($p === 0) {
                    $other = true;  // "No park / other"
                    continue;
                }
                if (!in_array($p, $allowed, true)) {
                    return ['Status' => 1, 'Error' => 'A selected park is not in this kingdom.'];
                }
                $parkIds[$p] = $p;
            }
            $parkIds = array_values($parkIds);
            sort($parkIds);
            if (!$parkIds && !$other) {
                return ['Status' => 1, 'Error' => 'Select at least one park.'];
            }
        }
        return ['Status' => 0, 'Filter' => [
            'Scope' => $scope,
            'ScopeId' => $scopeId,
            'ParkIds' => $parkIds,
            'AllParks' => $allParks,
            'IncludeOther' => $other,
            'SigninBefore' => $dates['SigninBefore'],
            'IncludeNeverSignedIn' => array_key_exists('IncludeNeverSignedIn', $in) ? !empty($in['IncludeNeverSignedIn']) : true,
            'SignedBefore' => $dates['SignedBefore'],
            'IncludeLegacyUnsigned' => array_key_exists('IncludeLegacyUnsigned', $in) ? !empty($in['IncludeLegacyUnsigned']) : true,
            'Notify' => !empty($in['Notify']),
            'Today' => $today,
        ]];
    }

    /**
     * The player-selection predicate for a normalized filter, on mundane alias $alias.
     *  - park scope: the park's own players;
     *  - kingdom AllParks: every player of the kingdom (m.kingdom_id only), so players in retired parks,
     *    with park_id 0, or with a park outside the kingdom are included -- the legacy full reset's reach;
     *  - kingdom selective: the chosen parks (active or retired) and/or "No park / other" (a kingdom player
     *    whose park is not one of the kingdom's parks).
     *
     * @param array<string,mixed> $filter
     */
    public static function scopePredicate(array $filter, string $alias = 'm'): string
    {
        $p = DB_PREFIX;
        $scopeId = (int) $filter['ScopeId'];
        if ($filter['Scope'] === 'park') {
            return "$alias.park_id = $scopeId";
        }
        $base = "$alias.kingdom_id = $scopeId";
        if (!empty($filter['AllParks'])) {
            return $base;
        }
        $parkIds = array_values(array_unique(array_map('intval', (array) ($filter['ParkIds'] ?? []))));
        $parts = [];
        if ($parkIds) {
            $parts[] = "$alias.park_id IN (" . implode(',', $parkIds) . ')';
        }
        if (!empty($filter['IncludeOther'])) {
            $parts[] = "$alias.park_id NOT IN (SELECT kp.park_id FROM {$p}park kp WHERE kp.kingdom_id = $scopeId)";
        }
        if (!$parts) {
            $parts[] = '1 = 0';
        }
        return $base . ' AND (' . implode(' OR ', $parts) . ')';
    }

    /**
     * @param array<string,mixed> $filter a normalized filter
     * @param string $mode 'count' | 'sample' | 'all'
     * @return array{Sql:string, Binds:array<string,string>}
     */
    public static function toSql(array $filter, string $mode): array
    {
        $p = DB_PREFIX;
        $scopePred = self::scopePredicate($filter, 'm');
        $scopeSub = 'SELECT sm.mundane_id FROM ' . $p . 'mundane sm WHERE ' . self::scopePredicate($filter, 'sm');

        $binds = ['today' => (string) ($filter['Today'] ?? date('Y-m-d'))];
        $where = ['m.is_legend = 0', $scopePred];
        if (!empty($filter['SigninBefore'])) {
            $binds['signin_before'] = (string) $filter['SigninBefore'];
            $where[] = '(a.last_date < :signin_before' . (!empty($filter['IncludeNeverSignedIn']) ? ' OR a.last_date IS NULL' : '') . ')';
        }
        if (!empty($filter['SignedBefore'])) {
            $binds['signed_before'] = (string) $filter['SignedBefore'] . ' 00:00:00';
            $where[] = '(w.signed_at < :signed_before' . (!empty($filter['IncludeLegacyUnsigned']) ? ' OR w.signed_at IS NULL' : '') . ')';
        }

        $from = ' FROM ' . $p . 'mundane m'
            . ' JOIN ' . $p . "waiver w ON w.mundane_id = m.mundane_id AND w.kingdom_id = m.kingdom_id AND w.status = 'active' AND (w.expires_on IS NULL OR w.expires_on >= :today)"
            . ' LEFT JOIN (SELECT mundane_id, MAX(date) AS last_date FROM ' . $p . 'attendance WHERE mundane_id IN (' . $scopeSub . ')'
            . ' GROUP BY mundane_id) a ON a.mundane_id = m.mundane_id'
            . ' LEFT JOIN ' . $p . 'park pk ON pk.park_id = m.park_id'
            . ' WHERE ' . implode(' AND ', $where);

        if ($mode === 'count') {
            return ['Sql' => 'SELECT COUNT(*) AS n' . $from, 'Binds' => $binds];
        }
        $sql = 'SELECT m.mundane_id, m.persona, m.park_id, pk.name AS park_name, w.waiver_id, w.signed_at, w.source, a.last_date' . $from;
        if ($mode === 'sample') {
            $sql .= ' ORDER BY m.persona ASC, m.mundane_id ASC LIMIT 50';
        } else {
            $sql .= ' ORDER BY m.mundane_id ASC';
        }
        return ['Sql' => $sql, 'Binds' => $binds];
    }
}
