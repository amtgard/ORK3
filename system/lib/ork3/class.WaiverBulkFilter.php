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
     * @param array<string,mixed> $in ParkIds (kingdom scope only), SigninBefore, IncludeNeverSignedIn (default true),
     *   SignedBefore, IncludeLegacyUnsigned (default true), Notify (default false)
     * @param list<int> $allowedParkIds the scope's active park ids (park scope: [$parkId])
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
        if ($scope === 'park') {
            $parkIds = [$scopeId];
        } else {
            $allowed = array_map('intval', $allowedParkIds);
            $parkIds = [];
            $given = isset($in['ParkIds']) ? (array) $in['ParkIds'] : [];
            foreach ($given as $p) {
                if (!is_scalar($p) || !preg_match('/^\d+$/', (string) $p)) {
                    return ['Status' => 1, 'Error' => 'A selected park is not in this kingdom.'];
                }
                $p = (int) $p;
                if (!in_array($p, $allowed, true)) {
                    return ['Status' => 1, 'Error' => 'A selected park is not in this kingdom.'];
                }
                $parkIds[$p] = $p;
            }
            $parkIds = array_values($parkIds);
            sort($parkIds);
            if (!$parkIds) {
                return ['Status' => 1, 'Error' => 'Select at least one park.'];
            }
        }
        return ['Status' => 0, 'Filter' => [
            'Scope' => $scope,
            'ScopeId' => $scopeId,
            'ParkIds' => $parkIds,
            'SigninBefore' => $dates['SigninBefore'],
            'IncludeNeverSignedIn' => array_key_exists('IncludeNeverSignedIn', $in) ? !empty($in['IncludeNeverSignedIn']) : true,
            'SignedBefore' => $dates['SignedBefore'],
            'IncludeLegacyUnsigned' => array_key_exists('IncludeLegacyUnsigned', $in) ? !empty($in['IncludeLegacyUnsigned']) : true,
            'Notify' => !empty($in['Notify']),
            'Today' => $today,
        ]];
    }

    /**
     * @param array<string,mixed> $filter a normalized filter
     * @param string $mode 'count' | 'sample' | 'all'
     * @return array{Sql:string, Binds:array<string,string>}
     */
    public static function toSql(array $filter, string $mode): array
    {
        $p = DB_PREFIX;
        $scopeId = (int) $filter['ScopeId'];
        $parkIds = array_values(array_unique(array_map('intval', (array) $filter['ParkIds'])));
        $parkList = $parkIds ? implode(',', $parkIds) : '0';
        $scopePred = $filter['Scope'] === 'park'
            ? "m.park_id = $scopeId"
            : "m.kingdom_id = $scopeId AND m.park_id IN ($parkList)";
        $scopeSub = 'SELECT sm.mundane_id FROM ' . $p . 'mundane sm WHERE ' . str_replace('m.', 'sm.', $scopePred);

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
