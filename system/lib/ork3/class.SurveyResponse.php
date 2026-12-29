<?php

/**
 * SurveyResponse — respondent-side survey domain: eligibility, the respondent
 * view of a survey definition, resumable drafts, the consent "data gate", and
 * the one transactional path that records a submission.
 *
 * Design spec: docs/superpowers/specs/2026-09-09-survey-module-design.md
 *   §1 audience and lifecycle · §2 data gate · §6 respondent AJAX contract.
 *
 * The privacy promise lives here. `scrubForConsent()` is a pure static function
 * with unit tests (tests/Unit/SurveyConsentTest.php) and it is the ONLY place
 * that decides which identity columns reach `ork_survey_response`; `submit()`
 * routes every insert through it. Nothing else in the module may write that
 * table. Two companion rules keep the promise honest:
 *
 *  - `ork_survey_participation` stores only (survey_id, mundane_id) — no
 *    timestamp, no response id — so "who finished" can never be joined back to
 *    "what they answered". An exact `submitted_at` is stored only when the
 *    respondent already consented to a profile link.
 *  - `ork_survey_draft` is keyed by player and is deleted inside the submit
 *    transaction; it is never readable by a survey manager.
 *  - a `partial` response keeps only a years-played BAND (TENURE_BANDS), never
 *    the exact month count, and no duration — in a park-scoped survey an exact
 *    tenure beside a constant kingdom column points at one specific veteran.
 *
 * One deliberate, bounded exception (design 2026-11-22-survey-update-answers):
 * when a survey has `allow_edit` on, a response row carries `edit_key` — an
 * HMAC of (survey, player) under a server secret — plus `edit_answers_json`,
 * so the respondent can reopen and change their answers.
 * Only this class reads or writes those two columns; results, export, rows
 * and every other manager-facing read must never select them. They are wiped
 * (sweepEditKeys()) when the survey closes, by status or by date, and when
 * `allow_edit` is switched off.
 *
 * Layering: all SQL for the survey module lives in system/lib/ork3. Callers
 * reach this class through orkui/model/model.Survey.php only.
 */
class SurveyResponse
{
    /** Consent levels, most permissive first (spec §2). */
    public const CONSENTS = ['full', 'partial', 'anonymous'];

    /**
     * Years-played bands stored for a `partial` response (spec §2, review #2):
     * [floor in whole months, label], ascending. `scrubForConsent()` stores the
     * floor; reporting shows the label. Full consent keeps the exact months.
     */
    public const TENURE_BANDS = [
        [0, 'Under 1 year'],
        [12, '1–2 years'],
        [36, '3–5 years'],
        [72, '6–10 years'],
        [132, 'Over 10 years'],
    ];

    /** Guard rails on values the client supplies. */
    public const MAX_DRAFT_BYTES = 262144;      // 256 KB of answers JSON is already absurd
    public const MAX_DURATION_SECONDS = 2592000; // 30 days; anything longer is a bad clock

    /** Ineligibility reasons surfaced to the runner (spec §7). */
    public const REASON_OK = 'ok';

    private $db;

    /** @var array<int, ?array<string, mixed>> per-request memo: mundane_id => player row */
    private $playerCache = [];

    /** @var array<int, int> per-request memo: mundane_id => tenure in months */
    private $tenureCache = [];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Consent — pure, unit-tested, the single gate on identity storage
    // -----------------------------------------------------------------------

    /**
     * Apply the spec §2 storage table to one prospective `ork_survey_response`
     * row. PURE: no DB, no globals, no mutation of the argument.
     *
     * Columns not named in the table (survey_id, consent, is_test, ...) pass
     * through untouched, and the six it does name are always present in the
     * result so a caller cannot accidentally omit one from its INSERT.
     *
     * @param  array<string, mixed> $row      mundane_id, kingdom_id, park_id, tenure_months,
     *                                        started_at, submitted_at ('Y-m-d H:i:s'),
     *                                        duration_seconds
     * @param  string               $consent  one of self::CONSENTS
     * @return array<string, mixed>
     * @throws InvalidArgumentException on an unknown consent level — failing loudly
     *         beats silently storing more than the respondent agreed to.
     */
    public static function scrubForConsent(array $row, string $consent): array
    {
        if (!in_array($consent, self::CONSENTS, true)) {
            throw new InvalidArgumentException('Unknown consent level: ' . $consent);
        }

        foreach (['mundane_id', 'kingdom_id', 'park_id', 'tenure_months', 'started_at', 'submitted_at', 'duration_seconds'] as $k) {
            if (!array_key_exists($k, $row)) {
                $row[$k] = null;
            }
        }

        if ('full' === $consent) {
            return $row;
        }

        // partial and anonymous both lose the profile link, the home-park
        // snapshot (a park is a far smaller crowd than a kingdom; sharing spec
        // D3), the start time, the exact clock time and the duration.
        $row['mundane_id']       = null;
        $row['park_id']          = null;
        $row['started_at']       = null;
        $row['submitted_at']     = self::truncateToDay($row['submitted_at']);
        $row['duration_seconds'] = null;

        if ('anonymous' === $consent) {
            $row['kingdom_id']    = null;
            $row['tenure_months'] = null;
        } elseif (null !== $row['tenure_months'] && '' !== $row['tenure_months']) {
            // partial: coarsen to the band floor — never the exact month count.
            $row['tenure_months'] = self::tenureBandFloor((int) $row['tenure_months']);
        } else {
            $row['tenure_months'] = null;
        }

        return $row;
    }

    /** The TENURE_BANDS floor (in months) that $months falls in. PURE. */
    public static function tenureBandFloor(int $months): int
    {
        $floor = 0;
        foreach (self::TENURE_BANDS as $band) {
            if ($months >= $band[0]) {
                $floor = $band[0];
            }
        }
        return $floor;
    }

    /**
     * Label for a band floor, e.g. 36 => '3–5 years'. Any month count is
     * accepted and resolved to its band first. PURE.
     */
    public static function tenureBandLabel(int $floorMonths): string
    {
        $floor = self::tenureBandFloor($floorMonths);
        foreach (self::TENURE_BANDS as $band) {
            if ($band[0] === $floor) {
                return $band[1];
            }
        }
        return self::TENURE_BANDS[0][1];
    }

    /**
     * What consent level is actually stored, given the survey's gate setting and
     * whether this is a builder's test submission. PURE.
     *
     * Two overrides, both from spec §2:
     *  - a test response is the builder's own, so it is stored `full` (and kept
     *    out of reporting by `is_test`) whatever the form said;
     *  - with the gate disabled there is no "always link" option — every real
     *    response is anonymous.
     * Anything unrecognised fails closed to `anonymous`.
     */
    public static function effectiveConsent(bool $dataGateEnabled, string $consent, bool $isTest): string
    {
        if ($isTest) {
            return 'full';
        }
        if (!$dataGateEnabled) {
            return 'anonymous';
        }
        return in_array($consent, self::CONSENTS, true) ? $consent : 'anonymous';
    }

    /** 'Y-m-d H:i:s' => the same day at midnight; unparseable => today at midnight. */
    private static function truncateToDay($stamp): string
    {
        $s = is_string($stamp) ? trim($stamp) : '';
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $s, $m) && '0000-00-00' !== $m[1]) {
            return $m[1] . ' 00:00:00';
        }
        return date('Y-m-d') . ' 00:00:00';
    }

    // -----------------------------------------------------------------------
    // Tenure and eligibility
    // -----------------------------------------------------------------------

    /**
     * Whole months this player has been playing: `player_since_override` when the
     * player set one, otherwise their earliest attendance credit. 0 when unknown
     * (an unknown tenure must never lock someone out of a min-tenure survey by
     * accident — it simply fails the >= test only when a minimum is set).
     */
    public function tenureMonths(int $uid): int
    {
        $uid = (int) $uid;
        if ($uid <= 0) {
            return 0;
        }
        if (array_key_exists($uid, $this->tenureCache)) {
            return $this->tenureCache[$uid];
        }

        $since = null;

        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT player_since_override FROM ' . DB_PREFIX . 'mundane
             WHERE mundane_id = ' . $uid . ' LIMIT 1'
        );
        if ($r && $r->Next() && !empty($r->player_since_override)
            && '0000-00-00' !== substr((string) $r->player_since_override, 0, 10)) {
            $since = substr((string) $r->player_since_override, 0, 10);
        }

        if (null === $since) {
            // Floor at Amtgard's founding year, matching
            // Player::get_earliest_attendance_date(), so legacy zero dates in the
            // attendance import do not read as 38 years of tenure.
            $this->db->Clear();
            $a = $this->db->DataSet(
                'SELECT MIN(date) AS earliest_date FROM ' . DB_PREFIX . 'attendance
                 WHERE mundane_id = ' . $uid . '
                   AND date IS NOT NULL
                   AND date >= \'1988-01-01\''
            );
            if ($a && $a->Next() && !empty($a->earliest_date)) {
                $since = substr((string) $a->earliest_date, 0, 10);
            }
        }

        $months = 0;
        if (null !== $since) {
            $start = strtotime($since . ' 00:00:00');
            if (false !== $start) {
                $months = (int) ((date('Y') - (int) date('Y', $start)) * 12
                    + ((int) date('n') - (int) date('n', $start)));
                if ((int) date('j') < (int) date('j', $start)) {
                    $months--;
                }
                if ($months < 0) {
                    $months = 0;
                }
            }
        }

        $this->tenureCache[$uid] = $months;
        return $months;
    }

    /**
     * May this player answer this survey right now? (spec §1 "Audience".)
     *
     * Audience rules (review #12): `audience_event_calendardetail_id` REPLACES
     * the home park/kingdom match with "has an attendance credit at that event",
     * so visitors qualify; `audience_recent_months` additionally requires an
     * attendance credit inside the survey scope within the last N months.
     * `audienceCount()` is the set-based mirror of these rules — keep them in step.
     *
     * @param  array<string, mixed> $surveyRow    raw ork_survey row
     * @param  ?bool                $participated pre-fetched "already answered" (availableFor batches it), or null to look it up
     * @return array{eligible: bool, reason: string, editing?: true}
     *         reason ∈ ok · closed · not_open_yet · scope · inactive · event_attendance ·
     *                  recent_attendance · tenure · completed · banned
     *         `editing` is present (true) when the player already answered and
     *         may change that response (editableResponse()).
     */
    public function eligibility(array $surveyRow, int $uid, ?bool $participated = null): array
    {
        $uid = (int) $uid;
        $surveyId = (int) ($surveyRow['survey_id'] ?? 0);
        if ($uid <= 0 || $surveyId <= 0) {
            return self::ineligible('scope');
        }

        // --- lifecycle and schedule. Schedule is evaluated at READ time: a draft
        // with a past open_at does not auto-open, and a past close_at closes an
        // open survey without anyone having to press a button (spec §1).
        $status = (string) ($surveyRow['status'] ?? 'draft');
        if ('draft' === $status) {
            return self::ineligible('not_open_yet');
        }
        if ('open' !== $status) {
            return self::ineligible('closed');
        }
        $now = time();
        $openAt  = self::stamp($surveyRow['open_at'] ?? null);
        $closeAt = self::stamp($surveyRow['close_at'] ?? null);
        if (null !== $openAt && $openAt > $now) {
            return self::ineligible('not_open_yet');
        }
        if (null !== $closeAt && $closeAt <= $now) {
            return self::ineligible('closed');
        }

        // --- the player
        $player = $this->player($uid);
        if (null === $player) {
            return self::ineligible('scope');
        }
        if (!empty($player['penalty_box'])) {
            return self::ineligible('banned');
        }

        // Checked before scope so a player who answered and then transferred
        // still gets the accurate "you already completed this" message. A
        // player whose response can still be edited is let back in to change
        // it: they met the audience rules when they first answered.
        if ($participated ?? $this->hasParticipated($surveyId, $uid)) {
            if (null !== $this->editableResponse($surveyRow, $uid)) {
                return ['eligible' => true, 'reason' => self::REASON_OK, 'editing' => true];
            }
            return self::ineligible('completed');
        }

        if (!empty($surveyRow['audience_active_only']) && empty($player['active'])) {
            return self::ineligible('inactive');
        }

        $eventId = (int) ($surveyRow['audience_event_calendardetail_id'] ?? 0);
        if ($eventId > 0) {
            if (!$this->attendedEvent($uid, $eventId)) {
                return self::ineligible('event_attendance');
            }
        } elseif (!$this->matchesScope($surveyRow, $player)) {
            return self::ineligible('scope');
        }

        $recentMonths = (int) ($surveyRow['audience_recent_months'] ?? 0);
        if ($recentMonths > 0 && !$this->attendedRecently($surveyRow, $uid, $recentMonths)) {
            return self::ineligible('recent_attendance');
        }

        $minTenure = (int) ($surveyRow['audience_min_tenure_months'] ?? 0);
        if ($minTenure > 0 && $this->tenureMonths($uid) < $minTenure) {
            return self::ineligible('tenure');
        }

        return ['eligible' => true, 'reason' => self::REASON_OK];
    }

    /**
     * Scope match per spec §1. Principalities resolve one level up: a survey
     * scoped to kingdom K also reaches players whose kingdom's parent is K.
     *
     * @param array<string, mixed> $surveyRow
     * @param array<string, mixed> $player
     */
    private function matchesScope(array $surveyRow, array $player): bool
    {
        $scopeType = (string) ($surveyRow['scope_type'] ?? '');
        $scopeId   = (int) ($surveyRow['scope_id'] ?? 0);
        $kingdomId = (int) ($player['kingdom_id'] ?? 0);
        $parentId  = (int) ($player['parent_kingdom_id'] ?? 0);

        if ('park' === $scopeType) {
            return $scopeId > 0 && (int) ($player['park_id'] ?? 0) === $scopeId;
        }

        if ('kingdom' === $scopeType) {
            return $scopeId > 0 && ($kingdomId === $scopeId || ($parentId > 0 && $parentId === $scopeId));
        }

        if ('ork' === $scopeType) {
            $list = self::kingdomIdList($surveyRow['audience_kingdom_ids'] ?? null);
            if (null === $list) {
                return true; // every kingdom
            }
            return in_array($kingdomId, $list, true) || ($parentId > 0 && in_array($parentId, $list, true));
        }

        return false;
    }

    /** Has this player an attendance credit at this event occurrence? */
    private function attendedEvent(int $uid, int $eventCalendardetailId): bool
    {
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT 1 AS ok FROM ' . DB_PREFIX . 'attendance
             WHERE mundane_id = ' . (int) $uid . '
               AND event_calendardetail_id = ' . (int) $eventCalendardetailId . ' LIMIT 1'
        );
        return (bool) ($r && $r->Next());
    }

    /**
     * Has this player attended inside the survey scope in the last $months months?
     *
     * @param array<string, mixed> $surveyRow
     */
    private function attendedRecently(array $surveyRow, int $uid, int $months): bool
    {
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT 1 AS ok FROM ' . DB_PREFIX . 'attendance a
             WHERE a.mundane_id = ' . (int) $uid . '
               AND a.date >= \'' . self::monthsAgoDate($months) . '\''
               . self::attendanceScopeSql($surveyRow, 'a') . ' LIMIT 1'
        );
        return (bool) ($r && $r->Next());
    }

    /**
     * SQL fragment (leading " AND ...", or '' for no restriction) that limits an
     * ork_attendance alias to the survey's scope: the park for a park survey,
     * the kingdom or any of its principalities for a kingdom survey, anywhere
     * for an ORK-wide survey. An unknown scope matches nothing.
     *
     * @param array<string, mixed> $surveyRow
     */
    private static function attendanceScopeSql(array $surveyRow, string $alias): string
    {
        $scopeType = (string) ($surveyRow['scope_type'] ?? '');
        $scopeId   = (int) ($surveyRow['scope_id'] ?? 0);
        if ('ork' === $scopeType) {
            return '';
        }
        if ('park' === $scopeType && $scopeId > 0) {
            return ' AND ' . $alias . '.park_id = ' . $scopeId;
        }
        if ('kingdom' === $scopeType && $scopeId > 0) {
            return ' AND ' . $alias . '.kingdom_id IN (
                        SELECT kk.kingdom_id FROM ' . DB_PREFIX . 'kingdom kk
                        WHERE kk.kingdom_id = ' . $scopeId . ' OR kk.parent_kingdom_id = ' . $scopeId . ')';
        }
        return ' AND 1 = 0';
    }

    /**
     * 'Y-m-d' exactly $months calendar months before today (PHP clock — see
     * nowStamp()), with the day clamped to the target month's length so that
     * "date <= this" is the same test as tenureMonths() >= $months.
     */
    private static function monthsAgoDate(int $months): string
    {
        $months = max(0, $months);
        $y = (int) date('Y');
        $m = (int) date('n') - $months;
        $d = (int) date('j');
        while ($m < 1) {
            $m += 12;
            $y--;
        }
        $dim = (int) date('t', mktime(0, 0, 0, $m, 1, $y));
        return sprintf('%04d-%02d-%02d', $y, $m, min($d, $dim));
    }

    /** True when no rule narrows the audience, so audienceCount() counts the past year's sign-ins. PURE. */
    public static function audienceCountsRecentOnly(array $surveyRow): bool
    {
        return (int) ($surveyRow['audience_recent_months'] ?? 0) <= 0
            && (int) ($surveyRow['audience_event_calendardetail_id'] ?? 0) <= 0
            && (int) ($surveyRow['audience_min_tenure_months'] ?? 0) <= 0;
    }

    /**
     * How many players the survey's audience rules currently admit: the
     * set-based mirror of eligibility() without the schedule/status and "already
     * completed" checks. Used for the results page's response rate. A survey
     * with no audience rule at all is counted as if it had a 12-month recent
     * sign-in rule, so the rate is measured against players still playing.
     *
     * @param array<string, mixed> $surveyRow raw ork_survey row
     */
    public function audienceCount(array $surveyRow): int
    {
        $where = ['m.penalty_box = 0'];

        if (!empty($surveyRow['audience_active_only'])) {
            $where[] = 'm.active = 1';
        }

        $scopeType = (string) ($surveyRow['scope_type'] ?? '');
        $scopeId   = (int) ($surveyRow['scope_id'] ?? 0);
        $eventId   = (int) ($surveyRow['audience_event_calendardetail_id'] ?? 0);
        // An event audience is driven from the event's attendance rows (keyed
        // by event_calendardetail_id) rather than probing attendance per player.
        $from = DB_PREFIX . 'mundane m';
        $count = 'COUNT(*)';
        if ($eventId > 0) {
            $from = DB_PREFIX . 'attendance ae JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = ae.mundane_id';
            $count = 'COUNT(DISTINCT m.mundane_id)';
            $where[] = 'ae.event_calendardetail_id = ' . $eventId;
        } elseif ('park' === $scopeType && $scopeId > 0) {
            $where[] = 'm.park_id = ' . $scopeId;
        } elseif (('kingdom' === $scopeType && $scopeId > 0) || 'ork' === $scopeType) {
            $list = 'kingdom' === $scopeType
                ? [$scopeId]
                : self::kingdomIdList($surveyRow['audience_kingdom_ids'] ?? null);
            if (null !== $list) {
                // Resolve kingdoms + their principalities up front so the count
                // is a plain indexable m.kingdom_id IN (...), not an OR across
                // the mundane and kingdom tables.
                $in = implode(', ', array_map('intval', $list));
                $this->db->Clear();
                $kr = $this->db->DataSet(
                    'SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom
                     WHERE kingdom_id IN (' . $in . ') OR parent_kingdom_id IN (' . $in . ')'
                );
                $kids = [];
                if ($kr) {
                    while ($kr->Next()) {
                        $kids[] = (int) $kr->kingdom_id;
                    }
                }
                if (!$kids) {
                    return 0;
                }
                $where[] = 'm.kingdom_id IN (' . implode(', ', $kids) . ')';
            }
        } else {
            return 0;
        }

        $recentMonths = (int) ($surveyRow['audience_recent_months'] ?? 0);
        // No audience rule narrows the survey, so every player ever homed in
        // the scope "qualifies" — decades of lapsed accounts that sink the
        // response rate to <0.1%. (Active-only is on by default and barely
        // narrows anything, so it does not count as a rule here.) With no
        // event, recent-attendance or tenure rule, count the players with a
        // sign-in inside the scope (park / kingdom + principalities /
        // anywhere for Amtgard-wide) in the past year: the same rule as a
        // 12-month recent-attendance audience. The count only — eligibility()
        // is unchanged, so anyone in scope can still answer.
        if (self::audienceCountsRecentOnly($surveyRow)) {
            $recentMonths = 12;
        }
        if ($recentMonths > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'attendance ar
                                WHERE ar.mundane_id = m.mundane_id
                                  AND ar.date >= \'' . self::monthsAgoDate($recentMonths) . '\''
                                  . self::attendanceScopeSql($surveyRow, 'ar') . ')';
        }

        $minTenure = (int) ($surveyRow['audience_min_tenure_months'] ?? 0);
        if ($minTenure > 0) {
            // tenureMonths() >= N  <=>  "playing since" <= N months ago (see monthsAgoDate()).
            $where[] = 'COALESCE(
                            CASE WHEN m.player_since_override >= \'1000-01-01\' THEN m.player_since_override END,
                            (SELECT MIN(att.date) FROM ' . DB_PREFIX . 'attendance att
                             WHERE att.mundane_id = m.mundane_id AND att.date >= \'1988-01-01\')
                        ) <= \'' . self::monthsAgoDate($minTenure) . '\'';
        }

        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT ' . $count . ' AS n FROM ' . $from . '
             WHERE ' . implode(' AND ', $where)
        );
        return ($r && $r->Next()) ? (int) $r->n : 0;
    }

    /**
     * Decode `audience_kingdom_ids`. NULL/blank/malformed => null meaning "all
     * kingdoms"; an explicit empty array also means "all" rather than "nobody",
     * because a survey nobody can answer is never what a builder meant.
     *
     * @param  mixed $raw
     * @return ?list<int>
     */
    public static function kingdomIdList($raw): ?array
    {
        if (null === $raw) {
            return null;
        }
        if (is_string($raw)) {
            $raw = trim($raw);
            if ('' === $raw) {
                return null;
            }
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            return null;
        }
        $ids = [];
        foreach ($raw as $v) {
            $id = (int) $v;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        return $ids ? array_values($ids) : null;
    }

    /** @return array{eligible: bool, reason: string} */
    private static function ineligible(string $reason): array
    {
        return ['eligible' => false, 'reason' => $reason];
    }

    /**
     * "Now" for every timestamp this module writes or compares.
     *
     * The module keeps ONE clock: PHP's. The app sets America/Chicago while the
     * database server runs on its own zone (UTC in the shipped stack), so SQL
     * `NOW()` can be hours away from PHP `time()`. `open_at`/`close_at` are
     * stored verbatim as the builder's local wall time and are read back with
     * PHP `strtotime()` in `eligibility()`, so any SQL that compares them — or
     * any row whose timestamp is later compared with one of these — has to use
     * this stamp rather than `NOW()`, otherwise the widget and the banner drop
     * still-open surveys hours early and a resumed response records a
     * `started_at` after its own `submitted_at`.
     */
    private static function nowStamp(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** 'Y-m-d H:i:s' or null => unix timestamp or null. */
    private static function stamp($v): ?int
    {
        if (null === $v) {
            return null;
        }
        $s = trim((string) $v);
        if ('' === $s || '0000-00-00 00:00:00' === $s || '0000-00-00' === $s) {
            return null;
        }
        $t = strtotime($s);
        return false === $t ? null : $t;
    }

    /**
     * Player::MergePlayer: re-point the source's linked responses, and the
     * record that they took part, at the surviving player. Without this the
     * responses name a deleted profile and drop out of award splits, and the
     * survivor could take the same survey again or be credited for it twice.
     *
     * All of it or none: false means nothing changed.
     */
    public function mergePlayer(int $fromId, int $toId): bool
    {
        $p = DB_PREFIX;
        $sql = [];
        // The edit link is keyed by player. The survivor's own response keeps its link.
        if (self::editingConfigured()) {
            $this->db->Clear();
            $rs = $this->db->DataSet("SELECT survey_id FROM {$p}survey_participation WHERE mundane_id = {$fromId}");
            if (!$rs) {
                return false;
            }
            while ($rs->Next()) {
                $sid = (int) $rs->survey_id;
                $old = self::editKey($sid, $fromId);
                $sql[] = "UPDATE IGNORE {$p}survey_response SET edit_key = '" . self::editKey($sid, $toId) . "' WHERE edit_key = '{$old}'";
                $sql[] = "UPDATE {$p}survey_response SET edit_key = NULL, edit_answers_json = NULL WHERE edit_key = '{$old}'";
            }
        }
        $held = "SELECT category_id, MIN(bonus_credit_id) AS bonus_credit_id, SUM(credits) AS credits
                   FROM {$p}bonus_credit WHERE mundane_id = {$toId} AND revoked_at IS NULL GROUP BY category_id";
        array_push(
            $sql,
            "UPDATE {$p}survey_response SET mundane_id = {$toId} WHERE mundane_id = {$fromId}",
            "INSERT IGNORE INTO {$p}survey_participation (survey_id, mundane_id)
             SELECT survey_id, {$toId} FROM {$p}survey_participation WHERE mundane_id = {$fromId}",
            "DELETE FROM {$p}survey_participation WHERE mundane_id = {$fromId}",
            // Saved crosstab group sets; one whose name the survivor already uses is dropped.
            "UPDATE IGNORE {$p}survey_group_set SET mundane_id = {$toId} WHERE mundane_id = {$fromId}",
            "DELETE FROM {$p}survey_group_set WHERE mundane_id = {$fromId}",
            // Survey credits: the ledger row, then the credit it names. Where the survivor already
            // holds all that the category gives a player, the ledger names their credit instead.
            "UPDATE IGNORE {$p}survey_credit_grant SET mundane_id = {$toId} WHERE mundane_id = {$fromId}",
            "DELETE FROM {$p}survey_credit_grant WHERE mundane_id = {$fromId}",
            "UPDATE {$p}survey_credit_grant g
               JOIN {$p}bonus_credit b ON b.bonus_credit_id = g.bonus_credit_id AND b.mundane_id = {$fromId}
               JOIN ({$held}) h ON h.category_id = b.category_id
               LEFT JOIN {$p}bonus_credit_category c ON c.category_id = b.category_id
                SET g.bonus_credit_id = h.bonus_credit_id
              WHERE g.mundane_id = {$toId} AND COALESCE(c.repeatable, 0) = 0
                AND h.credits >= COALESCE(c.default_credits, 1) - 0.0001",
            // A credit that moves only tops the survivor up to the category's allowance.
            "UPDATE {$p}bonus_credit b
               JOIN {$p}survey_credit_grant g ON g.bonus_credit_id = b.bonus_credit_id AND g.mundane_id = {$toId}
               LEFT JOIN {$p}bonus_credit_category c ON c.category_id = b.category_id
               LEFT JOIN ({$held}) h ON h.category_id = b.category_id
                SET b.mundane_id = {$toId},
                    b.credits = IF(h.credits IS NULL OR COALESCE(c.repeatable, 0) = 1 OR b.revoked_at IS NOT NULL,
                                   b.credits, LEAST(b.credits, COALESCE(c.default_credits, 1) - h.credits))
              WHERE b.mundane_id = {$fromId}"
        );

        $this->db->Clear();
        if (!$this->exec('START TRANSACTION')) {
            return false;
        }
        foreach ($sql as $q) {
            $this->db->Clear();
            if (!$this->exec($q)) {
                $this->exec('ROLLBACK');
                return false;
            }
        }
        if (!$this->exec('COMMIT')) {
            $this->exec('ROLLBACK');
            return false;
        }
        return true;
    }

    /** @return ?array<string, mixed> mundane row + the kingdom's parent_kingdom_id */
    private function player(int $uid): ?array
    {
        $uid = (int) $uid;
        if ($uid <= 0) {
            return null;
        }
        if (array_key_exists($uid, $this->playerCache)) {
            return $this->playerCache[$uid];
        }

        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT m.mundane_id, m.kingdom_id, m.park_id, m.active, m.penalty_box, m.persona,
                    COALESCE(k.parent_kingdom_id, 0) AS parent_kingdom_id
             FROM ' . DB_PREFIX . 'mundane m
             LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id
             WHERE m.mundane_id = ' . $uid . ' LIMIT 1'
        );
        $row = null;
        if ($r && $r->Next()) {
            $row = [
                'mundane_id'        => (int) $r->mundane_id,
                'kingdom_id'        => (int) $r->kingdom_id,
                'park_id'           => (int) $r->park_id,
                'active'            => (int) $r->active,
                'penalty_box'       => (int) $r->penalty_box,
                'persona'           => (string) $r->persona,
                'parent_kingdom_id' => (int) $r->parent_kingdom_id,
            ];
        }
        $this->playerCache[$uid] = $row;
        return $row;
    }

    private function hasParticipated(int $surveyId, int $uid): bool
    {
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT 1 AS ok FROM ' . DB_PREFIX . 'survey_participation
             WHERE survey_id = ' . (int) $surveyId . ' AND mundane_id = ' . (int) $uid . ' LIMIT 1'
        );
        return (bool) ($r && $r->Next());
    }

    // -----------------------------------------------------------------------
    // Update My Answers — the edit link (see the class docblock)
    // -----------------------------------------------------------------------

    /**
     * The edit_key for this (survey, player): HMAC-SHA256 under a server
     * secret, so the column alone cannot be joined back to a player. 64 hex
     * characters. PURE apart from the configured secret.
     */
    public static function editKey(int $surveyId, int $uid): string
    {
        $secret = self::editSecret();
        if (null === $secret) {
            // Every caller checks editingConfigured() first; never key with ''.
            throw new \LogicException('SURVEY_EDIT_SECRET is not configured.');
        }
        return hash_hmac('sha256', 'survey-edit:' . (int) $surveyId . ':' . (int) $uid, $secret);
    }

    /** Shortest SURVEY_EDIT_SECRET accepted: 32 characters (e.g. 16 random bytes in hex). */
    public const EDIT_SECRET_MIN = 32;

    /**
     * The dedicated edit-link secret: the SURVEY_EDIT_SECRET constant
     * (config.php), else the SURVEY_EDIT_SECRET environment variable. It is
     * used for nothing else, so rotating the database password (or any other
     * credential) never cuts respondents off from their answers. Null when
     * neither is set or it is shorter than EDIT_SECRET_MIN: Update My Answers
     * is then unavailable rather than keyed by something guessable.
     */
    private static function editSecret(): ?string
    {
        $secret = defined('SURVEY_EDIT_SECRET') ? (string) constant('SURVEY_EDIT_SECRET') : '';
        if ('' === $secret) {
            $secret = (string) (getenv('SURVEY_EDIT_SECRET') ?: '');
        }
        return strlen($secret) >= self::EDIT_SECRET_MIN ? $secret : null;
    }

    /** Can this server issue edit links (is SURVEY_EDIT_SECRET set)? */
    public static function editingConfigured(): bool
    {
        return null !== self::editSecret();
    }

    /**
     * Is $surveyRow open for answers right now by status and schedule? The same
     * test eligibility() applies before it looks at the player.
     *
     * @param array<string, mixed> $surveyRow
     */
    private static function isOpenNow(array $surveyRow): bool
    {
        if ('open' !== (string) ($surveyRow['status'] ?? '')) {
            return false;
        }
        $now = time();
        $openAt  = self::stamp($surveyRow['open_at'] ?? null);
        $closeAt = self::stamp($surveyRow['close_at'] ?? null);
        return (null === $openAt || $openAt <= $now) && (null === $closeAt || $closeAt > $now);
    }

    /**
     * This player's response that they may still change, or null.
     *
     * Null unless the survey has `allow_edit` on and is open by status and
     * schedule, and a response carrying this player's edit_key exists (one
     * submitted before the toggle was on has none and stays "completed"). A
     * survey found closed or with editing off is swept on the way out, so the
     * link does not outlive the reason for it.
     *
     * @param  array<string, mixed> $surveyRow raw ork_survey row
     * @return ?array{response_id: int, answers: array<int|string, mixed>, consent: string}
     */
    public function editableResponse(array $surveyRow, int $uid): ?array
    {
        $uid = (int) $uid;
        $surveyId = (int) ($surveyRow['survey_id'] ?? 0);
        if ($uid <= 0 || $surveyId <= 0) {
            return null;
        }
        if (!self::isOpenNow($surveyRow)) {
            // Not yet open (a scheduled reopen) keeps its links; closed does not.
            $status = (string) ($surveyRow['status'] ?? '');
            $closeAt = self::stamp($surveyRow['close_at'] ?? null);
            if ('open' !== $status || (null !== $closeAt && $closeAt <= time())) {
                $this->sweepEditKeys($surveyId);
            }
            return null;
        }
        if (empty($surveyRow['allow_edit']) || !self::editingConfigured()) {
            return null;
        }

        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT response_id, consent, edit_answers_json FROM ' . DB_PREFIX . 'survey_response
             WHERE survey_id = ' . $surveyId . '
               AND edit_key = \'' . self::editKey($surveyId, $uid) . '\'
               AND is_test = 0
             LIMIT 1'
        );
        if (!$r || !$r->Next()) {
            return null;
        }
        $answers = json_decode((string) $r->edit_answers_json, true);
        return [
            'response_id' => (int) $r->response_id,
            'answers'     => is_array($answers) ? $answers : [],
            'consent'     => (string) $r->consent,
        ];
    }

    /**
     * Wipe the edit link (edit_key, edit_answers_json) from the
     * responses of every survey that is not open, has passed its close_at (PHP
     * clock: close_at is the builder's PHP-local wall time, see nowStamp()), or
     * has `allow_edit` off. With $surveyId, only that survey's responses.
     *
     * The global form (no id) runs from the hourly cron
     * (bin/survey-credit-sweep.php) and from the Available Surveys read
     * (availableAndBannerFor()), so a survey that closes by date alone loses
     * its links even if nobody opens it again. It filters on `edit_key IS NOT
     * NULL` only — the two columns are always written and wiped together —
     * so the scan stays on uq_edit_key: just the live links, never every
     * response ever sent.
     */
    public function sweepEditKeys(?int $surveyId = null): void
    {
        $closed = '(s.status <> \'open\'
                       OR s.allow_edit = 0
                       OR (s.close_at IS NOT NULL AND s.close_at > \'1000-01-01\' AND s.close_at <= \'' . self::nowStamp() . '\'))';
        if (null !== $surveyId) {
            $where = '(r.edit_key IS NOT NULL OR r.edit_answers_json IS NOT NULL)
                  AND ' . $closed . ' AND r.survey_id = ' . (int) $surveyId . ' AND s.survey_id = ' . (int) $surveyId;
        } else {
            $where = 'r.edit_key IS NOT NULL AND ' . $closed;
            // The global sweep runs from the read path (availableAndBannerFor,
            // every page shell) and the cron: look before writing, so the usual
            // case is one indexed SELECT and no UPDATE on the response table.
            $this->db->Clear();
            $due = $this->db->DataSet(
                'SELECT 1 FROM ' . DB_PREFIX . 'survey_response r
                 JOIN ' . DB_PREFIX . 'survey s ON s.survey_id = r.survey_id
                 WHERE ' . $where . ' LIMIT 1'
            );
            if (!$due || !$due->Next()) {
                return;
            }
        }
        $this->db->Clear();
        $this->db->Execute(
            'UPDATE ' . DB_PREFIX . 'survey_response r
             JOIN ' . DB_PREFIX . 'survey s ON s.survey_id = r.survey_id
             SET r.edit_key = NULL, r.edit_answers_json = NULL
             WHERE ' . $where
        );
    }

    // -----------------------------------------------------------------------
    // Respondent view of a definition
    // -----------------------------------------------------------------------

    /** Does $token open this survey's preview? Never when its preview link is off. */
    public static function previewTokenMatches(array $survey, string $token): bool
    {
        $stored = (string) ($survey['preview_token'] ?? '');
        return $stored !== '' && hash_equals($stored, $token);
    }

    /**
     * The survey as a respondent may see it (spec §6 `definition`): markdown
     * already rendered, builder-only columns stripped, `randomize` applied, the
     * player's saved draft attached.
     *
     * `$preview` bypasses the audience check for a manager previewing their own
     * survey, or for anyone holding its preview link (`$previewToken`); any
     * other caller gets Status 3.
     *
     * When the player already answered and may change it (allow_edit, survey
     * still open), `Edit` carries the answers they submitted, for the runner
     * to prefill; `Draft` is then an edit in
     * progress, if one was autosaved. `Edit` is null otherwise, and only ever
     * describes the CALLER's own response: it is looked up by the caller's
     * edit_key, never by anything a client presents.
     *
     * @return array<string, mixed> QualTest-style envelope + Survey, Pages, Draft, Edit, Eligible, Reason
     */
    public function definitionForRespondent(int $surveyId, int $uid, bool $preview, string $previewToken = ''): array
    {
        $surveyId = (int) $surveyId;
        $uid = (int) $uid;

        $survey = $this->surveyRow($surveyId);
        if (null === $survey) {
            return ['Status' => 1, 'Error' => 'Survey not found.'];
        }

        if ($preview && !self::previewTokenMatches($survey, $previewToken) && !$this->canManageSurvey($uid, $survey)) {
            return ['Status' => 3, 'Error' => 'You do not have permission to preview this survey.'];
        }

        $editing = false;
        if ($preview) {
            $eligible = true;
            $reason   = 'preview';
        } else {
            $e = $this->eligibility($survey, $uid);
            $eligible = $e['eligible'];
            $reason   = $e['reason'];
            $editing  = !empty($e['editing']);
            if ('closed' === $reason && !empty($survey['allow_edit'])) {
                // A date-based close has no status change to hang the sweep
                // on, so the respondent read path does it (design: lazy sweep).
                $this->sweepEditKeys($surveyId);
            }
        }

        if (!$eligible) {
            // Unable to answer (another org's survey, a draft, closed, already
            // done, inactive, too new, banned): the title and who runs it are
            // enough to caption the notice, so a shared link never dead-ends on
            // "not found". Nothing about the questions or the copy leaks.
            return [
                'Status'   => 0,
                'Error'    => '',
                'Survey'   => [
                    'survey_id'    => (int) $survey['survey_id'],
                    'title'        => (string) $survey['title'],
                    'accent_color' => $survey['accent_color'] ?: null,
                    'scope_type'   => (string) $survey['scope_type'],
                    'scope_label'  => $this->scopeLabel((string) $survey['scope_type'], (int) $survey['scope_id']),
                ],
                'Pages'    => [],
                'Draft'    => null,
                'Edit'     => null,
                'Eligible' => false,
                'Reason'   => $reason,
            ];
        }

        if (!$preview) {
            // Completion-rate denominator (review #28): one keyed, timestamp-free
            // row the first time an eligible player opens the runner, whether or
            // not the survey allows resuming. IGNORE makes a reload a no-op.
            $this->db->Clear();
            $this->db->Execute(
                'INSERT IGNORE INTO ' . DB_PREFIX . 'survey_start (survey_id, mundane_id)
                 VALUES (' . $surveyId . ', ' . $uid . ')'
            );
        }

        $pages = $this->loadStructure($surveyId);

        // Every image this view shows, resolved in ONE query (review #38).
        $imageIds = [(int) ($survey['welcome_image_id'] ?? 0), (int) ($survey['thanks_image_id'] ?? 0)];
        foreach ($pages as $page) {
            foreach ($page['questions'] as $q) {
                $imageIds[] = (int) ($q['image_id'] ?? 0);
            }
        }
        $imageUrls = $this->imageUrlMap($imageIds);

        $public = $this->publicSurveyFields($survey, $imageUrls);

        // The data gate's credit line (§3.7). In preview the builder sees it
        // whenever any config exists. An edit never earns a credit (the edit
        // path grants none; widgetRow() suppresses it on the card too).
        $credit = new SurveyCredit();
        if ($editing) {
            $public['credit_available'] = false;
        } else {
            $public['credit_available'] = $preview
                ? $credit->hasConfigs($surveyId)
                : $credit->creditAvailableFor($survey, $uid);
        }

        $seed  = (int) crc32($surveyId . '-' . $uid);
        $pages = $this->renderPagesForRespondent($pages, $seed, $imageUrls);

        $draft = $preview ? null : $this->draftLoad($surveyId, $uid);
        if ($draft && empty($survey['allow_resume'])) {
            $draft = null;
        }

        $edit = null;
        if ($editing) {
            $editable = $this->editableResponse($survey, $uid);
            if (null !== $editable) {
                $edit = ['answers' => $editable['answers']];
            }
        }

        return [
            'Status'   => 0,
            'Error'    => '',
            'Survey'   => $public,
            'Pages'    => $pages,
            'Draft'    => $draft,
            'Edit'     => $edit,
            'Eligible' => true,
            'Reason'   => $reason,
        ];
    }

    /**
     * Presentation fields only — no schedule internals, no created_by, nothing
     * a respondent has no business seeing. `scope_label` names who runs the
     * survey in the consent copy ("The {scope} officers…"). Of the audience
     * rules only the two the contract lists for get/definition ride along
     * (recent-attendance months and the event occurrence id): both describe
     * who was invited, not who answered, and an eligible respondent already
     * satisfies them.
     *
     * @param  array<string, mixed> $survey
     * @param  array<int, array<string, mixed>> $imageUrls image_id => payload, from imageUrlMap()
     * @return array<string, mixed>
     */
    private function publicSurveyFields(array $survey, array $imageUrls): array
    {
        $welcomeImage = (int) ($survey['welcome_image_id'] ?? 0);
        $thanksImage  = (int) ($survey['thanks_image_id'] ?? 0);

        return [
            'survey_id'         => (int) $survey['survey_id'],
            'slug'              => (string) $survey['slug'],
            'title'             => (string) $survey['title'],
            'description'       => (string) ($survey['description'] ?? ''),
            'welcome_html'      => $this->markdown($survey['welcome_md'] ?? null),
            'thanks_html'       => $this->thanksHtml($survey),
            'welcome_image_url' => $imageUrls[$welcomeImage]['url'] ?? null,
            'thanks_image_url'  => $imageUrls[$thanksImage]['url'] ?? null,
            'welcome_image'     => $imageUrls[$welcomeImage] ?? null,
            'thanks_image'      => $imageUrls[$thanksImage] ?? null,
            'show_progress'     => (int) $survey['show_progress'],
            'allow_resume'      => (int) $survey['allow_resume'],
            'allow_edit'        => (int) ($survey['allow_edit'] ?? 0),
            'data_gate_enabled' => (int) $survey['data_gate_enabled'],
            'accent_color'      => $survey['accent_color'] ?: null,
            'close_at'          => $survey['close_at'] ?: null,
            // close_at is the builder's PHP-local wall time; close_ts is the instant.
            'close_ts'          => self::stamp($survey['close_at'] ?? null),
            'scope_type'        => (string) $survey['scope_type'],
            'scope_label'       => $this->scopeLabel((string) $survey['scope_type'], (int) $survey['scope_id']),
            'manager_label'     => $this->managerLabel((string) $survey['scope_type'], (int) $survey['scope_id']),
            'audience_recent_months'           => (int) ($survey['audience_recent_months'] ?? 0),
            'audience_event_calendardetail_id' => (int) ($survey['audience_event_calendardetail_id'] ?? 0) > 0
                ? (int) $survey['audience_event_calendardetail_id']
                : null,
        ];
    }

    /**
     * Turn the stored structure into the runner's view: markdown rendered,
     * `randomize` applied with a seed that is stable for this player so a
     * resumed draft does not reshuffle underneath them.
     *
     * @param  list<array<string, mixed>> $pages
     * @param  array<int, array<string, mixed>> $imageUrls image_id => payload, from imageUrlMap()
     * @return list<array<string, mixed>>
     */
    private function renderPagesForRespondent(array $pages, int $seed, array $imageUrls): array
    {
        $out = [];
        foreach ($pages as $page) {
            $questions = [];
            foreach ($page['questions'] as $q) {
                $options = $q['options'];
                if (!empty($q['settings']['randomize'])) {
                    $options = self::shuffleOptions($options, $seed ^ (int) $q['question_id']);
                }
                $entry = [
                    'question_id'         => (int) $q['question_id'],
                    'type'                => $q['type'],
                    'prompt'              => $q['prompt'],
                    'help_html'           => $this->markdown($q['help_md']),
                    'image_url'           => $imageUrls[(int) $q['image_id']]['url'] ?? null,
                    'image'               => $imageUrls[(int) $q['image_id']] ?? null,
                    'required'            => (int) $q['required'],
                    'settings'            => $q['settings'],
                    'show_if_question_id' => $q['show_if_question_id'],
                    'show_if_option_id'   => $q['show_if_option_id'],
                    'options'             => $options,
                ];
                if ('pairwise' === $q['type']) {
                    // The runner's gate and bar read the server's plan, so what a
                    // respondent is told is exactly what submit enforces (spec §2).
                    $choices = 0;
                    foreach ($options as $o) {
                        if ('choice' === (string) ($o['role'] ?? 'choice')) {
                            $choices++;
                        }
                    }
                    $entry['pairwise'] = SurveyTypes::pairwisePlan($choices);
                }
                $questions[] = $entry;
            }
            $out[] = [
                'page_id'             => (int) $page['page_id'],
                'title'               => $page['title'],
                'description_html'    => $this->markdown($page['description_md']),
                'show_if_question_id' => $page['show_if_question_id'],
                'show_if_option_id'   => $page['show_if_option_id'],
                'questions'           => $questions,
            ];
        }
        return $out;
    }

    /**
     * Respondent order for a question's options when `randomize` is on: the
     * ordinary options are shuffled with the respondent's seed and every
     * "Other (please specify)" option stays anchored at the end, in its
     * authored order (review #21). PURE and deterministic for a given seed.
     *
     * @param  list<array<string, mixed>> $options
     * @return list<array<string, mixed>>
     */
    public static function shuffleOptions(array $options, int $seed): array
    {
        $movable = [];
        $anchored = [];
        foreach ($options as $opt) {
            if (!empty($opt['is_other'])) {
                $anchored[] = $opt;
            } else {
                $movable[] = $opt;
            }
        }
        return array_merge(self::seededShuffle($movable, $seed), $anchored);
    }

    /**
     * Deterministic Fisher-Yates. A seeded LCG rather than mt_srand() because
     * mt_srand() reseeds the whole process — a survey must not make every other
     * random_int-free caller in the request predictable.
     *
     * @param  list<mixed> $items
     * @return list<mixed>
     */
    private static function seededShuffle(array $items, int $seed): array
    {
        $items = array_values($items);
        $s = $seed & 0x7FFFFFFF;
        for ($i = count($items) - 1; $i > 0; $i--) {
            $s = (1103515245 * $s + 12345) % 2147483648;
            $j = $s % ($i + 1);
            $tmp = $items[$i];
            $items[$i] = $items[$j];
            $items[$j] = $tmp;
        }
        return $items;
    }

    /**
     * Pages -> questions -> options for one survey, in survey order, with
     * `settings` decoded. Shared by the respondent view and by submit-time
     * validation so the two can never disagree about what the survey asks.
     *
     * @return list<array<string, mixed>>
     */
    private function loadStructure(int $surveyId): array
    {
        $surveyId = (int) $surveyId;

        $pages = [];
        $pageOrder = [];
        $this->db->Clear();
        $pr = $this->db->DataSet(
            'SELECT page_id, sort_order, title, description_md, show_if_question_id, show_if_option_id
             FROM ' . DB_PREFIX . 'survey_page
             WHERE survey_id = ' . $surveyId . '
             ORDER BY sort_order ASC, page_id ASC'
        );
        if ($pr) {
            while ($pr->Next()) {
                $pid = (int) $pr->page_id;
                $pages[$pid] = [
                    'page_id'             => $pid,
                    'title'               => null === $pr->title ? null : (string) $pr->title,
                    'description_md'      => null === $pr->description_md ? null : (string) $pr->description_md,
                    'show_if_question_id' => null === $pr->show_if_question_id ? null : (int) $pr->show_if_question_id,
                    'show_if_option_id'   => null === $pr->show_if_option_id ? null : (int) $pr->show_if_option_id,
                    'questions'           => [],
                ];
                $pageOrder[] = $pid;
            }
        }
        if (!$pages) {
            return [];
        }

        $questions = [];
        $this->db->Clear();
        $qr = $this->db->DataSet(
            'SELECT q.question_id, q.page_id, q.sort_order, q.type, q.prompt, q.help_md, q.image_id,
                    q.required, q.settings, q.show_if_question_id, q.show_if_option_id
             FROM ' . DB_PREFIX . 'survey_question q
             WHERE q.survey_id = ' . $surveyId . '
             ORDER BY q.page_id ASC, q.sort_order ASC, q.question_id ASC'
        );
        if ($qr) {
            while ($qr->Next()) {
                $type = (string) $qr->type;
                $sv = SurveyTypes::validateSettings($type, null === $qr->settings ? null : (string) $qr->settings);
                $questions[(int) $qr->question_id] = [
                    'question_id'         => (int) $qr->question_id,
                    'page_id'             => (int) $qr->page_id,
                    'type'                => $type,
                    'prompt'              => (string) $qr->prompt,
                    'help_md'             => null === $qr->help_md ? null : (string) $qr->help_md,
                    'image_id'            => null === $qr->image_id ? null : (int) $qr->image_id,
                    'required'            => (int) $qr->required,
                    'settings'            => $sv['settings'],
                    'show_if_question_id' => null === $qr->show_if_question_id ? null : (int) $qr->show_if_question_id,
                    'show_if_option_id'   => null === $qr->show_if_option_id ? null : (int) $qr->show_if_option_id,
                    'options'             => [],
                ];
            }
        }

        if ($questions) {
            $this->db->Clear();
            $orr = $this->db->DataSet(
                'SELECT o.option_id, o.question_id, o.role, o.sort_order, o.label, o.value_num, o.is_other, o.is_exclusive
                 FROM ' . DB_PREFIX . 'survey_option o
                 INNER JOIN ' . DB_PREFIX . 'survey_question q ON q.question_id = o.question_id
                 WHERE q.survey_id = ' . $surveyId . '
                 ORDER BY o.question_id ASC, o.role ASC, o.sort_order ASC, o.option_id ASC'
            );
            if ($orr) {
                while ($orr->Next()) {
                    $qid = (int) $orr->question_id;
                    if (!isset($questions[$qid])) {
                        continue;
                    }
                    $questions[$qid]['options'][] = [
                        'option_id' => (int) $orr->option_id,
                        'role'      => (string) $orr->role,
                        'label'     => (string) $orr->label,
                        'value_num' => null === $orr->value_num ? null : (float) $orr->value_num,
                        'is_other'     => (int) $orr->is_other,
                        'is_exclusive' => (int) $orr->is_exclusive,
                    ];
                }
            }
        }

        foreach ($questions as $q) {
            if (isset($pages[$q['page_id']])) {
                $pages[$q['page_id']]['questions'][] = $q;
            }
        }

        $out = [];
        foreach ($pageOrder as $pid) {
            $out[] = $pages[$pid];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Drafts
    // -----------------------------------------------------------------------

    /**
     * Save (or replace) this player's in-progress answers. A no-op success when
     * the survey has resume turned off, so the runner can autosave blindly.
     *
     * `$editing` is the runner saying it is changing a sent response (Update
     * My Answers). Once a player has submitted an allow_edit survey,
     * eligibility() says `editing`; a save WITHOUT the flag is then a first
     * attempt's autosave landing after its own submit, and is dropped (no-op
     * success, Saved=false). Stored, it would come back as a partial "edit in
     * progress" on reopen.
     *
     * @param  array<int|string, mixed> $answers
     * @return array<string, mixed>
     */
    public function draftSave(int $surveyId, int $uid, array $answers, int $pageIndex, bool $editing = false): array
    {
        $surveyId = (int) $surveyId;
        $uid = (int) $uid;
        if ($surveyId <= 0 || $uid <= 0) {
            return ['Status' => 1, 'Error' => 'Bad request.'];
        }

        $survey = $this->surveyRow($surveyId);
        if (null === $survey) {
            return ['Status' => 1, 'Error' => 'Survey not found.'];
        }
        if (empty($survey['allow_resume'])) {
            return ['Status' => 0, 'Error' => '', 'Saved' => false];
        }

        $e = $this->eligibility($survey, $uid);
        if (!$e['eligible']) {
            return ['Status' => 1, 'Error' => 'This survey is not available to you.', 'Reason' => $e['reason']];
        }
        if (!empty($e['editing']) && !$editing) {
            return ['Status' => 0, 'Error' => '', 'Saved' => false];
        }

        $json = json_encode($answers);
        if (false === $json) {
            return ['Status' => 1, 'Error' => 'Answers could not be saved.'];
        }
        if (strlen($json) > self::MAX_DRAFT_BYTES) {
            return ['Status' => 1, 'Error' => 'Answers are too large to save.'];
        }

        $pageIndex = max(0, min(65535, (int) $pageIndex));
        $nowStamp  = self::nowStamp();

        $this->db->Clear();
        $ok = $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'survey_draft
             (survey_id, mundane_id, answers_json, page_index, started_at, updated_at)
             VALUES (' . $surveyId . ', ' . $uid . ', \'' . $this->esc($json) . '\', ' . $pageIndex . ',
                     \'' . $nowStamp . '\', \'' . $nowStamp . '\')
             ON DUPLICATE KEY UPDATE
                answers_json = VALUES(answers_json),
                page_index   = VALUES(page_index),
                updated_at   = VALUES(updated_at)'
        );
        if (!$ok) {
            return ['Status' => 1, 'Error' => 'Answers could not be saved.', 'Saved' => false];
        }

        return ['Status' => 0, 'Error' => '', 'Saved' => true];
    }

    /**
     * @return ?array{answers: array<int|string, mixed>, page_index: int, started_at: string}
     */
    public function draftLoad(int $surveyId, int $uid): ?array
    {
        $surveyId = (int) $surveyId;
        $uid = (int) $uid;
        if ($surveyId <= 0 || $uid <= 0) {
            return null;
        }

        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT answers_json, page_index, started_at FROM ' . DB_PREFIX . 'survey_draft
             WHERE survey_id = ' . $surveyId . ' AND mundane_id = ' . $uid . ' LIMIT 1'
        );
        if (!$r || !$r->Next()) {
            return null;
        }

        $answers = json_decode((string) $r->answers_json, true);
        if (!is_array($answers)) {
            $answers = [];
        }

        return [
            'answers'    => $answers,
            'page_index' => (int) $r->page_index,
            'started_at' => (string) $r->started_at,
            // started_at is PHP-local wall time with no zone (nowStamp());
            // the runner needs an absolute instant to time a resumed run.
            'started_ts' => self::stamp($r->started_at),
        ];
    }

    public function draftDelete(int $surveyId, int $uid): void
    {
        $surveyId = (int) $surveyId;
        $uid = (int) $uid;
        if ($surveyId <= 0 || $uid <= 0) {
            return;
        }
        $this->db->Clear();
        $this->db->Execute(
            'DELETE FROM ' . DB_PREFIX . 'survey_draft
             WHERE survey_id = ' . $surveyId . ' AND mundane_id = ' . $uid
        );
    }

    // -----------------------------------------------------------------------
    // Submission
    // -----------------------------------------------------------------------

    /**
     * Validate a whole submission against the definition and normalise it into
     * `ork_survey_answer` rows.
     *
     * Visibility is resolved progressively in survey order: a page or question
     * whose `show_if` is not satisfied by the answers VISIBLE so far is skipped
     * entirely — never required, and its answers discarded rather than stored.
     * That is deliberately stricter than checking the raw answer map: a stale
     * answer to a question the respondent can no longer see cannot resurrect a
     * dependent question or sneak a row into the database.
     *
     * @param  array<string, mixed>     $definition envelope from definitionForRespondent(), or its Pages list
     * @param  array<int|string, mixed> $answers    [question_id => raw value]
     * @return array{ok: bool, errors: array<int, string>, rows: list<array<string, mixed>>}
     */
    public function validateSubmission(array $definition, array $answers): array
    {
        $pages = $definition['Pages'] ?? $definition['pages'] ?? $definition;
        if (!is_array($pages)) {
            $pages = [];
        }

        $raw = [];
        foreach ($answers as $qid => $v) {
            $raw[(int) $qid] = $v;
        }

        $visible = [];   // answers to questions actually shown, for show_if evaluation
        $errors  = [];
        $rows    = [];

        foreach ($pages as $page) {
            if (!is_array($page)) {
                continue;
            }
            if (!SurveyTypes::isShown($page, $visible)) {
                continue;
            }
            $questions = isset($page['questions']) && is_array($page['questions']) ? $page['questions'] : [];
            foreach ($questions as $q) {
                if (!is_array($q)) {
                    continue;
                }
                $qid = (int) ($q['question_id'] ?? 0);
                if ($qid <= 0) {
                    continue;
                }
                if (!SurveyTypes::isShown($q, $visible)) {
                    continue;
                }

                $value = array_key_exists($qid, $raw) ? $raw[$qid] : null;
                $options = isset($q['options']) && is_array($q['options']) ? $q['options'] : [];
                $res = SurveyTypes::validateAnswer($q, $options, $value);

                if (!$res['ok']) {
                    $errors[$qid] = (string) $res['error'];
                    continue;
                }

                $visible[$qid] = $value;
                foreach ($res['rows'] as $row) {
                    $row['question_id'] = $qid;
                    $rows[] = $row;
                }
            }
        }

        return ['ok' => empty($errors), 'errors' => $errors, 'rows' => $rows];
    }

    /**
     * Record a submission. ONE transaction, in this order:
     *   reload survey -> authorize -> validate -> scrub -> insert response ->
     *   insert answers -> insert participation -> delete draft -> bump counter.
     *
     * Any failure rolls the whole thing back. That ordering matters for one
     * reason above all: a participation row without a stored response would lock
     * a player out of a survey they never actually finished.
     *
     * $creditNotice: the runner showed a bonus-credit line on the data gate
     * before the respondent chose (sharing spec D1). It is stored only on a
     * non-test “With my name” row, and only such a row is ever credited: a
     * respondent who was never told a dated credit goes on their record is
     * never given one, live or by a later backfill.
     *
     * Update My Answers: when eligibility() says the player is `editing`, the
     * submission replaces their existing response instead (submitEdit()). On a
     * first submit to a survey with `allow_edit` on, the response row also
     * gets its edit link (edit_key, edit_answers_json); a test row
     * never does.
     *
     * @param  array<int|string, mixed> $answers
     * @return array<string, mixed> QualTest-style envelope; +ResponseId, Consent, ThanksHtml,
     *                              Credit, Edited (bool), Editable (bool: the player can change this response until the survey closes)
     */
    public function submit(int $surveyId, int $uid, array $answers, string $consent, int $durationSeconds, bool $isTest, bool $creditNotice = false): array
    {
        $surveyId = (int) $surveyId;
        $uid = (int) $uid;
        if ($surveyId <= 0 || $uid <= 0) {
            return ['Status' => 1, 'Error' => 'Bad request.'];
        }

        $survey = $this->surveyRow($surveyId);
        if (null === $survey) {
            return ['Status' => 1, 'Error' => 'Survey not found.'];
        }

        $editing = false;
        if ($isTest) {
            // Only someone who may manage the survey may write a test row into it.
            if (!$this->canManageSurvey($uid, $survey)) {
                return ['Status' => 3, 'Error' => 'You may not submit a test response to this survey.'];
            }
        } else {
            $e = $this->eligibility($survey, $uid);
            if (!$e['eligible']) {
                return [
                    'Status' => 1,
                    'Error'  => self::reasonMessage($e['reason']),
                    'Reason' => $e['reason'],
                ];
            }
            $editing = !empty($e['editing']);
        }

        $pages = $this->loadStructure($surveyId);
        $check = $this->validateSubmission(['Pages' => $pages], $answers);
        if (!$check['ok']) {
            return [
                'Status' => 1,
                'Error'  => 'Some answers need attention.',
                'Errors' => $check['errors'],
            ];
        }

        if ($editing) {
            return $this->submitEdit($survey, $uid, $answers, $check['rows']);
        }

        // The edit link, for a real response to a survey that allows editing.
        $editKey = null;
        $editJson = null;
        if (!$isTest && !empty($survey['allow_edit']) && self::editingConfigured()) {
            $editJson = self::editAnswersJson($answers, $check['rows']);
            if (null === $editJson) {
                return ['Status' => 1, 'Error' => 'Your answers could not be saved.'];
            }
            $editKey  = self::editKey($surveyId, $uid);
        }

        $storedConsent = self::effectiveConsent(!empty($survey['data_gate_enabled']), $consent, $isTest);
        // Never on a partial or anonymous row: which line a player saw depends
        // on their park and kingdom, so it would narrow who they are.
        $notice = $creditNotice && !$isTest && 'full' === $storedConsent;

        $player = $this->player($uid);
        // A test submit (preview) never touches the manager's own real draft.
        $draft  = $isTest ? null : $this->draftLoad($surveyId, $uid);

        $duration = (int) $durationSeconds;
        if ($duration < 0 || $duration > self::MAX_DURATION_SECONDS) {
            $duration = 0;
        }

        // started_at and duration_seconds must describe the same interval.
        // survey_start carries no timestamp by design, so the start is the
        // earlier of the draft's first save and the client timer's start
        // (page load, or the resumed draft's start: survey-take.js). A draft
        // stamp later than now is a bad clock and is ignored.
        $submittedTs = time();
        $startTs     = $submittedTs;
        $draftTs     = $draft['started_ts'] ?? null;
        if (null !== $draftTs && $draftTs <= $submittedTs) {
            $startTs = $draftTs;
        }
        $startTs  = min($startTs, $submittedTs - $duration);
        $duration = max(0, min($duration, $submittedTs - $startTs));

        $row = self::scrubForConsent([
            'mundane_id'       => $uid,
            'kingdom_id'       => $player ? (int) $player['kingdom_id'] : null,
            'park_id'          => ($player && (int) $player['park_id'] > 0) ? (int) $player['park_id'] : null,
            'tenure_months'    => $this->tenureMonths($uid),
            'started_at'       => date('Y-m-d H:i:s', $startTs),
            'submitted_at'     => date('Y-m-d H:i:s', $submittedTs),
            'duration_seconds' => $duration > 0 ? $duration : null,
        ], $storedConsent);

        $this->db->Clear();
        error_clear_last();
        if (!$this->exec('START TRANSACTION')) {
            // Fail closed: without a transaction each INSERT would autocommit
            // and a later rollback could not undo the response row.
            return $this->rollback('Your response could not be saved.', 'start_transaction', $surveyId, $uid);
        }

        $this->db->Clear();
        error_clear_last(); // so rollback() reports THIS statement's PDO warning, not an older one
        $ok = $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'survey_response
             (survey_id, consent, mundane_id, kingdom_id, park_id, credit_notice, tenure_months, is_test, started_at, submitted_at, duration_seconds,
              edit_key, edit_answers_json)
             VALUES (' . $surveyId . ',
                     \'' . $storedConsent . '\',
                     ' . self::sqlInt($row['mundane_id']) . ',
                     ' . self::sqlInt($row['kingdom_id']) . ',
                     ' . self::sqlInt($row['park_id']) . ',
                     ' . ($notice ? 1 : 0) . ',
                     ' . self::sqlInt($row['tenure_months']) . ',
                     ' . ($isTest ? 1 : 0) . ',
                     ' . $this->sqlStr($row['started_at']) . ',
                     ' . $this->sqlStr($row['submitted_at']) . ',
                     ' . self::sqlInt($row['duration_seconds']) . ',
                     ' . $this->sqlStr($editKey) . ',
                     ' . $this->sqlStr($editJson) . ')'
        );
        if (!$ok) {
            return $this->rollback('Your response could not be saved.', 'insert_response', $surveyId, $uid);
        }

        $this->db->Clear();
        $ir = $this->db->DataSet('SELECT LAST_INSERT_ID() AS new_id');
        $responseId = ($ir && $ir->Next()) ? (int) $ir->new_id : 0;
        if ($responseId <= 0) {
            return $this->rollback('Your response could not be saved.', 'response_id', $surveyId, $uid);
        }

        $stage = '';
        if (!$this->insertAnswers($responseId, $check['rows'], $stage)) {
            return $this->rollback('Your answers could not be saved.', $stage, $surveyId, $uid);
        }

        if (!$isTest) {
            // The double-submission lock. A duplicate here means a concurrent
            // submit won the race; roll back rather than store a second response.
            $this->db->Clear();
            error_clear_last();
            if (!$this->exec(
                'INSERT INTO ' . DB_PREFIX . 'survey_participation (survey_id, mundane_id)
                 VALUES (' . $surveyId . ', ' . $uid . ')'
            )) {
                return $this->rollback('You have already completed this survey.', 'insert_participation', $surveyId, $uid);
            }

            $this->db->Clear();
            error_clear_last();
            if (!$this->exec(
                'UPDATE ' . DB_PREFIX . 'survey
                 SET response_count = response_count + 1
                 WHERE survey_id = ' . $surveyId
            )) {
                return $this->rollback('Your answers could not be saved.', 'response_count', $surveyId, $uid);
            }

            // The update above took the survey row's lock, so this reads its
            // committed state: a survey returned to draft since eligibility()
            // must not gain a response its owner can then edit out from under
            // (Survey::returnToDraft).
            $this->db->Clear();
            $now = $this->db->DataSet('SELECT status FROM ' . DB_PREFIX . 'survey WHERE survey_id = ' . $surveyId);
            if ($now && $now->Next() && (string) $now->status === 'draft') {
                $closed = $this->rollback(self::reasonMessage('closed'), 'returned_to_draft', $surveyId, $uid);
                $closed['Reason'] = 'closed';
                return $closed;
            }
        }

        if (!$isTest) {
            $this->db->Clear();
            error_clear_last();
            if (!$this->exec(
                'DELETE FROM ' . DB_PREFIX . 'survey_draft
                 WHERE survey_id = ' . $surveyId . ' AND mundane_id = ' . $uid
            )) {
                return $this->rollback('Your answers could not be saved.', 'delete_draft', $surveyId, $uid);
            }
        }

        $this->db->Clear();
        error_clear_last();
        if (!$this->exec('COMMIT')) {
            // Nothing was stored, so no bonus credit either.
            return $this->rollback('Your answers could not be saved.', 'commit', $surveyId, $uid);
        }

        // Bonus credit (sharing spec §3.5): after the commit, so a credit
        // problem can never cost the player their response. Only “With my name”
        // chosen after a credit line earns one (D1).
        $credit = 'none';
        if ($notice) {
            try {
                $credit = (new SurveyCredit())->grantFor($surveyId, $uid);
            } catch (\Throwable $e) {
                error_log('[survey-credit] grant threw ' . json_encode(['survey_id' => $surveyId, 'uid' => $uid, 'error' => get_class($e)]));
                $credit = 'pending';
            }
        }

        return [
            'Status'     => 0,
            'Error'      => '',
            'ResponseId' => $responseId,
            'Consent'    => $storedConsent,
            'ThanksHtml' => $this->thanksHtml($survey),
            'Credit'     => $credit,
            'Edited'     => false,
            'Editable'   => null !== $editKey,
        ];
    }

    /**
     * Insert normalised answer rows for one response: one multi-row INSERT per
     * chunk, statement-level all-or-nothing, with the caller's transaction
     * covering the chunk boundaries. On failure $stage names what failed and
     * the caller rolls back.
     *
     * @param list<array<string, mixed>> $rows from validateSubmission()
     */
    private function insertAnswers(int $responseId, array $rows, string &$stage = ''): bool
    {
        foreach (array_chunk($rows, 200) as $chunk) {
            $values = [];
            foreach ($chunk as $r) {
                $num = self::sqlNum($r['value_num'] ?? null);
                if (null === $num) {
                    $stage = 'non_finite_number';
                    return false;
                }
                $values[] = '(' . (int) $responseId . ', '
                    . (int) $r['question_id'] . ', '
                    . self::sqlInt($r['option_id'] ?? null) . ', '
                    . self::sqlInt($r['row_option_id'] ?? null) . ', '
                    . $this->sqlStr($r['value_text'] ?? null) . ', '
                    . $num . ')';
            }
            $this->db->Clear();
            error_clear_last();
            if (!$this->exec(
                'INSERT INTO ' . DB_PREFIX . 'survey_answer
                 (response_id, question_id, option_id, row_option_id, value_text, value_num)
                 VALUES ' . implode(', ', $values)
            )) {
                $stage = 'insert_answers';
                return false;
            }
        }
        return true;
    }

    /**
     * The answer map kept for prefilling an edit: only questions that produced
     * a stored row, so a stale answer to a question the respondent could not
     * see is not kept beside the response. Null if it cannot be encoded.
     *
     * @param array<int|string, mixed>   $answers raw submission
     * @param list<array<string, mixed>> $rows    from validateSubmission()
     */
    private static function editAnswersJson(array $answers, array $rows): ?string
    {
        $raw = [];
        foreach ($answers as $k => $v) {
            $raw[(int) $k] = $v;
        }
        $kept = [];
        foreach ($rows as $r) {
            $qid = (int) ($r['question_id'] ?? 0);
            if ($qid > 0 && array_key_exists($qid, $raw)) {
                $kept[$qid] = $raw[$qid];
            }
        }
        $json = json_encode((object) $kept, JSON_UNESCAPED_UNICODE);
        return false === $json ? null : $json;
    }

    /**
     * Replace an editable response's answers in place (Update My Answers).
     * ONE transaction: lock the response row and re-check its edit link ->
     * re-check the survey is still open (shared lock) -> refresh
     * edit_answers_json -> replace the answer rows -> delete the draft.
     *
     * No participation row, no response_count bump and no bonus credit: the
     * response was already counted and credited at first submit. Consent and
     * the scrubbed identity columns stay exactly as first stored, and so does
     * submitted_at (bonus credit is judged and dated from it, and for partial
     * and anonymous responses a moved day would be a new timing signal).
     *
     * @param  array<string, mixed>       $survey  raw ork_survey row
     * @param  array<int|string, mixed>   $answers raw submission
     * @param  list<array<string, mixed>> $rows    validated answer rows
     * @return array<string, mixed>
     */
    private function submitEdit(array $survey, int $uid, array $answers, array $rows): array
    {
        $surveyId = (int) $survey['survey_id'];
        $editable = $this->editableResponse($survey, $uid);
        if (null === $editable) {
            return ['Status' => 1, 'Error' => self::reasonMessage('completed'), 'Reason' => 'completed'];
        }
        $responseId = $editable['response_id'];

        $editJson = self::editAnswersJson($answers, $rows);
        if (null === $editJson) {
            return ['Status' => 1, 'Error' => 'Your answers could not be saved.'];
        }

        $this->db->Clear();
        error_clear_last();
        if (!$this->exec('START TRANSACTION')) {
            return $this->rollback('Your response could not be saved.', 'start_transaction', $surveyId, $uid);
        }

        // Lock the row, and re-check the link under the lock: a close or a
        // toggle-off sweep that landed since editableResponse() ends the edit.
        $this->db->Clear();
        $lock = $this->db->DataSet(
            'SELECT response_id FROM ' . DB_PREFIX . 'survey_response
             WHERE response_id = ' . $responseId . '
               AND edit_key = \'' . self::editKey($surveyId, $uid) . '\'
             FOR UPDATE'
        );
        if (!$lock || !$lock->Next()) {
            $closed = $this->rollback(self::reasonMessage('closed'), 'edit_lock', $surveyId, $uid);
            $closed['Reason'] = 'closed';
            return $closed;
        }

        // And re-read the survey itself under a shared lock: Survey::setStatus
        // commits the status change BEFORE its sweep, so a close can land
        // while this edit holds the response lock. A locking read sees the
        // committed status, and the shared lock holds a close (an UPDATE on
        // the survey row) until this edit commits, without serialising edits
        // to the same survey against each other.
        $this->db->Clear();
        $open = $this->db->DataSet(
            'SELECT status, open_at, close_at, allow_edit FROM ' . DB_PREFIX . 'survey
             WHERE survey_id = ' . $surveyId . '
             LOCK IN SHARE MODE'
        );
        if (!$open || !$open->Next()
            || empty($open->allow_edit)
            || !self::isOpenNow([
                'status'   => (string) $open->status,
                'open_at'  => $open->open_at,
                'close_at' => $open->close_at,
            ])
        ) {
            $closed = $this->rollback(self::reasonMessage('closed'), 'edit_survey_closed', $surveyId, $uid);
            $closed['Reason'] = 'closed';
            return $closed;
        }

        // submitted_at stays the first-submit value for EVERY consent level:
        // bonus credit judges coverage and dates the grant from it
        // (SurveyCredit::coverage/grant), so an edit must not move it.
        $this->db->Clear();
        error_clear_last();
        if (!$this->exec(
            'UPDATE ' . DB_PREFIX . 'survey_response SET edit_answers_json = ' . $this->sqlStr($editJson) . '
             WHERE response_id = ' . $responseId
        )) {
            return $this->rollback('Your answers could not be saved.', 'edit_update_response', $surveyId, $uid);
        }

        $this->db->Clear();
        error_clear_last();
        if (!$this->exec('DELETE FROM ' . DB_PREFIX . 'survey_answer WHERE response_id = ' . $responseId)) {
            return $this->rollback('Your answers could not be saved.', 'edit_delete_answers', $surveyId, $uid);
        }

        $stage = '';
        if (!$this->insertAnswers($responseId, $rows, $stage)) {
            return $this->rollback('Your answers could not be saved.', 'edit_' . $stage, $surveyId, $uid);
        }

        $this->db->Clear();
        error_clear_last();
        if (!$this->exec(
            'DELETE FROM ' . DB_PREFIX . 'survey_draft
             WHERE survey_id = ' . $surveyId . ' AND mundane_id = ' . (int) $uid
        )) {
            return $this->rollback('Your answers could not be saved.', 'delete_draft', $surveyId, $uid);
        }

        $this->db->Clear();
        error_clear_last();
        if (!$this->exec('COMMIT')) {
            return $this->rollback('Your answers could not be saved.', 'commit', $surveyId, $uid);
        }

        return [
            'Status'     => 0,
            'Error'      => '',
            'ResponseId' => $responseId,
            'Consent'    => $editable['consent'],
            'ThanksHtml' => $this->thanksHtml($survey),
            'Credit'     => 'none',
            'Edited'     => true,
            'Editable'   => true,
        ];
    }

    /**
     * Roll the submit transaction back and leave a server-side trace of WHICH
     * statement failed (review #39): survey, player, stage and the database's
     * own error text when PDO raised one. The respondent still sees only the
     * generic message.
     *
     * Logged twice on purpose — logtrace() for the ORK trace when TRACE is on,
     * and one structured error_log line because TRACE is usually off in
     * production. Quoted literals in the DB message are redacted (identifiers
     * such as column and key names are kept) so an answer fragment quoted by
     * the server can never land in a log line beside a player id.
     *
     * @return array<string, mixed>
     */
    private function rollback(string $error, string $stage, int $surveyId, int $uid): array
    {
        $dbError = '';
        $last = error_get_last();
        if (is_array($last) && isset($last['message']) && false !== strpos((string) $last['message'], 'SQLSTATE')) {
            $dbError = (string) preg_replace_callback(
                "/'([^']*)'/",
                static function (array $m): string {
                    return preg_match('/^[A-Za-z0-9_.]{1,64}$/', $m[1]) ? $m[0] : "'?'";
                },
                (string) $last['message']
            );
            $dbError = mb_substr(trim($dbError), 0, 500);
        }

        $this->db->Clear();
        $this->exec('ROLLBACK');

        $trace = [
            'survey_id' => (int) $surveyId,
            'uid'       => (int) $uid,
            'stage'     => $stage,
            'db_error'  => $dbError,
        ];
        if (function_exists('logtrace')) {
            logtrace('SurveyResponse::submit', $trace);
        }
        error_log('[survey] submit rolled back ' . json_encode($trace, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return ['Status' => 1, 'Error' => $error];
    }

    /**
     * Execute a statement and say whether it actually worked.
     *
     * Yapo's Execute() reports nothing (PDO runs in ERRMODE_WARNING), so a
     * failed INSERT inside a transaction would otherwise look like a success and
     * get committed as a half-written response. ExecuteChecked() returns false on
     * a real failure; fall back to Execute() only if the handle predates it.
     *
     * START TRANSACTION / COMMIT / ROLLBACK go through YapoMysql's depth-counted
     * BeginTrans/CommitTrans/RollbackTrans: a raw second START TRANSACTION
     * silently commits the open one in MariaDB, a nested BeginTrans does not.
     */
    private function exec(string $sql): bool
    {
        if (method_exists($this->db, 'BeginTrans')) {
            switch ($sql) {
                case 'START TRANSACTION':
                    // BeginTrans() always returns true; InTrans() catches a failed PDO begin.
                    // On failure unwind the depth BeginTrans() raised, so callers fail closed cleanly.
                    if ($this->db->BeginTrans() && $this->db->InTrans()) {
                        return true;
                    }
                    $this->db->RollbackTrans();
                    return false;
                case 'COMMIT':
                    return (bool) $this->db->CommitTrans();
                case 'ROLLBACK':
                    // Depth 0 (after a failed COMMIT): end whatever the server still holds.
                    return $this->db->RollbackTrans() || !$this->db->InTrans() || (bool) $this->db->ExecuteChecked('ROLLBACK');
            }
        }
        if (method_exists($this->db, 'ExecuteChecked')) {
            return (bool) $this->db->ExecuteChecked($sql);
        }
        $this->db->Execute($sql);
        return true;
    }

    private static function reasonMessage(string $reason): string
    {
        switch ($reason) {
            case 'closed':
                return 'This survey is closed.';
            case 'not_open_yet':
                return 'This survey is not open yet.';
            case 'completed':
                return 'You have already completed this survey.';
            case 'inactive':
                return 'This survey is not open to retired accounts.';
            case 'event_attendance':
                return 'This survey is open to players who attended the event.';
            case 'recent_attendance':
                return 'This survey is open to players who have attended recently.';
            case 'tenure':
                return 'This survey is open to players who have been playing longer.';
            case 'banned':
                return 'This survey is not available to you.';
            case 'scope':
            default:
                return 'This survey is not available to you.';
        }
    }

    // -----------------------------------------------------------------------
    // Widget and banner
    // -----------------------------------------------------------------------

    /**
     * Open surveys this player may answer, soonest deadline first (undated last).
     *
     * @return list<array{survey_id: int, title: string, description: string, scope_label: string, close_at: ?string, in_progress: bool, editable: bool}>
     */
    public function availableFor(int $uid): array
    {
        return $this->availableAndBannerFor($uid)['available'];
    }

    /**
     * availableFor() and bannerFor() from ONE candidate pass — what the page
     * shell memoises per viewer, so the profile widget and the site banner never
     * run the candidate/eligibility/credit work twice. The banner is the first
     * eligible show_banner survey, in the same order, that the viewer has not
     * dismissed, and reuses that survey's already-built widget row.
     *
     * @return array{available: list<array<string, mixed>>, banner: ?array<string, mixed>}
     */
    public function availableAndBannerFor(int $uid): array
    {
        // The frequent read that runs everywhere (memoised per viewer by the
        // page shell): the place a date-based close gets its edit links wiped
        // between cron runs. Indexed on uq_edit_key, see sweepEditKeys().
        $this->sweepEditKeys();

        $candidates = $this->candidateSurveys($uid, false, 0);
        $eligible = [];
        $editable = [];
        foreach ($candidates as $survey) {
            // candidateSurveys() says per row whether this player answered it
            // (only allow_edit surveys come back answered), so eligibility()
            // never runs its own participation query here.
            $e = $this->eligibility($survey, $uid, !empty($survey['_participated']));
            if ($e['eligible']) {
                $eligible[] = $survey;
                if (!empty($e['editing'])) {
                    $editable[(int) $survey['survey_id']] = true;
                }
            }
        }
        if (!$eligible) {
            return ['available' => [], 'banner' => null];
        }

        // Scope names in at most two queries, not one per survey (review #38),
        // and the credit flags in at most three.
        $labels = $this->scopeLabels($eligible);
        $credit = (new SurveyCredit())->creditAvailableMap($eligible, $uid);
        // Drafts in one query, not one hasDraft() per resumable survey.
        $drafts = [];
        $resumeIds = [];
        foreach ($eligible as $survey) {
            if (!empty($survey['allow_resume'])) {
                $resumeIds[] = (int) $survey['survey_id'];
            }
        }
        if ($resumeIds) {
            $this->db->Clear();
            $r = $this->db->DataSet(
                'SELECT survey_id FROM ' . DB_PREFIX . 'survey_draft
                 WHERE mundane_id = ' . (int) $uid . ' AND survey_id IN (' . implode(', ', $resumeIds) . ')'
            );
            while ($r && $r->Next()) {
                $drafts[(int) $r->survey_id] = true;
            }
        }
        $out = [];
        $bannerIds = [];
        foreach ($eligible as $survey) {
            $sid   = (int) $survey['survey_id'];
            // An edit never earns a credit, so an editable card never offers one.
            $out[] = $this->widgetRow($survey, $uid, $labels[$sid] ?? null, !isset($editable[$sid]) && ($credit[$sid] ?? false), isset($drafts[$sid]), isset($editable[$sid]));
            // An answered survey is listed (to update) but never promoted again.
            if (!empty($survey['show_banner']) && !isset($editable[$sid])) {
                $bannerIds[] = $sid;
            }
        }

        // Dismissals: one query, and only when a banner-flagged survey is eligible.
        $banner = null;
        if ($bannerIds) {
            $dismissed = [];
            $this->db->Clear();
            $r = $this->db->DataSet(
                'SELECT survey_id FROM ' . DB_PREFIX . 'survey_dismissal
                 WHERE mundane_id = ' . (int) $uid . ' AND survey_id IN (' . implode(', ', $bannerIds) . ')'
            );
            while ($r && $r->Next()) {
                $dismissed[(int) $r->survey_id] = true;
            }
            foreach ($out as $row) {
                if (in_array($row['survey_id'], $bannerIds, true) && !isset($dismissed[$row['survey_id']])) {
                    $banner = $row;
                    break;
                }
            }
        }
        // The Available Surveys widget never renders the description; only the
        // banner does, so keep it off the (session-cached) list rows.
        $available = array_map(static function (array $row): array {
            unset($row['description']);
            return $row;
        }, $out);
        return ['available' => $available, 'banner' => $banner];
    }

    /**
     * The one banner-flagged survey to promote to this player, or null.
     *
     * A handful of candidates are fetched rather than one, because the SQL only
     * pre-filters (scope or event attendance, schedule, dismissal, participation)
     * — active-only, tenure, recent attendance and the ork-scope kingdom list are
     * decided by eligibility() so that every surface agrees with the runner.
     *
     * @return ?array<string, mixed>
     */
    public function bannerFor(int $uid): ?array
    {
        $rows = $this->candidateSurveys($uid, true, 50); // eligibility is evaluated after the query; keep the window wide
        foreach ($rows as $survey) {
            // The SQL already excluded answered surveys: skip the per-row participation lookup.
            if ($this->eligibility($survey, $uid, false)['eligible']) {
                return $this->widgetRow($survey, $uid);
            }
        }
        return null;
    }

    public function dismissBanner(int $surveyId, int $uid): void
    {
        $surveyId = (int) $surveyId;
        $uid = (int) $uid;
        if ($surveyId <= 0 || $uid <= 0) {
            return;
        }
        $this->db->Clear();
        $this->db->Execute(
            'INSERT INTO ' . DB_PREFIX . 'survey_dismissal (survey_id, mundane_id, dismissed_at)
             VALUES (' . $surveyId . ', ' . $uid . ', \'' . self::nowStamp() . '\')
             ON DUPLICATE KEY UPDATE dismissed_at = VALUES(dismissed_at)'
        );
    }

    /**
     * Open surveys whose scope could reach this player, already excluding ones
     * they finished — unless the survey allows editing, when the row comes back
     * with `_participated` = 1 for eligibility() to decide (and never for the
     * banner) — and, for the banner, ones they dismissed. An event-audience
     * survey reaches anyone with attendance at that event, wherever they live,
     * so it is a candidate outside the home scope too (review #12).
     *
     * @return list<array<string, mixed>>
     */
    private function candidateSurveys(int $uid, bool $bannerOnly, int $limit): array
    {
        $uid = (int) $uid;
        $player = $this->player($uid);
        if (null === $player) {
            return [];
        }

        $kingdomIds = [(int) $player['kingdom_id']];
        if ((int) $player['parent_kingdom_id'] > 0) {
            $kingdomIds[] = (int) $player['parent_kingdom_id'];
        }
        $kingdomList = implode(', ', array_map('intval', array_unique($kingdomIds)));
        $parkId = (int) $player['park_id'];

        $participated = 'EXISTS (
                        SELECT 1 FROM ' . DB_PREFIX . 'survey_participation p
                        WHERE p.survey_id = s.survey_id AND p.mundane_id = ' . $uid . '
                  )';
        $sql = 'SELECT s.*, ' . $participated . ' AS _participated FROM ' . DB_PREFIX . 'survey s
                WHERE s.status = \'open\'
                  AND (s.open_at IS NULL OR s.open_at <= \'' . self::nowStamp() . '\')
                  AND (s.close_at IS NULL OR s.close_at > \'' . self::nowStamp() . '\')
                  AND (
                        s.scope_type = \'ork\'
                     OR (s.scope_type = \'kingdom\' AND s.scope_id IN (' . $kingdomList . '))
                     OR (s.scope_type = \'park\' AND s.scope_id = ' . $parkId . ')
                     OR (s.audience_event_calendardetail_id > 0 AND EXISTS (
                            SELECT 1 FROM ' . DB_PREFIX . 'attendance a
                            WHERE a.mundane_id = ' . $uid . '
                              AND a.event_calendardetail_id = s.audience_event_calendardetail_id
                        ))
                  )
                  AND ' . ($bannerOnly ? 'NOT ' . $participated : '(s.allow_edit = 1 OR NOT ' . $participated . ')');
        if ($bannerOnly) {
            $sql .= ' AND s.show_banner = 1
                      AND NOT EXISTS (
                            SELECT 1 FROM ' . DB_PREFIX . 'survey_dismissal d
                            WHERE d.survey_id = s.survey_id AND d.mundane_id = ' . $uid . '
                      )';
        }
        $sql .= ' ORDER BY (s.close_at IS NULL) ASC, s.close_at ASC, s.survey_id ASC';
        if ($limit > 0) {
            $sql .= ' LIMIT ' . (int) $limit;
        }

        $this->db->Clear();
        $r = $this->db->DataSet($sql);
        $out = [];
        if ($r) {
            while ($r->Next()) {
                $out[] = $r->CurrentFieldSet();
            }
        }
        return $out;
    }

    /**
     * @param  array<string, mixed> $survey
     * @param  ?string              $scopeLabel      pre-resolved label (availableFor batches them), or null to look it up
     * @param  ?bool                $creditAvailable pre-resolved credit flag (availableFor batches them), or null to look it up
     * @param  ?bool                $hasDraft        pre-resolved draft flag (availableFor batches them), or null to look it up
     * @param  bool                 $editable        the player already answered and may update it (card says "Update my answers")
     * @return array{survey_id: int, title: string, description: string, scope_label: string, close_at: ?string, in_progress: bool, credit_available: bool, editable: bool}
     */
    private function widgetRow(array $survey, int $uid, ?string $scopeLabel = null, ?bool $creditAvailable = null, ?bool $hasDraft = null, bool $editable = false): array
    {
        return [
            'survey_id'   => (int) $survey['survey_id'],
            'slug'        => (string) $survey['slug'],
            'title'       => (string) $survey['title'],
            'description' => (string) ($survey['description'] ?? ''),
            'scope_type'  => (string) $survey['scope_type'],
            'scope_id'    => (int) $survey['scope_id'],
            'scope_label' => $scopeLabel ?? $this->scopeLabel((string) $survey['scope_type'], (int) $survey['scope_id']),
            'close_at'    => $survey['close_at'] ?: null,
            'in_progress' => !empty($survey['allow_resume']) && ($hasDraft ?? $this->hasDraft((int) $survey['survey_id'], $uid)),
            'credit_available' => $creditAvailable ?? (new SurveyCredit())->creditAvailableFor($survey, $uid),
            'editable'    => $editable,
        ];
    }

    private function hasDraft(int $surveyId, int $uid): bool
    {
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT 1 AS ok FROM ' . DB_PREFIX . 'survey_draft
             WHERE survey_id = ' . (int) $surveyId . ' AND mundane_id = ' . (int) $uid . ' LIMIT 1'
        );
        return (bool) ($r && $r->Next());
    }

    /**
     * scopeLabel() for many surveys at once: one kingdom and one park query.
     *
     * @param  list<array<string, mixed>> $surveys raw ork_survey rows
     * @return array<int, string> survey_id => label
     */
    private function scopeLabels(array $surveys): array
    {
        $kIds = [];
        $pIds = [];
        foreach ($surveys as $sv) {
            $id = (int) $sv['scope_id'];
            if ('kingdom' === $sv['scope_type'] && $id > 0) {
                $kIds[$id] = $id;
            } elseif ('park' === $sv['scope_type'] && $id > 0) {
                $pIds[$id] = $id;
            }
        }
        $kNames = [];
        if ($kIds) {
            $this->db->Clear();
            $r = $this->db->DataSet(
                'SELECT kingdom_id, name FROM ' . DB_PREFIX . 'kingdom
                 WHERE kingdom_id IN (' . implode(', ', array_map('intval', $kIds)) . ')'
            );
            while ($r && $r->Next()) {
                $kNames[(int) $r->kingdom_id] = (string) $r->name;
            }
        }
        $pNames = [];
        if ($pIds) {
            $this->db->Clear();
            $r = $this->db->DataSet(
                'SELECT park_id, name FROM ' . DB_PREFIX . 'park
                 WHERE park_id IN (' . implode(', ', array_map('intval', $pIds)) . ')'
            );
            while ($r && $r->Next()) {
                $pNames[(int) $r->park_id] = (string) $r->name;
            }
        }

        $out = [];
        foreach ($surveys as $sv) {
            $id = (int) $sv['scope_id'];
            switch ((string) $sv['scope_type']) {
                case 'ork':
                    $label = 'All of Amtgard';
                    break;
                case 'kingdom':
                    $label = $kNames[$id] ?? 'Kingdom';
                    break;
                case 'park':
                    $label = $pNames[$id] ?? 'Park';
                    break;
                default:
                    $label = '';
            }
            $out[(int) $sv['survey_id']] = $label;
        }
        return $out;
    }

    private function scopeLabel(string $scopeType, int $scopeId): string
    {
        if ('ork' === $scopeType) {
            return 'All of Amtgard';
        }
        if ('kingdom' === $scopeType) {
            $this->db->Clear();
            $r = $this->db->DataSet(
                'SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . (int) $scopeId . ' LIMIT 1'
            );
            return ($r && $r->Next()) ? (string) $r->name : 'Kingdom';
        }
        if ('park' === $scopeType) {
            $this->db->Clear();
            $r = $this->db->DataSet(
                'SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . (int) $scopeId . ' LIMIT 1'
            );
            return ($r && $r->Next()) ? (string) $r->name : 'Park';
        }
        return '';
    }

    /**
     * Who can manage this survey, for the Any-ORK-Data consent copy. Mirrors the
     * HasAuthority chain Survey::canManage() rides: a park climbs to its
     * kingdom, and a kingdom (principality) climbs its parent_kingdom_id chain.
     * "The {Park} officers, the {Kingdom} officers, and ORK administrators".
     */
    public function managerLabel(string $scopeType, int $scopeId): string
    {
        if ('ork' === $scopeType) {
            return 'The ORK administrators';
        }
        $names     = [];
        $kingdomId = 0;
        if ('park' === $scopeType && $scopeId > 0) {
            $this->db->Clear();
            $r = $this->db->DataSet(
                'SELECT name, kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . (int) $scopeId . ' LIMIT 1'
            );
            if ($r && $r->Next()) {
                $names[]   = (string) $r->name;
                $kingdomId = (int) $r->kingdom_id;
            }
        } elseif ('kingdom' === $scopeType) {
            $kingdomId = (int) $scopeId;
        }
        $visited = [];
        while ($kingdomId > 0 && !isset($visited[$kingdomId]) && count($visited) < 10) {
            $visited[$kingdomId] = true;
            $this->db->Clear();
            $r = $this->db->DataSet(
                'SELECT name, parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $kingdomId . ' LIMIT 1'
            );
            if (!$r || !$r->Next()) {
                break;
            }
            $names[]   = (string) $r->name;
            $kingdomId = (int) $r->parent_kingdom_id;
        }
        $parts = [];
        foreach ($names as $i => $name) {
            $name = trim($name);
            if ('' === $name) {
                continue;
            }
            // Kingdom names often carry their own article ("The Kingdom of …").
            $bare    = preg_match('/^the\s+/i', $name) ? preg_replace('/^the\s+/i', '', $name) : $name;
            $parts[] = (0 === count($parts) ? 'The ' : 'the ') . $bare . ' officers';
        }
        if (!$parts) {
            return 'The survey\'s officers and ORK administrators';
        }
        return implode(', ', $parts) . (count($parts) > 1 ? ', and' : ' and') . ' ORK administrators';
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** @return ?array<string, mixed> raw ork_survey row */
    private function surveyRow(int $surveyId): ?array
    {
        $surveyId = (int) $surveyId;
        if ($surveyId <= 0) {
            return null;
        }
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT * FROM ' . DB_PREFIX . 'survey WHERE survey_id = ' . $surveyId . ' LIMIT 1'
        );
        if (!$r || !$r->Next()) {
            return null;
        }
        return $r->CurrentFieldSet();
    }

    /**
     * The Survey domain class owns markdown rendering, image URLs and the
     * management gate; this class asks it rather than growing a second copy.
     * Resolved lazily because startup.php constructs every ork3 class in one
     * pass — holding a reference in the constructor would depend on file order.
     */
    private function survey()
    {
        if (isset(Ork3::$Lib) && isset(Ork3::$Lib->survey)) {
            return Ork3::$Lib->survey;
        }
        return null;
    }

    private function markdown($md): string
    {
        if (null === $md || '' === trim((string) $md)) {
            return '';
        }
        $s = $this->survey();
        if ($s && method_exists($s, 'renderMarkdown')) {
            return (string) $s->renderMarkdown((string) $md);
        }
        // Defensive fallback only: escape rather than emit unrendered markup.
        return '<p>' . nl2br(htmlspecialchars((string) $md, ENT_QUOTES, 'UTF-8')) . '</p>';
    }

    /**
     * Resolve many survey images in ONE query.
     *
     * Each entry is Survey::imagePayload(): the master URL, the phone rendition
     * URL (null for images uploaded before renditions existed) and both pixel
     * sizes, so the runner can emit srcset and intrinsic width/height (#11).
     *
     * @param  list<int|null> $imageIds (zeros/nulls/duplicates are ignored)
     * @return array<int, array<string, mixed>> image_id => payload
     */
    private function imageUrlMap(array $imageIds): array
    {
        $ids = [];
        foreach ($imageIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if (!$ids) {
            return [];
        }

        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT image_id, ext, token, width, height FROM ' . DB_PREFIX . 'survey_image
             WHERE image_id IN (' . implode(', ', array_map('intval', $ids)) . ')'
        );
        $s = $this->survey();
        $out = [];
        if ($r) {
            while ($r->Next()) {
                $row = [
                    'image_id' => (int) $r->image_id,
                    'ext'      => (string) $r->ext,
                    'token'    => (string) $r->token,
                    'width'    => (int) $r->width,
                    'height'   => (int) $r->height,
                ];
                if ($s && method_exists($s, 'imagePayload')) {
                    $out[$row['image_id']] = $s->imagePayload($row);
                } else {
                    $out[$row['image_id']] = [
                        'url' => HTTP_SURVEY_IMAGE . sprintf('%06d', $row['image_id'])
                            . ('' !== $row['token'] ? '-' . $row['token'] : '') . '.' . $row['ext'],
                        'small_url'    => null,
                        'width'        => $row['width'],
                        'height'       => $row['height'],
                        'small_width'  => null,
                        'small_height' => null,
                    ];
                }
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $survey */
    private function thanksHtml(array $survey): string
    {
        $html = $this->markdown($survey['thanks_md'] ?? null);
        return '' !== $html ? $html : '<p>Thank you — your response has been recorded.</p>';
    }

    /**
     * Does this player manage this survey? Delegated to the Survey domain class,
     * which owns the §1 authority table. Fails CLOSED when unavailable.
     *
     * @param array<string, mixed> $surveyRow
     */
    private function canManageSurvey(int $uid, array $surveyRow): bool
    {
        $s = $this->survey();
        if ($s && method_exists($s, 'canManage')) {
            return (bool) $s->canManage($uid, $surveyRow);
        }
        return false;
    }

    /** @param mixed $v */
    private static function sqlInt($v): string
    {
        return (null === $v || '' === $v) ? 'NULL' : (string) (int) $v;
    }

    /**
     * SQL literal for a numeric answer, or null to refuse a non-finite value (a
     * bare INF/NAN in SQL is a syntax error). Validation rejects these first;
     * this is the backstop, and the caller rolls back rather than write it.
     *
     * @param mixed $v
     */
    private static function sqlNum($v): ?string
    {
        if (null === $v || '' === $v) {
            return 'NULL';
        }
        $f = (float) $v;
        return is_finite($f) ? (string) $f : null;
    }

    /** @param mixed $v */
    private function sqlStr($v): string
    {
        return (null === $v) ? 'NULL' : '\'' . $this->esc((string) $v) . '\'';
    }

    private function esc($v)
    {
        return str_replace(["'", '\\'], ["''", '\\\\'], (string) $v);
    }
}
