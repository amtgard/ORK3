<?php

require_once __DIR__ . '/class.WaiverBulkFilter.php';

/**
 * Expire Waivers tool: authorization, preview and execute (spec §14). The
 * selection SQL lives in WaiverBulkFilter; the write itself is the trusted
 * Waiver::expireWaivers primitive. Takes a caller uid (the controller reads it
 * from the session), so it is never exposed through the JSON gateway.
 *
 * startup.php instantiates this class with no arguments; it is all-static.
 */
final class WaiverBulkExpire
{
    /** kingdom: AUTH_KINGDOM edit; park: AUTH_PARK edit; or ORK admin. */
    public static function canRun(int $uid, string $scope, int $scopeId): bool
    {
        if ($uid <= 0 || $scopeId <= 0) {
            return false;
        }
        $auth = Ork3::$Lib->authorization;
        if ($scope === 'kingdom') {
            $type = AUTH_KINGDOM;
        } elseif ($scope === 'park') {
            $type = AUTH_PARK;
        } else {
            return false;
        }
        return (bool) $auth->HasAuthority($uid, $type, $scopeId, AUTH_EDIT)
            || (bool) $auth->HasAuthority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);
    }

    /**
     * @param array<string,mixed> $binds
     * @return list<array<string,mixed>>
     */
    private static function rows(string $sql, array $binds = []): array
    {
        global $DB;
        $DB->Clear();
        foreach ($binds as $k => $v) {
            $DB->$k = $v;
        }
        $rs = $DB->DataSet($sql);
        if (!$rs || !in_array($rs->__ERROR[0][1], ['00000', null], true)) {
            $DB->Clear();
            throw new RuntimeException('waiver bulk read failed');
        }
        $out = [];
        while ($rs->Next()) {
            $out[] = $rs->CurrentFieldSet();
        }
        $DB->Clear();
        return $out;
    }

    /** @return list<int> */
    private static function allowedParks(string $scope, int $scopeId, bool $includeRetired = false): array
    {
        if ($scope === 'park') {
            return [$scopeId];
        }
        $ids = [];
        $activeSql = $includeRetired ? '' : " AND active = 'Active'";
        foreach (self::rows('SELECT park_id FROM ' . DB_PREFIX . 'park WHERE kingdom_id = :kid' . $activeSql, ['kid' => $scopeId]) as $r) {
            $ids[] = (int) $r['park_id'];
        }
        return $ids;
    }

    /**
     * Shared by preview and execute: authorize, normalize, self-heal legacy flags.
     *
     * @return array{Status:0, Filter:array<string,mixed>}|array{Status:int, Error:string}
     */
    private static function prepare(int $uid, string $scope, int $scopeId, array $in): array
    {
        if (!self::canRun($uid, $scope, $scopeId)) {
            return ['Status' => 3, 'Error' => 'Not authorized.'];
        }
        // The legacy full reset cleared the whole kingdom, retired parks included; AllParks keeps that.
        $allowed = self::allowedParks($scope, $scopeId, !empty($in['AllParks']));
        if (!empty($in['AllParks'])) {  // the legacy full-reset path: every park in scope
            $in['ParkIds'] = $allowed;
        }
        $n = WaiverBulkFilter::normalize($in, $scope, $scopeId, $allowed, date('Y-m-d'));
        if ($n['Status'] !== 0) {
            return $n;
        }
        $f = $n['Filter'];
        // Self-heal: players with waivered = 1 and no waiver row at all get a legacy row, so they can be selected.
        $parkList = implode(',', array_map('intval', $f['ParkIds']));
        $pred = $scope === 'park' ? 'm.park_id = ' . (int) $scopeId : 'm.kingdom_id = ' . (int) $scopeId . " AND m.park_id IN ($parkList)";
        foreach (self::rows(
            'SELECT m.mundane_id FROM ' . DB_PREFIX . 'mundane m WHERE ' . $pred . ' AND m.is_legend = 0 AND m.waivered = 1'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'waiver w WHERE w.mundane_id = m.mundane_id)'
        ) as $r) {
            Waiver::recompute((int) $r['mundane_id']);
        }
        return ['Status' => 0, 'Filter' => $f];
    }

    /**
     * @return array{Status:0, Count:int, Sample:list<array<string,mixed>>, Filter:array<string,mixed>}|array{Status:int, Error:string}
     */
    public static function preview(int $uid, string $scope, int $scopeId, array $in): array
    {
        try {
            $p = self::prepare($uid, $scope, $scopeId, $in);
            if ($p['Status'] !== 0) {
                return $p;
            }
            $f = $p['Filter'];
            $q = WaiverBulkFilter::toSql($f, 'count');
            $count = (int) (self::rows($q['Sql'], $q['Binds'])[0]['n'] ?? 0);
            $sample = [];
            if ($count > 0) {
                $q = WaiverBulkFilter::toSql($f, 'sample');
                foreach (self::rows($q['Sql'], $q['Binds']) as $r) {
                    $sample[] = [
                        'MundaneId' => (int) $r['mundane_id'],
                        'Persona' => (string) $r['persona'],
                        'ParkName' => (string) ($r['park_name'] ?? ''),
                        'LastSignIn' => $r['last_date'] !== null ? (string) $r['last_date'] : null,
                        'SignedAt' => $r['signed_at'] !== null ? substr((string) $r['signed_at'], 0, 10) : null,
                        'Source' => (string) $r['source'],
                    ];
                }
            }
            return ['Status' => 0, 'Count' => $count, 'Sample' => $sample, 'Filter' => $f];
        } catch (Throwable $e) {
            return ['Status' => 1, 'Error' => 'Could not build the preview.'];
        }
    }

    /**
     * @param ?int $expectedCount null skips the stale check (the legacy resetwaivers path only)
     * @return array{Status:0, Count:int, Message:string}|array{Status:int, Error:string}
     */
    public static function execute(int $uid, string $scope, int $scopeId, array $in, ?int $expectedCount): array
    {
        try {
            $p = self::prepare($uid, $scope, $scopeId, $in);
            if ($p['Status'] !== 0) {
                return $p;
            }
            $f = $p['Filter'];
            $q = WaiverBulkFilter::toSql($f, 'all');
            $waiverIds = [];
            foreach (self::rows($q['Sql'], $q['Binds']) as $r) {
                $waiverIds[] = (int) $r['waiver_id'];
            }
            if ($expectedCount !== null && $expectedCount !== count($waiverIds)) {
                return ['Status' => 1, 'Error' => 'The selection changed — preview again.'];
            }
            $res = Waiver::expireWaivers($waiverIds, $uid, 'bulk_expire', (bool) $f['Notify']);
            Ork3::$Lib->dangeraudit->audit(
                'WaiverBulkExpire::Execute',
                ['Scope' => $scope, 'ScopeId' => $scopeId, 'Filters' => $f, 'Count' => $res['Count'], 'MundaneIds' => $res['MundaneIds'], 'by_whom_id' => $uid],
                $scope === 'kingdom' ? 'Kingdom' : 'Park',
                $scopeId,
                ['waiver_ids' => $res['WaiverIds']],
                ['status' => 'expired', 'reason' => 'bulk_expire']
            );
            $n = (int) $res['Count'];
            return ['Status' => 0, 'Count' => $n, 'Message' => 'Expired ' . $n . ' waiver' . ($n === 1 ? '' : 's') . '.'];
        } catch (Throwable $e) {
            return ['Status' => 1, 'Error' => 'Could not expire the waivers.'];
        }
    }
}
