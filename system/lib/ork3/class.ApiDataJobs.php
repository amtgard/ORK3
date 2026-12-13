<?php

/**
 * Side-effect jobs that v2 moved out of read paths (W-25.2, P3-48). They are run from the CLI scripts
 * `bin/notify-unrecorded-courts.php` and `bin/clear-expired-suspensions.php`, never from an HTTP route: nothing here is
 * reachable by an API key, so no caller can trigger, repeat or aim a job (no actor, no scope input).
 *
 * Both jobs are idempotent by construction:
 *  - the sweep only clears suspensions whose end date has passed (a second run finds nothing);
 *  - the court reminder is sent at most once per court, recipient and day by `Court::notifyUnrecordedCourts` itself, and a
 *    second run the same day sends nothing.
 * Neither can flood: the reminder goes to a court's own recorder (or its scope's officers), one notice per court per
 * recipient per day; the sweep sends nothing. Each job takes an `ApiNamedLock`, so an overlapping cron run exits without
 * doing the work twice. Each scope is handled only with its own courts and officers (the domain scopes every query to the
 * kingdom or park passed in), so a scope never notifies another kingdom's people.
 *
 * Bound parameters only; public methods carry an underscore (BridgeIsolationTest).
 */
class ApiDataJobs extends Ork3
{
    public const LOCK_COURTS = 'job:court-reminders';
    public const LOCK_SUSPENSIONS = 'job:clear-suspensions';

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Every scope that has at least one court still open to a reminder (draft or published), as Court::notifyUnrecordedCourts
     * takes it: a kingdom scope is (kingdom, 0), a park scope is (park's kingdom, park). A scope with no such court cannot
     * produce a reminder, so leaving it out gives the same result as looping every kingdom and park, with far fewer queries.
     * Only active kingdoms and parks are included.
     *
     * @param list<int>|null $only_kingdom_ids limit to these kingdoms (null = all); lets a caller run the job for a subset
     * @return list<array{kingdom_id:int, park_id:int}>
     */
    public function court_reminder_scopes(?array $only_kingdom_ids = null): array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT DISTINCT IF(c.park_id > 0, p.kingdom_id, c.kingdom_id) AS kingdom_id, c.park_id AS park_id'
            . ' FROM ' . DB_PREFIX . 'court c'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = c.park_id AND c.park_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = IF(c.park_id > 0, p.kingdom_id, c.kingdom_id)'
            . " WHERE c.status IN ('draft', 'published') AND k.kingdom_id IS NOT NULL AND k.active = 'Active'"
            . " AND (c.park_id = 0 OR p.active = 'Active')"
            . ' ORDER BY kingdom_id, park_id'
        );
        $this->assertOk($rs, 'court_reminder_scopes');
        $out = [];
        while ($rs && $rs->Next()) {
            $out[] = ['kingdom_id' => (int)$rs->kingdom_id, 'park_id' => (int)$rs->park_id];
        }
        if ($only_kingdom_ids !== null) {
            $keep = array_map('intval', $only_kingdom_ids);
            $out = array_values(array_filter($out, fn($s) => in_array($s['kingdom_id'], $keep, true)));
        }
        return $out;
    }

    /** One scope's reminders (once per court, recipient and day). Returns how many notifications were created. */
    public function notify_court_scope(int $kingdom_id, int $park_id): int
    {
        if ($kingdom_id <= 0 || $park_id < 0) {
            return 0;
        }
        return (int)(new \Court())->notifyUnrecordedCourts($kingdom_id, $park_id);
    }

    /**
     * The daily court reminder: every scope from court_reminder_scopes(). A scope that throws is counted and skipped, so one
     * bad scope never stops the rest. Returns null when another run holds the lock.
     *
     * @return array{scopes:int, sent:int, failed:int}|null
     */
    public function run_court_reminders(?array $only_kingdom_ids = null): ?array
    {
        return $this->locked(self::LOCK_COURTS, function () use ($only_kingdom_ids): array {
            $sent = 0;
            $failed = 0;
            $scopes = $this->court_reminder_scopes($only_kingdom_ids);
            foreach ($scopes as $s) {
                try {
                    $sent += $this->notify_court_scope($s['kingdom_id'], $s['park_id']);
                } catch (\Throwable $e) {
                    $failed++;
                    error_log('ApiDataJobs court reminder scope ' . $s['kingdom_id'] . '/' . $s['park_id'] . ': ' . $e->getMessage());
                }
            }
            return ['scopes' => count($scopes), 'sent' => $sent, 'failed' => $failed];
        });
    }

    /** Players whose suspension end date has passed and is not cleared yet (what Player::_ClearSuspensions will clear). */
    public function expired_suspension_count(?array $only_player_ids = null): int
    {
        $and = '';
        if ($only_player_ids !== null) {
            $ids = array_values(array_filter(array_map('intval', $only_player_ids), fn($i) => $i > 0));
            if (!$ids) {
                return 0;
            }
            $and = ' AND mundane_id IN (' . implode(',', $ids) . ')';
        }
        $this->db->Clear();
        // sql-gate: ok - $and is a comma list of integers built by intval() above (or empty)
        $rs = $this->db->DataSet(
            'SELECT COUNT(*) AS c FROM ' . DB_PREFIX . 'mundane WHERE suspended_until < CURDATE()'
            . " AND suspended_until IS NOT NULL AND suspended_until != '0000-00-00'" . $and
        );
        $this->assertOk($rs, 'expired_suspension_count');
        return ($rs && $rs->Next()) ? (int)$rs->c : 0;
    }

    /**
     * The sweep the roster read used to run: Player::_ClearSuspensions, then report how many rows it cleared. Returns null
     * when another run holds the lock.
     *
     * @param list<int>|null $only_player_ids limit the sweep to these players (null = everyone, the cron default)
     * @return array{cleared:int}|null
     */
    public function run_clear_expired_suspensions(?array $only_player_ids = null): ?array
    {
        return $this->locked(self::LOCK_SUSPENSIONS, function () use ($only_player_ids): array {
            $before = $this->expired_suspension_count($only_player_ids);
            (new \Player())->_ClearSuspensions($only_player_ids);
            return ['cleared' => max(0, $before - $this->expired_suspension_count($only_player_ids))];
        });
    }

    /** @return mixed the callback's result, or null when the named lock is held by another run */
    private function locked(string $scope, callable $fn)
    {
        $locks = new \ApiNamedLock();
        $name = \ApiNamedLock::lock_name($scope);
        if (!$locks->acquire_lock($name, 0)) {
            return null;
        }
        try {
            return $fn();
        } finally {
            $locks->release_all([$name]);
        }
    }

    private function assertOk($rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataJobs::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
