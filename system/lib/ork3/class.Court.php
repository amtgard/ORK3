<?php

class Court
{
    /**
     * EFFECTIVE award flags: the per-kingdom row (ka) may flag an award as a
     * ladder or a title that the base catalog row (a) does not.
     *
     * GREATEST, not COALESCE. Both ork_kingdomaward.is_ladder and .is_title are
     * `tinyint(1) NOT NULL DEFAULT 0`, so COALESCE(ka.x, a.x) can never fall
     * through to the base award — it always returns ka.x, and every base ladder
     * award in a kingdom that has not set its own flag would silently lose its
     * rank pills. Only ka.is_title has been backfilled from the catalog
     * (db-migrations/2026-06-03-kingdomaward-is-title-authoritative.sql);
     * ka.is_ladder has not, so it is purely additive. "Either side says so" is
     * therefore the only reading that both honors the override and keeps the
     * catalog's own flags — see reference_kingdomaward_is_title_authoritative.
     *
     * Both expect the kingdomaward aliased `ka` and the award aliased `a`.
     *
     * THIRD CASE for ladders, see sqlEffectiveIsLadder(): a kingdom-original
     * award has no ork_award row at all, so a.is_ladder can never be 1 for it,
     * and ka.is_ladder is unset on every one of them in production. Both
     * readings therefore say "not a ladder" for an award the rest of the ORK
     * treats as one.
     */
    private const SQL_EFFECTIVE_IS_TITLE  = 'GREATEST(COALESCE(ka.is_title, 0), COALESCE(a.is_title, 0))';

    /** The refusal CourtAjax returns when a posted citation is a hidden rec's reason. */
    public const HIDDEN_CITATION_MESSAGE = 'This citation is the text of a Monarchy Only recommendation, which is never published. Edit or clear it to continue.';

    /**
     * Scroll/regalia tracking values (never renumbered). 3 = Scrollery Print
     * (scroll only: goes in the bulk print). Display order is set by
     * trackingStatusDefinitions(), not by value.
     */
    public const SCROLL_PENDING     = 0;
    public const SCROLL_ASSIGNED    = 1;
    public const SCROLL_COMPLETE    = 2;
    public const SCROLL_SCROLLERY   = 3;
    public const SCROLL_IN_PROGRESS = 4;
    public const SCROLL_NOT_NEEDED  = 5;
    /** Regalia tracking: the same values, minus Scrollery Print (never 3). */
    public const REGALIA_PENDING     = 0;
    public const REGALIA_ASSIGNED    = 1;
    public const REGALIA_COMPLETE    = 2;
    public const REGALIA_IN_PROGRESS = 4;
    public const REGALIA_NOT_NEEDED  = 5;

    /** Officer seats a court's awards can be given from, in roster order. */
    private const GRANTOR_SEATS = ['Monarch', 'Regent', 'Prime Minister', 'Champion', 'GMR'];

    /**
     * Effective is_ladder, including kingdom-original ladders.
     *
     * Award::pseudoLadderKingdomAwardIds() is the curated list of kingdom
     * invented ladders -- awards with no backing ork_award row, which therefore
     * cannot be detected from either is_ladder column. It is NOT a new source of
     * truth: Award, Player, Report, model.Award and controller.Court already
     * consult it, and Court_detail.tpl is handed it for the award picker. This
     * class was the only ladder-aware consumer that did not, which is why
     * Order of the Hunter offered a rank picker and then rendered as a one-off
     * award on the same screen.
     *
     * Consequences beyond the pill: ledgerAlreadyHasHonor only runs its
     * duplicate guard when a row is effectively a ladder or a title, so these
     * awards previously had no same-day duplicate protection at all.
     *
     * Ids are cast to int and inlined rather than bound: this is a SQL fragment
     * spliced into several queries, there is no parameter list to bind against,
     * and the values are a hardcoded constant list.
     *
     * The list is hardcoded and goes stale whenever a kingdom invents a ladder
     * (class.Award.php says so, and says it is why Painted Skies' Hunter lost
     * its ranks). The replacement reads ka.is_ladder and is written but unmerged
     * on Tobias/feature/kingdom-ladder-awards (be5c0314) -- note its migration
     * re-adds the is_ladder column, which has existed since 2014. When that
     * lands, this method collapses back to the two-column GREATEST.
     *
     * Expects the kingdomaward aliased `ka` and the award aliased `a`.
     */
    private static function sqlEffectiveIsLadder(): string
    {
        return Award::sqlEffectiveIsLadder('ka', 'a');
    }

    private $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Auth
    // -----------------------------------------------------------------------

    /**
     * Returns true if $uid may manage courts for this kingdom/park.
     * Grants access to: kingdom editors, park editors (for park courts),
     * and officers with role Monarch/Regent/Prime Minister.
     */
    public function canManage($uid, $kingdom_id, $park_id = 0)
    {
        if ($uid <= 0 || !valid_id($kingdom_id)) {
            return false;
        }

        if (Ork3::$Lib->authorization->HasAuthority($uid, AUTH_KINGDOM, $kingdom_id, AUTH_EDIT)) {
            return true;
        }

        if ($park_id > 0 && Ork3::$Lib->authorization->HasAuthority($uid, AUTH_PARK, $park_id, AUTH_EDIT)) {
            return true;
        }

        // Check officer role (kingdom-level)
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT 1 FROM ' . DB_PREFIX . 'officer
             WHERE mundane_id = ' . (int)$uid . '
               AND kingdom_id = ' . (int)$kingdom_id . '
               AND park_id = 0
               AND role IN (\'Monarch\',\'Regent\',\'Prime Minister\')
             LIMIT 1'
        );
        if ($r && $r->Next()) {
            return true;
        }

        // Check officer role (park-level)
        if ($park_id > 0) {
            $this->db->Clear();
            $r2 = $this->db->DataSet(
                'SELECT 1 FROM ' . DB_PREFIX . 'officer
                 WHERE mundane_id = ' . (int)$uid . '
                   AND kingdom_id = ' . (int)$kingdom_id . '
                   AND park_id = ' . (int)$park_id . '
                   AND role IN (\'Monarch\',\'Regent\',\'Prime Minister\')
                 LIMIT 1'
            );
            if ($r2 && $r2->Next()) {
                return true;
            }
        }

        return false;
    }

    // -----------------------------------------------------------------------
    // Courts
    // -----------------------------------------------------------------------

    /**
     * Courts in scope.
     *
     * SCOPE. A park request is always that park's courts alone. A kingdom request
     * defaults to the kingdom's OWN courts (park_id = 0) — the Court Planner and the
     * Kingdom profile's court tab both mean "the courts this kingdom runs", and
     * folding every subordinate park's courts into those lists is the leak that
     * getUnrecordedCourts documents. Callers that instead need the whole tree —
     * notably the Recommendations Manager, whose court badges come from
     * getRecommendationCourtMap and must name courts the officer can also pick in the
     * court filter — pass $include_park_courts = true, which is exactly the scope
     * getRecommendationCourtMap($kingdom_id, 0, true) returns.
     */
    public function getCourtList($kingdom_id, $park_id = 0, $include_park_courts = false)
    {
        $where = 'c.kingdom_id = ' . (int)$kingdom_id;
        if ($park_id > 0) {
            $where .= ' AND c.park_id = ' . (int)$park_id;
        } elseif (!$include_park_courts) {
            $where .= ' AND (c.park_id = 0 OR c.issued_by = \'kingdom\')';
        }

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT c.court_id, c.name, c.court_date, c.status, c.mode,
                    c.event_calendardetail_id,
                    COUNT(ca.court_award_id) AS award_count,
                    (SELECT COUNT(*) FROM ' . DB_PREFIX . 'court_award sca
                        WHERE sca.court_id = c.court_id
                          AND sca.status = \'staged\') AS staged_count,
                    e.name AS event_name,
                    c.park_id, p.name AS park_name
             FROM ' . DB_PREFIX . 'court c
             LEFT JOIN ' . DB_PREFIX . 'court_award ca
                    ON ca.court_id = c.court_id AND ca.status != \'cancelled\'
             LEFT JOIN ' . DB_PREFIX . 'event_calendardetail cd
                    ON cd.event_calendardetail_id = c.event_calendardetail_id
             LEFT JOIN ' . DB_PREFIX . 'event e ON e.event_id = cd.event_id
             LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = c.park_id
             WHERE ' . $where . '
             GROUP BY c.court_id
             ORDER BY c.court_date DESC, c.court_id DESC'
        );

        $list = [];
        if ($rs) {
            while ($rs->Next()) {
                $list[] = [
                    'CourtId'               => (int)$rs->court_id,
                    'Name'                  => $rs->name,
                    'CourtDate'             => $rs->court_date,
                    'Status'                => $rs->status,
                    'Mode'                  => $rs->mode ?: 'run',
                    'AwardCount'            => (int)$rs->award_count,
                    'StagedCount'           => (int)$rs->staged_count,
                    'EventName'             => $rs->event_name,
                    'EventCalendarDetailId' => (int)$rs->event_calendardetail_id,
                    // ParkId/ParkName let a caller that passed $include_park_courts
                    // tell two same-named park courts apart; 0/'' for kingdom courts.
                    'ParkId'                => (int)$rs->park_id,
                    'ParkName'              => $rs->park_name ?: '',
                ];
            }
        }
        return $list;
    }

    /**
     * Whether a court's awards are given from the kingdom: its own court, or one it
     * holds at a park event. The second keeps its park_id (the place), so anything
     * that means "who is giving this" reads this instead of testing park_id.
     */
    public static function isKingdomCourt($park_id, $issued_by)
    {
        return (int)$park_id === 0 || (string)$issued_by === 'kingdom';
    }

    /**
     * May $uid flip a court between local and Kingdom Court? Only the kingdom may
     * put awards in the kingdom's name, so managing the park is not enough, and a
     * kingdom's own court (ParkId 0) has no park to issue from. $court is a
     * getCourtDetail() row.
     */
    public function canSetIssuedBy($uid, array $court)
    {
        return (int)($court['ParkId'] ?? 0) > 0
            && $this->canManage($uid, $court['KingdomId'] ?? 0, 0);
    }

    /**
     * The body a court's awards and scrolls issue FROM, as [scopeType, scopeId]:
     * the kingdom for a Kingdom Court (even one held at a park), else its park.
     * $court is a getCourtDetail()/getCourtAwardForGrant() row. A park court whose
     * park id is somehow 0 falls back to the kingdom.
     *
     * @return array{0: string, 1: int}
     */
    public static function issuingScope(array $court)
    {
        $parkId = (int)($court['ParkId'] ?? 0);
        $kingdomCourt = array_key_exists('IsKingdomCourt', $court)
            ? (bool)$court['IsKingdomCourt']
            : self::isKingdomCourt($parkId, $court['IssuedBy'] ?? '');
        if ($kingdomCourt || $parkId <= 0) {
            return ['kingdom', (int)($court['KingdomId'] ?? 0)];
        }
        return ['park', $parkId];
    }

    /**
     * May $uid put this court's awards on the permanent record (grant, finalize)?
     * canManage() over the ISSUING scope rather than the court's place: a Kingdom
     * Court held at a park issues in the kingdom's name, so its host park's officers
     * may run the planner but not grant or finalize. Same rule update_court applies
     * to flipping a court to Kingdom Court.
     */
    public function canIssueForCourt($uid, array $court)
    {
        [$scopeType] = self::issuingScope($court);
        return $this->canManage(
            $uid,
            (int)($court['KingdomId'] ?? 0),
            $scopeType === 'park' ? (int)$court['ParkId'] : 0
        );
    }

    /** The planner's browser-tab title: "{name} Court Plan", without a doubled "Court". */
    public static function planPageTitle($name)
    {
        $name = trim((string)$name);
        return preg_match('/\bcourt$/i', $name) ? $name . ' Plan' : $name . ' Court Plan';
    }

    public function getCourtDetail($court_id)
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT c.*,
                    e.name   AS event_name,
                    p.name   AS park_name,
                    k.name   AS kingdom_name,
                    cd.event_start,
                    rm.persona AS recorder_persona
             FROM ' . DB_PREFIX . 'court c
             LEFT JOIN ' . DB_PREFIX . 'event_calendardetail cd
                    ON cd.event_calendardetail_id = c.event_calendardetail_id
             LEFT JOIN ' . DB_PREFIX . 'event e ON e.event_id = cd.event_id
             LEFT JOIN ' . DB_PREFIX . 'park p   ON p.park_id   = c.park_id
             LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = c.kingdom_id
             LEFT JOIN ' . DB_PREFIX . 'mundane rm ON rm.mundane_id = c.recorder_mundane_id
             WHERE c.court_id = ' . (int)$court_id . '
             LIMIT 1'
        );
        if (!$rs || !$rs->Next()) {
            return null;
        }

        return [
            'CourtId'               => (int)$rs->court_id,
            'KingdomId'             => (int)$rs->kingdom_id,
            'ParkId'                => (int)$rs->park_id,
            'IssuedBy'              => (string)$rs->issued_by,
            'IsKingdomCourt'        => self::isKingdomCourt($rs->park_id, $rs->issued_by),
            'Name'                  => $rs->name,
            'CourtDate'             => $rs->court_date,
            'HeldBeforeToday'       => $this->dateBeforeToday($rs->court_date),
            'Status'                => $rs->status,
            'EventCalendarDetailId' => (int)$rs->event_calendardetail_id,
            'EventName'             => $rs->event_name,
            'ParkName'              => $rs->park_name,
            'KingdomName'           => $rs->kingdom_name,
            'CreatedBy'             => (int)$rs->created_by,
            'RecorderMundaneId'     => (int)$rs->recorder_mundane_id,
            'RecorderPersona'       => $rs->recorder_persona ?? '',
            'LastPrintedAt'         => $rs->last_printed_at,
            'LastPrintedAwardCount' => isset($rs->last_printed_award_count) && $rs->last_printed_award_count !== null
                ? (int)$rs->last_printed_award_count
                : null,
        ];
    }

    // -----------------------------------------------------------------------
    // Write helpers (mutations moved out of Controller_CourtAjax so all DB work
    // lives in the lib layer). Callers own request-parse/validation/auth/JSON.
    // -----------------------------------------------------------------------

    private function esc($v)
    {
        return str_replace(["'", '\\'], ["''", '\\\\'], $v);
    }

    /**
     * Insert a new court and return its id, or 0 if the court date is malformed.
     *
     * The court date is copied verbatim onto every award this court commits to the
     * permanent player record, so it is validated HERE as well as in the
     * controller: no future caller gets to write a '0000-00-00' award date by
     * skipping the request-layer check. '' means "undated", which is legitimate.
     */
    public function createCourt($kingdom_id, $park_id, $name, $court_date, $event_cd, $created_by)
    {
        $kingdom_id = (int)$kingdom_id;
        $park_id    = (int)$park_id;
        $event_cd   = (int)$event_cd;
        $created_by = (int)$created_by;
        $court_date = trim((string)$court_date);
        if ($court_date !== '' && $this->validDate($court_date) === null) {
            return 0;
        }
        $date_val   = ($court_date !== '') ? "'" . $this->esc($court_date) . "'" : 'NULL';
        $event_val  = $event_cd > 0 ? $event_cd : 'NULL';

        $this->db->Clear();
        $this->db->Execute(
            'INSERT INTO ' . DB_PREFIX . 'court
             (kingdom_id, park_id, name, court_date, event_calendardetail_id, created_by)
             VALUES (' . $kingdom_id . ', ' . $park_id . ', \'' . $this->esc($name) . '\',
                     ' . $date_val . ', ' . $event_val . ', ' . $created_by . ')'
        );
        $this->db->Clear();
        $row = $this->db->DataSet('SELECT LAST_INSERT_ID() AS court_id');
        return ($row && $row->Next()) ? (int)$row->court_id : 0;
    }

    /** Set the workflow status of a court (caller validates the value). */
    public function updateCourtStatus($court_id, $status)
    {
        $this->db->Clear();
        $this->db->Execute(
            'UPDATE ' . DB_PREFIX . 'court SET status = \'' . $this->esc($status) . '\'
             WHERE court_id = ' . (int)$court_id
        );
    }

    /**
     * Stamp when the court packet was last printed (spec §4). Backs the paper's
     * "printed <date>" line and the Record Court drift warning. Also records the
     * award count at that moment (courtChangedSincePrint() below compares against
     * it) — court_award.modified is ON UPDATE CURRENT_TIMESTAMP, so a timestamp
     * comparison would false-positive on every mark (Given/Skipped/giver change);
     * a row-count comparison only fires when a walk-on is added or a row is
     * removed, which is the only thing that actually renumbers the sheet.
     */
    public function markCourtPrinted($court_id)
    {
        $court_id = (int)$court_id;
        if (!valid_id($court_id)) {
            return false;
        }

        // Printing the packet is the other moment the seats that will confer these
        // honors are known — capture them before a reign change can move them.
        $this->snapshotCourtGivers($court_id);

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'UPDATE ' . DB_PREFIX . 'court c
                SET c.last_printed_at = NOW(),
                    c.last_printed_award_count = (
                        SELECT COUNT(*) FROM ' . DB_PREFIX . 'court_award ca
                         WHERE ca.court_id = c.court_id
                    )
              WHERE c.court_id = ' . $court_id
        );

        return $rs && $rs->Size() >= 1;
    }

    /**
     * True when the court's current award count differs from the count recorded
     * at last print (spec §5) — i.e. a walk-on was added, or a row removed, since
     * the paper was printed, so the numbering on screen no longer matches the
     * numbering the recorder is holding.
     *
     * Deliberately NOT a timestamp comparison against court_award.modified: that
     * column is ON UPDATE CURRENT_TIMESTAMP, so it bumps on every mark (Given /
     * Skipped / giver change) even though marking never changes the row count or
     * renumbers anything. A count comparison is the only signal that tracks what
     * actually invalidates the paper.
     *
     * Never printed => false: there is no paper to diverge from.
     * Printed before this column existed (count is NULL) => false: nothing to
     * compare against, so don't guess.
     */
    public function courtChangedSincePrint($court_id)
    {
        $court_id = (int)$court_id;
        if (!valid_id($court_id)) {
            return false;
        }

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT c.last_printed_at, c.last_printed_award_count,
                    (SELECT COUNT(*) FROM ' . DB_PREFIX . 'court_award ca
                      WHERE ca.court_id = c.court_id) AS current_count
               FROM ' . DB_PREFIX . 'court c
              WHERE c.court_id = ' . $court_id
        );

        if (!$rs || !$rs->Next() || empty($rs->last_printed_at) || $rs->last_printed_award_count === null) {
            return false;
        }

        return (int)$rs->current_count !== (int)$rs->last_printed_award_count;
    }

    /**
     * Edit a court's own metadata (spec 0.1). Permitted in draft and published;
     * refused once complete, because finalized rows already carry the date.
     *
     * Partial by design: only the keys supplied are written.
     */
    public function updateCourt($court_id, array $fields)
    {
        $court_id = (int)$court_id;
        if (!valid_id($court_id) || !$fields) {
            return false;
        }

        $map = [
            'Name'                  => 'name',
            'CourtDate'             => 'court_date',
            'EventCalendarDetailId' => 'event_calendardetail_id',
            'RecorderMundaneId'     => 'recorder_mundane_id',
        ];

        if (!empty($fields['RecorderMundaneId']) && Legend::isLegend((int)$fields['RecorderMundaneId'])) {
            return false;
        }

        $sets = [];
        if (array_key_exists('IssuedBy', $fields)) {
            // Only 'local' or 'kingdom', and only on a park court: a kingdom's own
            // court has no park to issue from. Refuse rather than coerce.
            if (!in_array($fields['IssuedBy'], ['local', 'kingdom'], true)) {
                return false;
            }
            $issued_by = $fields['IssuedBy'];
            $this->db->Clear();
            $cr = $this->db->DataSet('SELECT park_id FROM ' . DB_PREFIX . 'court WHERE court_id = ' . $court_id . ' LIMIT 1');
            if (!$cr || !$cr->Next() || (int)$cr->park_id === 0) {
                return false;
            }
            // The stored giver roster belongs to the old issuer. Listed first because
            // MariaDB evaluates SET left to right, so re-saving the same value keeps it.
            $sets[] = 'giver_snapshot = IF(issued_by = \'' . $issued_by . '\', giver_snapshot, NULL)';
            // The court's grantor was picked from that issuer's officers, so it goes too.
            foreach (['grantor_mundane_id', 'grantor_scope', 'grantor_role'] as $column) {
                $sets[] = $column . ' = IF(issued_by = \'' . $issued_by . '\', ' . $column . ', NULL)';
            }
            $sets[] = 'issued_by = \'' . $issued_by . '\'';
        }
        if (array_key_exists('Grantor', $fields)) {
            // Resolved against the roster of the CURRENT issuer, so it cannot travel
            // with a change of issuer.
            $grantor = array_key_exists('IssuedBy', $fields) ? null : $this->resolveGrantor($court_id, $fields['Grantor']);
            if ($grantor === null) {
                return false;
            }
            $sets = array_merge($sets, $this->grantorSets($grantor));
        }
        foreach ($map as $key => $column) {
            if (!array_key_exists($key, $fields)) {
                continue;
            }
            $value = $fields[$key];
            if ($column === 'name') {
                $sets[] = 'name = \'' . $this->esc((string)$value) . '\'';
            } elseif ($column === 'court_date') {
                // Same reasoning as createCourt: this value becomes the awarded
                // date on the permanent record, so a malformed one refuses the
                // whole edit rather than being stored as '0000-00-00'.
                $value = trim((string)$value);
                if ($value === '') {
                    $sets[] = 'court_date = NULL';
                } elseif ($this->validDate($value) === null) {
                    return false;
                } else {
                    $sets[] = 'court_date = \'' . $this->esc($value) . '\'';
                }
            } else {
                $sets[] = $column . ' = ' . ((int)$value > 0 ? (int)$value : 'NULL');
            }
        }

        if (!$sets) {
            return false;
        }

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'UPDATE ' . DB_PREFIX . 'court SET ' . implode(', ', $sets) . '
              WHERE court_id = ' . $court_id . ' AND status <> \'complete\''
        );

        if (!$rs) {
            return false;
        }
        if ($rs->Size() >= 1) {
            return true;
        }

        // Size() is PDO rowCount() — CHANGED rows, not matched rows. ork_court
        // has no row_version and this UPDATE bumps nothing, so an edit whose
        // values all equal what is already stored reports 0 and is
        // indistinguishable from "the status <> 'complete' guard refused".
        // The Edit Details modal always posts all four fields, so a save with
        // no net change hit that path and told the officer a *draft* court
        // could not be edited because it was complete. Read the row back to
        // tell the two apart: still editable means nothing simply differed.
        // (updateAward is immune only because it always appends
        // 'row_version = row_version + 1', so its UPDATE always changes a row.)
        $this->db->Clear();
        $chk = $this->db->DataSet(
            'SELECT 1 FROM ' . DB_PREFIX . 'court
              WHERE court_id = ' . $court_id . ' AND status <> \'complete\' LIMIT 1'
        );

        return (bool)($chk && $chk->Next());
    }

    /**
     * May $caller_uid put recommendation $rec_id on a court line for $mundane_id?
     * The rec must exist and be ABOUT that recipient — otherwise any officer could
     * attach another player's rec id and read its reason and recommender back out
     * of getCourtAwards. A Monarchy Only rec additionally needs a caller who can see
     * it (RecommendationVisibility::canSee); no caller (0) is refused, fail closed.
     */
    public function canUseRecForLine($rec_id, $mundane_id, $caller_uid = 0)
    {
        return $this->recUsableForLine(
            Ork3::$Lib->recommendationvisibility->loadRec((int)$rec_id),
            (int)$mundane_id,
            (int)$caller_uid
        );
    }

    /** canUseRecForLine() on a rec already loaded by RecommendationVisibility::loadRec(). */
    private function recUsableForLine(?array $rec, int $mundane_id, int $caller_uid): bool
    {
        if ($rec === null || $mundane_id <= 0 || $rec['MundaneId'] !== $mundane_id) {
            return false;
        }
        return Ork3::$Lib->recommendationvisibility->canSee($caller_uid, $rec);
    }

    /**
     * The court-side name for THE single publishing gate,
     * RecommendationVisibility::publishable_citation (one implementation): '' when
     * the line's rec is Monarchy Only now and the citation is its reason (trimmed),
     * else the citation unchanged. Used by every publishing writer
     * (commitStagedAward/setAwardId, reconcileGrantForRecommendation, addAward), the
     * public reader (getCourtReportDetail) and the officer readers
     * (withholdHiddenRecs, getUngrantedFromLastCourt).
     */
    private static function publishable_citation(string $publicComment, string $recReason, bool $recMonarchyOnly): string
    {
        return RecommendationVisibility::publishable_citation($publicComment, $recReason, $recMonarchyOnly);
    }

    /**
     * The citation a court line PUBLISHES, the one rule shared by the commit path
     * (commitStagedAward) and anything that has to show that citation ahead of
     * commit — Scrollery's court print run, whose scrolls are printed before court.
     *
     * Precedence (spec 6.1): the officer's public comment; else the originating
     * rec's reason, but only when the officer did not explicitly clear the
     * citation and the rec is not Monarchy Only; else nothing. The result then
     * passes the publishing gate (publishable_citation()), so a Monarchy Only
     * reason saved verbatim as the typed comment is withheld too.
     *
     * Public static and DB-free on purpose: it is a pure decision over four facts
     * the caller has already read. Not JSON-reachable — Court is not whitelisted.
     */
    public static function effectiveCitation(
        string $publicComment,
        bool $publicCommentCleared,
        string $recReason,
        bool $recMonarchyOnly
    ): string {
        $note = $publicComment !== ''
            ? $publicComment
            : ((!$publicCommentCleared && !$recMonarchyOnly) ? $recReason : '');

        return self::publishable_citation($note, $recReason, $recMonarchyOnly);
    }

    /**
     * The gate for text tied to recommendation $rec_id (its CURRENT reason and
     * state), for callers outside Court such as the Recs Manager grant note.
     */
    public function publishableCitationForRec($publicComment, $rec_id)
    {
        return Ork3::$Lib->recommendationvisibility->publishable_text_for_rec((string)$publicComment, (int)$rec_id);
    }

    /**
     * Server-side backstop for a stale planner. A planner opened while a rec was
     * public holds its reason; if the rec is hidden afterwards, that tab could still
     * post the reason as the line's PublicComment (Grant modal pre-fill, "(Start from
     * Rec)"), and commitStagedAward publishes a typed comment as-is. So a citation
     * that IS the line's rec's reason (trimmed) is refused while that rec is Monarchy
     * Only. CourtAjax checks this first and answers HIDDEN_CITATION_MESSAGE (not the
     * reload status: a reload would never clear it); stageAward/updateAward keep it
     * as the backstop. Court reads present such a stored citation as empty
     * (withholdHiddenRecs), so no tab is left holding it. Anything the officer
     * actually wrote, and a public rec's reason, are unaffected.
     */
    public function isHiddenRecCitation($court_award_id, $comment)
    {
        $court_award_id = (int)$court_award_id;
        $comment        = trim((string)$comment);
        if ($court_award_id <= 0 || $comment === '') {
            return false;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT rec.reason, rec.monarchy_only
               FROM ' . DB_PREFIX . 'court_award ca
               JOIN ' . DB_PREFIX . 'recommendations rec ON rec.recommendations_id = ca.recommendations_id
              WHERE ca.court_award_id = ' . $court_award_id . ' LIMIT 1'
        );
        return (bool)($rs && $rs->Next()
            && self::publishable_citation($comment, (string)($rs->reason ?? ''), (int)$rs->monarchy_only !== 0) === '');
    }

    /**
     * A rec's effective visibility changed (hide, unhide, pass-down): bump
     * row_version on every still-open court line drawn from it. The heartbeat's
     * version stamp is built from court_award rows, so this is what makes open
     * planners re-fetch the line (and its RecMonarchyOnly / RecReason) — and it
     * makes any stale write still carrying the old RowVersion fail with the
     * existing "this row changed — reload" answer. Committed and cancelled lines
     * are history and are left alone.
     */
    public function bumpOpenLinesForRec($rec_id)
    {
        $rec_id = (int)$rec_id;
        if ($rec_id <= 0) {
            return;
        }
        $this->db->Clear();
        $this->db->Execute(
            'UPDATE ' . DB_PREFIX . 'court_award SET row_version = row_version + 1
              WHERE recommendations_id = ' . $rec_id . '
                AND status NOT IN (\'given\', \'cancelled\')'
        );
    }

    /**
     * Add an award to a court. Enforces object-level authorization: the
     * kingdomaward must belong to $kingdom_id (the court's own kingdom), else
     * an officer could attach another kingdom's award id. Returns the assembled
     * award payload on success, or false if the award is out of scope.
     *
     * $enrich = false skips the two display-only SELECTs (recipient persona +
     * award name/flags, and the originating recommendation's reason) and the
     * artisan load, returning only the identity fields. Bulk callers such as
     * prepopulate_from_last_court check nothing but `!== false`, and paid ~3
     * queries per row for a payload they discarded.
     *
     * $caller_uid is the officer making the add. A recommendation-backed line is
     * refused (false) unless canUseRecForLine() passes: the rec must be about
     * $mundane_id, and a Monarchy Only rec must be visible to the caller. The
     * default 0 therefore refuses every hidden rec.
     */
    public function addAward($court_id, $kingdom_id, $mundane_id, $kingdomaward_id, $rank, $rec_id, $pass_to_local, $notes, $public_comment, $enrich = true, $caller_uid = 0)
    {
        $court_id        = (int)$court_id;
        $kingdom_id      = (int)$kingdom_id;
        $mundane_id      = (int)$mundane_id;
        $kingdomaward_id = (int)$kingdomaward_id;
        $rank            = (int)$rank;
        $rec_id          = (int)$rec_id;
        $pass_to_local   = $pass_to_local ? 1 : 0;

        // Object-level authorization / IDOR guard.
        $this->db->Clear();
        $chk = $this->db->DataSet(
            'SELECT 1 FROM ' . DB_PREFIX . 'kingdomaward
              WHERE kingdomaward_id = ' . $kingdomaward_id . '
                AND kingdom_id = ' . $kingdom_id . ' LIMIT 1'
        );
        if (!$chk || !$chk->Next()) {
            return false;
        }

        // Object-level authorization for the recommendation itself. Loaded once:
        // its Monarchy Only state below comes from this same read.
        $vis = Ork3::$Lib->recommendationvisibility;
        $rec = $rec_id > 0 ? $vis->loadRec($rec_id) : null;
        if ($rec_id > 0 && !$this->recUsableForLine($rec, $mundane_id, (int)$caller_uid)) {
            return false;
        }

        // Idempotent add for a recommendation-backed line. One recommendation is one
        // honor, so a court carries it at most once. Without this, a double-click on
        // "Add Selected" (or a retry after a flaky response) creates two court_award
        // rows for the same rec. Per-line idempotency does not help there —
        // claimStagedForGrant guarantees each LINE commits once, so two lines finalize
        // into two ork_awards rows for one recommendation.
        // 'cancelled' is excluded on purpose: an officer who skipped a rec and then
        // deliberately re-adds it must get a fresh, live line.
        $existing = null;
        if ($rec_id > 0) {
            // Match on the rec id OR on the HONOR itself. The honor is the cluster
            // (mundane_id + kingdomaward_id + rank), not the recommendation: several
            // people routinely recommend the same person for the same award, and each
            // of those sibling recs has its own recommendations_id. Keying the probe
            // on the rec id alone let every sibling add its own court line, and at
            // finalize each line is its own idempotency key — claimStagedForGrant
            // succeeds once per line, so one honor reached ork_awards N times. This is
            // the same match reconcileGrantForRecommendation uses to close court lines.
            $this->db->Clear();
            $dup = $this->db->DataSet(
                'SELECT court_award_id, rank, sort_order, pass_to_local, notes,
                        public_comment, recommendations_id, public_comment_cleared, status, scroll_status, regalia_status
                   FROM ' . DB_PREFIX . "court_award
                  WHERE court_id = " . $court_id . '
                    AND (recommendations_id = ' . $rec_id . '
                         OR (mundane_id = ' . $mundane_id . '
                             AND kingdomaward_id = ' . $kingdomaward_id . '
                             AND rank = ' . $rank . "))
                    AND status != 'cancelled'
                  ORDER BY court_award_id LIMIT 1"
            );
            if ($dup && $dup->Next()) {
                $existing = [
                    'court_award_id' => (int)$dup->court_award_id,
                    'rank'           => (int)$dup->rank,
                    'sort_order'     => (int)$dup->sort_order,
                    'pass_to_local'  => (int)$dup->pass_to_local,
                    'notes'          => (string)($dup->notes ?? ''),
                    'public_comment' => (string)($dup->public_comment ?? ''),
                    'rec_id'         => (int)$dup->recommendations_id,
                    'cleared'        => (int)$dup->public_comment_cleared,
                    'status'         => (string)$dup->status,
                    'scroll_status'  => (int)$dup->scroll_status,
                    'regalia_status' => (int)$dup->regalia_status,
                ];
            }
        }

        // Defaults for a freshly-inserted line; overwritten below when we are handing
        // back the line that already exists for this recommendation.
        $status         = 'planned';
        $scroll_status  = 0;
        $regalia_status = 0;

        if ($existing !== null) {
            // Repeat add — return the live line as-is. Deliberately does NOT overwrite
            // its notes/public_comment/rank with the incoming values: the officer may
            // have edited them since, and a stray double-submit must never clobber
            // real edits.
            $court_award_id = $existing['court_award_id'];
            $rank           = $existing['rank'];
            $sort           = $existing['sort_order'];
            $pass_to_local  = $existing['pass_to_local'];
            $notes          = $existing['notes'];
            // Echoed back to the planner: never as a hidden rec's reason.
            $public_comment = $this->publishableCitationForRec($existing['public_comment'], $existing['rec_id']);
            $status         = $existing['status'];
            $scroll_status  = $existing['scroll_status'];
            $regalia_status = $existing['regalia_status'];
            $cleared        = $existing['cleared'];
        } else {
            // Next sort_order — the bottom of the whole running order, notes included,
            // so a new award never lands above a trailing note.
            $sort = $this->edgeSortOrder($court_id, 'bottom');

            $rec_val   = $rec_id > 0 ? $rec_id : 'NULL';
            $notes_val = "'" . $this->esc($notes) . "'";

            // public_comment_cleared is ONLY the officer's explicit "(Clear)". A Monarchy
            // Only rec's reason is withheld by reading the rec's CURRENT state wherever
            // the reason would be used (commitStagedAward, the planner, the Record view),
            // not by a flag written here: a flag set at add time went stale when the rec
            // was later unhidden, and the line then never inherited its reason.
            $cleared = 0;
            // Never store a hidden rec's reason as this line's citation (e.g. a
            // prepopulated copy from the last court).
            if ($rec !== null && $rec['MonarchyOnly'] !== 0) {
                $public_comment = $this->publishableCitationForRec($public_comment, $rec_id);
            }

            $this->db->Clear();
            $this->db->Execute(
                'INSERT INTO ' . DB_PREFIX . 'court_award
             (court_id, mundane_id, kingdomaward_id, rank, recommendations_id,
              sort_order, pass_to_local, notes, public_comment, public_comment_cleared)
             VALUES (' . $court_id . ', ' . $mundane_id . ', ' . $kingdomaward_id . ', ' . $rank . ',
                     ' . $rec_val . ', ' . $sort . ', ' . $pass_to_local . ', ' . $notes_val . ',
                     \'' . $this->esc($public_comment) . '\', ' . $cleared . ')'
            );
            if ($rec_id > 0) {
                // uniq_court_rec (court_id, recommendations_id) makes "one
                // recommendation, at most one line on this court" a database fact,
                // so the check-then-insert probe above can no longer be passed by
                // two reeves working the same pending-recs list at once.
                //
                // PDO runs in ERRMODE_WARNING here, so the losing INSERT does not
                // throw — it silently writes nothing — and LAST_INSERT_ID() then
                // reports a stale id from an earlier statement. Read the row back
                // by the unique pair instead, which is correct for the winner and
                // hands the loser the winning row rather than someone else's.
                //
                // The read-back also covers the one legitimate collision: a line
                // the officer previously SKIPPED. The probe above deliberately
                // ignores 'cancelled' rows so a deliberate re-add gets a live
                // line; the index does not distinguish them, so revive that row in
                // place (fresh values, moved to the end of the running order)
                // rather than failing an add the officer cannot otherwise make.
                //
                // The revive MUST leave the row indistinguishable from the fresh
                // INSERT it replaces. A cancelled line is not necessarily blank:
                // reconcileGrantForRecommendation ("Grant Award -> remove from
                // court" in the Recs Manager) stamps award_id AND
                // given_by_mundane_id onto the line it closes. Carrying those into
                // the new life is not cosmetic — bulkStagePlanned deliberately
                // preserves a non-zero giver, so commitStagedAward would hand
                // AddAward the earlier officer and ork_awards.given_by_id would
                // permanently credit the wrong person instead of the Crown who
                // conferred it. Clear the whole carried-over state (prior grant
                // link, giver, stale finalize error, and both fulfillment tracks).
                $this->db->Clear();
                $back = $this->db->DataSet(
                    'SELECT court_award_id, status FROM ' . DB_PREFIX . 'court_award
                      WHERE court_id = ' . $court_id . '
                        AND recommendations_id = ' . $rec_id . '
                      ORDER BY court_award_id LIMIT 1'
                );
                $court_award_id = ($back && $back->Next()) ? (int)$back->court_award_id : 0;
                $back_status    = $court_award_id > 0 ? (string)$back->status : '';
                if ($back_status === 'cancelled') {
                    $this->db->Clear();
                    // DataSet, not Execute, so the changed-row count is observable
                    // (row_version always changes, so a matched row always counts).
                    $revived = $this->db->DataSet(
                        'UPDATE ' . DB_PREFIX . 'court_award SET
                             status = \'planned\',
                             rank = ' . $rank . ',
                             sort_order = ' . $sort . ',
                             pass_to_local = ' . $pass_to_local . ',
                             notes = ' . $notes_val . ',
                             public_comment = \'' . $this->esc($public_comment) . '\',
                             public_comment_cleared = ' . $cleared . ',
                             award_id = NULL,
                             given_by_mundane_id = NULL,
                             grantor_mundane_id = NULL,
                             grantor_scope = NULL,
                             grantor_role = NULL,
                             last_finalize_error = NULL,
                             scroll_status = 0,
                             regalia_status = 0,
                             scroll_maker_id = NULL,
                             regalia_maker_id = NULL,
                             row_version = row_version + 1
                          WHERE court_award_id = ' . $court_award_id . '
                            AND status = \'cancelled\''
                    );
                    // The regalia pieces ticked in the line's earlier life go too.
                    // Its ended assignments stay ended: reviving restores no access.
                    // Only when this UPDATE revived it: a concurrent add that already
                    // did may have ticked pieces on the live line since.
                    if ($revived && (int)$revived->Size() >= 1) {
                        $this->forgetRegaliaPieces($court_award_id);
                    }
                } elseif ($back_status !== '') {
                    // Lost the insert race: hand back the winner's line as it stands.
                    $status = $back_status;
                    $this->db->Clear();
                    $won = $this->db->DataSet('SELECT public_comment_cleared FROM ' . DB_PREFIX . 'court_award WHERE court_award_id = ' . $court_award_id . ' LIMIT 1');
                    if ($won && $won->Next()) {
                        $cleared = (int)$won->public_comment_cleared;
                    }
                }
            } else {
                // Walk-on line (recommendations_id NULL, so outside the unique
                // index). LAST_INSERT_ID() is connection-scoped, so it is the ONLY
                // safe way to name the row we just wrote. A "highest id for this
                // court" re-query is not: two officers adding to the same court
                // (the multi-reeve case this tool is built for) would each read
                // back whichever INSERT committed last, and every follow-up action
                // keyed off that id would mutate the other officer's award.
                $this->db->Clear();
                $idr = $this->db->DataSet('SELECT LAST_INSERT_ID() AS court_award_id');
                $court_award_id = ($idr && $idr->Next()) ? (int)$idr->court_award_id : 0;
            }
        }

        $persona     = '';
        $park_abbrev = '';
        $award_name  = '';
        $is_ladder   = false;
        $is_title    = false;
        $is_legend   = false;
        $rec_reason  = '';
        $rec_hidden  = false;

        if ($enrich) {
            // Fetch persona + award_name for response
            $this->db->Clear();
            $info = $this->db->DataSet(
                'SELECT m.persona, m.is_legend, p.abbreviation AS park_abbrev, IFNULL(ka.name, a.name) AS award_name,
                        ' . self::sqlEffectiveIsLadder() . ' AS is_ladder,
                        ' . self::SQL_EFFECTIVE_IS_TITLE . ' AS is_title
                 FROM ' . DB_PREFIX . 'mundane m
                 LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id
                 JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ' . $kingdomaward_id . '
                 LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id
                 WHERE m.mundane_id = ' . $mundane_id . '
                 LIMIT 1'
            );
            if ($info && $info->Next()) {
                $persona     = $info->persona;
                $is_legend   = (int)$info->is_legend === 1;
                $park_abbrev = $info->park_abbrev ?? '';
                $award_name  = $info->award_name;
                $is_ladder   = (bool)(int)$info->is_ladder;
                $is_title    = (bool)(int)$info->is_title;
            }

            if ($rec !== null) {
                // The caller passed recUsableForLine(), so it may see this reason.
                $this->db->Clear();
                $rr = $this->db->DataSet('SELECT reason FROM ' . DB_PREFIX . 'recommendations WHERE recommendations_id = ' . $rec_id . ' LIMIT 1');
                if ($rr && $rr->Next()) {
                    $rec_reason = $rr->reason ?? '';
                }
                $rec_hidden = $rec['MonarchyOnly'] !== 0;
            }
            // A repeat add can return a line tied to a SIBLING rec of the same honor;
            // the flag must describe what that line would publish.
            if (!$rec_hidden && $existing !== null && $existing['rec_id'] > 0 && $existing['rec_id'] !== $rec_id) {
                $sibling    = $vis->loadRec($existing['rec_id']);
                $rec_hidden = $sibling !== null && $sibling['MonarchyOnly'] !== 0;
            }
        }

        return [
            'CourtAwardId'      => $court_award_id,
            'MundaneId'         => $mundane_id,
            'Persona'           => $persona,
            'IsLegend'          => $is_legend,
            'ParkAbbrev'        => $park_abbrev,
            'KingdomAwardId'    => $kingdomaward_id,
            'AwardName'         => $award_name,
            'IsLadder'          => $is_ladder,
            'IsTitle'           => $is_title,
            'Rank'              => $rank,
            'RecommendationsId' => $rec_id ?: null,
            'SortOrder'         => $sort,
            'PassToLocal'       => (bool)$pass_to_local,
            'Notes'             => $notes,
            'PublicComment'     => $public_comment,
            // The planner builds the new row from this payload, so it must carry the
            // line's real citation state: without these the row rendered as
            // "inherits the rec reason" and offered (Start from Rec) on a hidden rec.
            'PublicCommentCleared' => (bool)$cleared,
            'RecMonarchyOnly'   => $rec_hidden,
            'RecReason'         => $rec_reason,
            'Status'            => $status,
            'ScrollStatus'      => $scroll_status,
            'RegaliaStatus'     => $regalia_status,
            'Artisans'          => ($enrich && $existing !== null) ? $this->getArtisans($court_award_id) : [],
            'AlreadyOnCourt'    => $existing !== null,
            // Pieces only a repeat add can have; null (unknown) if they cannot be read.
            'RegaliaGarments'   => $existing !== null ? $this->regaliaPiecesOrNull((int)$court_award_id) : [],
            'SuggestedGarments' => Regalia::suggestGarments((string)$award_name, $is_title),
        ];
    }

    /** Artisans credited on one court_award, in insertion order. */
    public function getArtisans($court_award_id)
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT caa.court_award_artisan_id, caa.mundane_id, caa.contribution, m.persona
             FROM ' . DB_PREFIX . 'court_award_artisan caa
             LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = caa.mundane_id
             WHERE caa.court_award_id = ' . (int)$court_award_id . '
             ORDER BY caa.court_award_artisan_id'
        );
        $out = [];
        if ($rs) {
            while ($rs->Next()) {
                $out[] = [
                    'CourtAwardArtisanId' => (int)$rs->court_award_artisan_id,
                    'MundaneId'           => (int)$rs->mundane_id,
                    'Persona'             => $rs->persona,
                    'Contribution'        => $rs->contribution,
                ];
            }
        }
        return $out;
    }

    /**
     * End the regalia measurement access these lines no longer justify
     * (Regalia::syncCourtAwards: line removed, cancelled, regalia done or maker
     * changed). Never fails the court action it follows: Regalia::access()
     * makes the same check on every read, so a failure here cannot leave
     * access open.
     *
     * @param list<int> $court_award_ids
     */
    private function endRegaliaAccess(array $court_award_ids): void
    {
        try {
            Regalia::syncCourtAwards($court_award_ids);
        } catch (Throwable $e) {
            error_log('Court: regalia access sync failed for lines ' . implode(',', array_map('intval', $court_award_ids)) . ' (' . get_class($e) . ')');
        }
    }

    /** Drop a line's stored regalia pieces; logged, never fatal to the court action. */
    private function forgetRegaliaPieces(int $court_award_id): void
    {
        try {
            Regalia::forgetCourtPieces($court_award_id);
        } catch (Throwable $e) {
            error_log('Court: regalia pieces not cleared for line ' . $court_award_id . ' (' . get_class($e) . ')');
        }
    }

    /** @return list<string>|null a line's regalia pieces, null if they cannot be read */
    private function regaliaPiecesOrNull(int $court_award_id): ?array
    {
        try {
            return Regalia::courtState($court_award_id)['Garments'];
        } catch (Throwable $e) {
            return null;
        }
    }

    /** court_id owning a court_award row, or 0 if the award does not exist. */
    public function getCourtAwardCourtId($court_award_id)
    {
        $this->db->Clear();
        $r = $this->db->DataSet('SELECT court_id FROM ' . DB_PREFIX . 'court_award
                            WHERE court_award_id = ' . (int)$court_award_id . ' LIMIT 1');
        return ($r && $r->Next()) ? (int)$r->court_id : 0;
    }

    /**
     * Delete a court_award (and its artisans). QW5 guard: NEVER hard-DELETE a
     * committed ('given') row — that would destroy the audit trace of a grant
     * already written to the permanent player record. Refuses (returns false) in
     * that case so the caller can surface "already granted"; deletes and returns
     * true otherwise.
     */
    public function removeAward($court_award_id)
    {
        $court_award_id = (int)$court_award_id;

        $this->db->Clear();
        $chk = $this->db->DataSet('SELECT status FROM ' . DB_PREFIX . 'court_award
                            WHERE court_award_id = ' . $court_award_id . ' LIMIT 1');
        if ($chk && $chk->Next() && $chk->status === 'given') {
            return false;
        }

        $this->db->Clear();
        $this->db->Execute('DELETE FROM ' . DB_PREFIX . 'court_award_artisan
                       WHERE court_award_id = ' . $court_award_id);
        $this->db->Clear();
        $this->db->Execute('DELETE FROM ' . DB_PREFIX . 'court_award
                       WHERE court_award_id = ' . $court_award_id);
        $this->endRegaliaAccess([$court_award_id]);
        return true;
    }

    /**
     * Move an open court_award line to another court of the same kingdom.
     *
     * Only an unresolved line ('planned' / 'announced') can move: a staged, given or
     * skipped line carries grant/commit state that belongs to the court it was staged
     * on. The line lands at the bottom of the target's running order and keeps its
     * artisans, notes and scroll/regalia tracking. It is the same line, so its
     * regalia pieces stay ticked and its maker's measurement access goes on as it
     * was, neither ended nor renewed. Returns ['ok' => true] or
     * ['ok' => false, 'error' => string] so the caller can surface the reason.
     */
    public function moveAward($court_award_id, $target_court_id)
    {
        $court_award_id  = (int)$court_award_id;
        $target_court_id = (int)$target_court_id;

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ca.court_id, ca.mundane_id, ca.kingdomaward_id, ca.rank, ca.recommendations_id, ca.status,
                    ca.grantor_scope, c.kingdom_id, c.park_id, c.issued_by
               FROM ' . DB_PREFIX . 'court_award ca
               JOIN ' . DB_PREFIX . 'court c ON c.court_id = ca.court_id
              WHERE ca.court_award_id = ' . $court_award_id . ' LIMIT 1'
        );
        if (!$rs || !$rs->Next()) {
            return ['ok' => false, 'error' => 'Award not found.'];
        }
        $src = ['court_id' => (int)$rs->court_id, 'mundane_id' => (int)$rs->mundane_id,
                'kingdomaward_id' => (int)$rs->kingdomaward_id, 'rank' => (int)$rs->rank,
                'rec' => (int)$rs->recommendations_id, 'status' => (string)$rs->status,
                'kingdom_id' => (int)$rs->kingdom_id, 'park_id' => (int)$rs->park_id,
                'kingdom_court' => self::isKingdomCourt($rs->park_id, $rs->issued_by),
                'grantor_scope' => (string)$rs->grantor_scope];

        if ($src['court_id'] === $target_court_id) {
            return ['ok' => false, 'error' => 'That award is already on this court.'];
        }
        if (!in_array($src['status'], ['planned', 'announced'], true)) {
            return ['ok' => false, 'error' => 'Only a planned or announced award can be moved to another court.'];
        }

        $this->db->Clear();
        $t = $this->db->DataSet(
            'SELECT kingdom_id, park_id, issued_by, status FROM ' . DB_PREFIX . 'court
              WHERE court_id = ' . $target_court_id . ' LIMIT 1'
        );
        if (!$t || !$t->Next()) {
            return ['ok' => false, 'error' => 'Destination court not found.'];
        }
        if ((int)$t->kingdom_id !== $src['kingdom_id']) {
            return ['ok' => false, 'error' => 'An award can only move to a court in the same kingdom.'];
        }
        if ((string)$t->status === 'complete') {
            return ['ok' => false, 'error' => 'That court is complete, so awards can no longer be added to it.'];
        }
        if ($this->courtHasAward($target_court_id, $src['mundane_id'], $src['kingdomaward_id'], $src['rank'])) {
            return ['ok' => false, 'error' => 'That court already has this award for this recipient.'];
        }
        if ($src['rec'] > 0) {
            $this->db->Clear();
            $dup = $this->db->DataSet(
                'SELECT 1 FROM ' . DB_PREFIX . 'court_award
                  WHERE court_id = ' . $target_court_id . ' AND recommendations_id = ' . $src['rec'] . ' LIMIT 1'
            );
            if ($dup && $dup->Next()) {
                return ['ok' => false, 'error' => 'That court already carries this recommendation.'];
            }
        }

        // A seat grantor was picked from the old court's officers. It travels only where
        // that seat still means the same person; a hand-picked 'other' player always does.
        $kingdom_court = self::isKingdomCourt($t->park_id, $t->issued_by);
        $keep_grantor  = $src['grantor_scope'] === 'other'
            || ($kingdom_court === $src['kingdom_court']
                && ((int)$t->park_id === $src['park_id'] || ($kingdom_court && $src['grantor_scope'] === 'kingdom')));
        $drop_grantor  = $keep_grantor ? '' : implode(', ', $this->grantorSets([])) . ', ';

        $sort = $this->edgeSortOrder($target_court_id, 'bottom');
        $this->db->Clear();
        $this->db->Execute(
            'UPDATE ' . DB_PREFIX . 'court_award
                SET ' . $drop_grantor . 'court_id = ' . $target_court_id . ',
                    sort_order = ' . (int)$sort . ',
                    row_version = row_version + 1
              WHERE court_award_id = ' . $court_award_id . '
                AND court_id = ' . $src['court_id'] . '
                AND status IN (\'planned\',\'announced\')'
        );
        $this->db->Clear();
        $chk = $this->db->DataSet(
            'SELECT 1 FROM ' . DB_PREFIX . 'court_award
              WHERE court_award_id = ' . $court_award_id . ' AND court_id = ' . $target_court_id . ' LIMIT 1'
        );
        if (!$chk || !$chk->Next()) {
            return ['ok' => false, 'error' => 'The award changed while moving it. Reload and try again.'];
        }
        return ['ok' => true];
    }

    /**
     * [court_id, recommendations_id, status] for a court_award, or null if absent.
     *
     * `status` is part of the contract: pass_award_to_local writes
     * recommendations.passed_to_local BEFORE calling removeAward, and only
     * removeAward is guarded against a committed ('given') row. Without the status
     * here the caller could not detect the already-granted case up front, so the
     * endpoint reported "already granted and cannot be removed" while leaving the
     * recommendation permanently and wrongly flagged as deferred to the local park,
     * with no rollback.
     */
    public function getCourtAwardForPass($court_award_id)
    {
        $this->db->Clear();
        $r = $this->db->DataSet('SELECT court_id, recommendations_id, status
                            FROM ' . DB_PREFIX . 'court_award
                            WHERE court_award_id = ' . (int)$court_award_id . ' LIMIT 1');
        if (!$r || !$r->Next()) {
            return null;
        }
        return [
            'court_id'           => (int)$r->court_id,
            'recommendations_id' => (int)$r->recommendations_id,
            'status'             => (string)$r->status,
        ];
    }

    /**
     * Set only the status of a court_award (caller validates the value).
     * QW5 guard: refuses to move a committed ('given') row — a stale
     * skip/set-status can never destroy a finalized row's lifecycle. S5
     * optimistic lock: pass $expectedRowVersion to require the client's token
     * still be current. Returns true iff exactly one row changed (row_version is
     * always bumped on a match, so 0 rows == guard hit / stale / gone).
     */
    public function setAwardStatus($court_award_id, $status, $expectedRowVersion = null)
    {
        $where = 'court_award_id = ' . (int)$court_award_id . ' AND status != \'given\'';
        if ($expectedRowVersion !== null) {
            $where .= ' AND row_version = ' . (int)$expectedRowVersion;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'UPDATE ' . DB_PREFIX . 'court_award
                SET status = \'' . $this->esc($status) . '\',
                    row_version = row_version + 1
              WHERE ' . $where
        );
        $ok = $rs && $rs->Size() == 1;
        if ($ok && $status === 'cancelled') {
            $this->endRegaliaAccess([(int)$court_award_id]);
        }
        return $ok;
    }

    /**
     * Guarded soft-cancel (QW5): mark a row 'cancelled' unless it is already
     * 'given' (a committed grant's audit trace is never destroyed). This is the
     * lib home for the skip flow whose raw guard used to live in the controller.
     * Optional S5 optimistic lock via $expectedRowVersion. Returns true iff
     * exactly one row changed (0 == already granted / stale / gone).
     */
    public function skipAward($court_award_id, $expectedRowVersion = null)
    {
        $where = 'court_award_id = ' . (int)$court_award_id . ' AND status != \'given\'';
        if ($expectedRowVersion !== null) {
            $where .= ' AND row_version = ' . (int)$expectedRowVersion;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'UPDATE ' . DB_PREFIX . 'court_award
                SET status = \'cancelled\',
                    row_version = row_version + 1
              WHERE ' . $where
        );
        $ok = $rs && $rs->Size() == 1;
        if ($ok) {
            $this->endRegaliaAccess([(int)$court_award_id]);
        }
        return $ok;
    }

    /**
     * Field-only edit of a court award — never its status (QW4). The lifecycle
     * moves solely through stage/unstage/skip/set-status/commit, so a stale
     * field-save can no longer drag a row's status backward. S5 optimistic
     * lock: pass $expectedRowVersion to require the client's token still be
     * current. row_version is always bumped on a match, so a matched row always
     * reports one affected row: returns true iff exactly one row changed (0 ==
     * stale row_version / gone).
     *
     * PARTIAL by design (spec 0.6): only the keys present in $fields are
     * written. The previous six-positional-parameter version wrote all five
     * columns unconditionally, so any caller that did not send every field
     * silently erased internal notes, pass-to-local, and both maker credits.
     * $fields may contain any of: Notes, PublicComment, PublicCommentCleared,
     * PassToLocal, ScrollMakerId, RegaliaMakerId, Grantor (a resolveGrantor() choice;
     * '' = follow the court's grantor. Only a line not yet granted takes one).
     */
    public function updateAward($court_award_id, array $fields, $expectedRowVersion = null)
    {
        $court_award_id = (int)$court_award_id;
        if (!valid_id($court_award_id) || !$fields) {
            return false;
        }

        // Reject the whole write if any key is unrecognized rather than
        // silently dropping it. An all-unrecognized $fields already returned
        // false via the empty-$sets guard below; the MIXED case did not — a
        // typo'd key was dropped while its siblings saved, and the caller was
        // told the write succeeded. Nothing can reach that over HTTP today
        // (controller.CourtAjax whitelists these same keys), but partial
        // callers are coming and a silent drop is the wrong default for them.
        $known = [
            'Notes', 'PublicComment', 'PublicCommentCleared', 'PassToLocal',
            'ScrollMakerId', 'RegaliaMakerId', 'Grantor',
        ];
        if (array_diff(array_keys($fields), $known)) {
            return false;
        }

        $sets = [];
        if (array_key_exists('Notes', $fields)) {
            $sets[] = 'notes = \'' . $this->esc((string)$fields['Notes']) . '\'';
        }
        if (array_key_exists('PublicComment', $fields)) {
            if ($this->isHiddenRecCitation($court_award_id, (string)$fields['PublicComment'])) {
                return false;
            }
            $sets[] = 'public_comment = \'' . $this->esc((string)$fields['PublicComment']) . '\'';
        }
        if (array_key_exists('PublicCommentCleared', $fields)) {
            // The officer's explicit "publish nothing for this line" flag. Only an
            // explicitly cleared line suppresses the inherited recommendation
            // reason at commit; a line that merely happens to be blank still
            // inherits, exactly as it always has. A Monarchy Only rec's reason is
            // withheld by the commit-time re-read of the rec, not by this flag.
            $sets[] = 'public_comment_cleared = ' . ((int)$fields['PublicCommentCleared'] ? 1 : 0);
        }
        if (array_key_exists('PassToLocal', $fields)) {
            $sets[] = 'pass_to_local = ' . ((int)$fields['PassToLocal'] ? 1 : 0);
        }
        if (array_key_exists('ScrollMakerId', $fields)) {
            $sets[] = 'scroll_maker_id = ' . ((int)$fields['ScrollMakerId'] > 0 ? (int)$fields['ScrollMakerId'] : 'NULL');
        }
        if (array_key_exists('RegaliaMakerId', $fields)) {
            $sets[] = 'regalia_maker_id = ' . ((int)$fields['RegaliaMakerId'] > 0 ? (int)$fields['RegaliaMakerId'] : 'NULL');
        }

        if (array_key_exists('Grantor', $fields)) {
            $grantor = $this->resolveGrantor($this->getCourtAwardCourtId($court_award_id), $fields['Grantor']);
            if ($grantor === null) {
                return false;
            }
            $sets = array_merge($sets, $this->grantorSets($grantor));
        }

        if (!$sets) {
            return false;
        }

        $sets[] = 'row_version = row_version + 1';

        $where = 'court_award_id = ' . $court_award_id;
        if (array_key_exists('Grantor', $fields)) {
            // Past this point the line carries who actually gave it.
            $where .= ' AND status IN (\'planned\', \'announced\')';
        }
        if ($expectedRowVersion !== null) {
            $where .= ' AND row_version = ' . (int)$expectedRowVersion;
        }

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'UPDATE ' . DB_PREFIX . 'court_award SET ' . implode(', ', $sets) . ' WHERE ' . $where
        );

        return $rs && $rs->Size() == 1;
    }

    /**
     * One Court Planner award save: updateAwardWithMakerRule() plus, for a save
     * that sends RegaliaMakerId or $garments (the ticked pieces; null when not
     * sent), its regalia half. Both run in one transaction under a lock on the line
     * (Regalia::saveCourtLine), so measurement access is only ever granted for
     * the maker and recipient this save wrote. A grant that is refused or only
     * partly made never undoes the field edit.
     *
     * When the regalia half fails (a failed read, the regalia tables not
     * deployed yet) nothing of it is kept: the other fields are saved again on
     * their own and the maker and pieces stay as they were, so saving them
     * again later still reads as the change it is. Guessing "no previous maker"
     * would read as a change of maker and grant access; saving the maker
     * without its regalia step would leave a later save unable to tell that it
     * changed.
     *
     * Status 0 with the Fields written, and Tracking (the line's new statuses
     * and RowVersion) when the maker rule moved a status; a regalia save also
     * answers Access (as Regalia::saveCourtLine, or 'error' when its maker and pieces were not
     * saved), Error when there is something to say, Granted (the pieces given)
     * for a grant, and, unless 'error', PiecesAccess (Regalia::courtPieceAccess
     * for this line, left out if unreadable). Status 1 when nothing was
     * written, with Access 'error' and Error when that is because the maker
     * and pieces were all there was to save and they could not be.
     *
     * @param array<string, mixed> $fields as updateAward()
     * @param list<string>|null $garments
     * @return array{Status: int, Fields?: array<string, mixed>, Tracking?: array{ScrollStatus: int, RegaliaStatus: int, RowVersion: int}, Access?: string, Error?: string, Granted?: list<string>, PiecesAccess?: array<string, string>}
     */
    public function updateAwardWithRegalia($uid, $court_award_id, array $fields, ?array $garments, $expectedRowVersion = null): array
    {
        $uid            = (int)$uid;
        $court_award_id = (int)$court_award_id;

        $saved = fn (array $res, array $fields): array => ['Status' => 0, 'Fields' => $fields]
            + ($res['tracking'] !== null ? ['Tracking' => $res['tracking']] : []);

        if (!array_key_exists('RegaliaMakerId', $fields) && $garments === null) {
            $res = $this->updateAwardWithMakerRule($court_award_id, $fields, $expectedRowVersion);
            return $res['ok'] ? $saved($res, $fields) : ['Status' => 1];
        }

        $res = ['ok' => false, 'tracking' => null];

        try {
            $regalia = Regalia::saveCourtLine(
                $uid,
                $court_award_id,
                $garments,
                function () use ($court_award_id, $fields, $expectedRowVersion, &$res): bool {
                    $res = $this->updateAwardWithMakerRule($court_award_id, $fields, $expectedRowVersion);
                    return $res['ok'];
                }
            );
        } catch (Throwable $e) {
            error_log('Court: regalia save failed for line ' . $court_award_id . ' (' . get_class($e) . ')');
            $what = array_key_exists('RegaliaMakerId', $fields) ? 'regalia maker and pieces' : 'regalia pieces';
            unset($fields['RegaliaMakerId']);
            if (!$fields) {
                return ['Status' => 1, 'Access' => 'error', 'Error' => 'The ' . $what . ' could not be saved just now, so they were left as they were. Please choose them again and save.'];
            }
            // The rolled-back save's own rule result went with it.
            $res = $this->updateAwardWithMakerRule($court_award_id, $fields, $expectedRowVersion);
            if (!$res['ok']) {
                return ['Status' => 1];
            }
            return $saved($res, $fields) + [
                'Access' => 'error',
                'Error'  => 'The award was saved, but its ' . $what . ' could not be, so they were left as they were. Please choose them again and save.',
            ];
        }
        if ($regalia === null) {
            return ['Status' => 1];
        }

        $out = $saved($res, $fields) + $regalia;
        // What each ticked piece now gives the maker, as the planner shows it.
        try {
            $out['PiecesAccess'] = Regalia::courtPieceAccess($uid, [$court_award_id])[$court_award_id] ?? [];
        } catch (Throwable $e) {
            error_log('Court: regalia access unreadable for line ' . $court_award_id . ' (' . get_class($e) . ')');
        }
        return $out;
    }

    /**
     * updateAward() plus the maker rule: a maker assigned to a Pending item makes it
     * Assigned, a maker cleared from an Assigned item makes it Pending. Reads the
     * makers before the write so an assign or a clear can be told from a no-op.
     * Returns ['ok' => bool, 'tracking' => ?array]; tracking carries the line's new
     * statuses and RowVersion when the rule moved one, else null. ok is false when
     * the write itself failed (stale row_version included).
     *
     * @return array{ok: bool, tracking: ?array}
     */
    public function updateAwardWithMakerRule($court_award_id, array $fields, $expectedRowVersion = null)
    {
        $before = (array_key_exists('ScrollMakerId', $fields) || array_key_exists('RegaliaMakerId', $fields))
            ? $this->getCourtAwardMakers($court_award_id) : null;

        if (!$this->updateAward($court_award_id, $fields, $expectedRowVersion)) {
            return ['ok' => false, 'tracking' => null];
        }

        $tracking = null;
        if ($before !== null) {
            foreach (['scroll' => 'ScrollMakerId', 'regalia' => 'RegaliaMakerId'] as $type => $key) {
                if (!array_key_exists($key, $fields)) {
                    continue;
                }
                $moved = $this->applyMakerTrackingRule(
                    (int)$court_award_id,
                    $type,
                    $before[$key] > 0,
                    (int)$fields[$key] > 0
                );
                if ($moved !== null) {
                    $tracking = $moved;
                }
            }
        }
        return ['ok' => true, 'tracking' => $tracking];
    }

    /**
     * ['ScrollMakerId' => int, 'RegaliaMakerId' => int] for a court_award (0 = no
     * maker), or null if it does not exist. Read before a maker write so the maker
     * rule (applyMakerTrackingRule) can tell an assign or a clear from a no-op.
     */
    public function getCourtAwardMakers($courtAwardId): ?array
    {
        $this->db->Clear();
        $r = $this->db->DataSet('SELECT scroll_maker_id, regalia_maker_id FROM ' . DB_PREFIX . 'court_award
                            WHERE court_award_id = ' . (int)$courtAwardId . ' LIMIT 1');
        if (!$r || !$r->Next()) {
            return null;
        }
        return ['ScrollMakerId' => (int)$r->scroll_maker_id, 'RegaliaMakerId' => (int)$r->regalia_maker_id];
    }

    /**
     * The maker rule: assigning a maker to a Pending item makes it Assigned;
     * clearing the maker from an Assigned item makes it Pending. Every other
     * status is left alone, and a maker swapped for another does nothing.
     * updateAward() stays fields-only (QW4): this is its own guarded UPDATE, which
     * moves the status only if it is still the rule's source status and the maker
     * is still in the state the rule judged. Returns the line's ScrollStatus,
     * RegaliaStatus and RowVersion after a move, or null when nothing moved.
     */
    public function applyMakerTrackingRule(int $courtAwardId, string $type, bool $hadMaker, bool $hasMaker): ?array
    {
        if (!valid_id($courtAwardId) || $hadMaker === $hasMaker || !in_array($type, ['scroll', 'regalia'], true)) {
            return null;
        }
        $pending  = $type === 'scroll' ? self::SCROLL_PENDING : self::REGALIA_PENDING;
        $assigned = $type === 'scroll' ? self::SCROLL_ASSIGNED : self::REGALIA_ASSIGNED;
        [$from, $to] = $hasMaker ? [$pending, $assigned] : [$assigned, $pending];

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'UPDATE ' . DB_PREFIX . 'court_award
                SET ' . $type . '_status = ' . $to . ', row_version = row_version + 1
              WHERE court_award_id = ' . $courtAwardId . '
                AND ' . $type . '_status = ' . $from . '
                AND ' . $type . '_maker_id ' . ($hasMaker ? 'IS NOT NULL' : 'IS NULL')
        );
        if (!$rs || $rs->Size() != 1) {
            return null;
        }

        $this->db->Clear();
        $r = $this->db->DataSet('SELECT scroll_status, regalia_status, row_version FROM ' . DB_PREFIX . 'court_award
                            WHERE court_award_id = ' . $courtAwardId . ' LIMIT 1');
        if (!$r || !$r->Next()) {
            return null;
        }
        return [
            'ScrollStatus'  => (int)$r->scroll_status,
            'RegaliaStatus' => (int)$r->regalia_status,
            'RowVersion'    => (int)$r->row_version,
        ];
    }

    /**
     * Persist a new display order. $order is the running order top to bottom: an
     * integer is a court_award_id, a string 'n<id>' is a court_note_id. Awards and
     * notes share one sort_order number space, so each entry takes the next slot
     * whichever table it lives in. Only rows on $court_id are touched.
     *
     * INTERIM GATE: rows already committed to the permanent record ('given') are
     * excluded. Their order is the running order of a ceremony that has already
     * happened, and it is what the login-free public Court Report prints — a
     * resort after the fact silently rewrites history. The endpoint additionally
     * refuses a completed court outright (controller.CourtAjax::reorder_awards).
     * The intended follow-up is an explicit, AUDITED amend path (who/when stamped)
     * for correcting a finalized court, not reopening it for free-form edits.
     */
    public function reorderAwards($court_id, $order)
    {
        $court_id  = (int)$court_id;
        $cases     = '';
        $ids       = [];
        $noteCases = '';
        $noteIds   = [];
        $sort      = 10;
        foreach ($order as $entry) {
            $isNote = is_string($entry) && isset($entry[0]) && $entry[0] === 'n';
            $id     = (int)($isNote ? substr($entry, 1) : $entry);
            if ($id <= 0) {
                continue;
            }
            if ($isNote) {
                $noteCases .= ' WHEN ' . $id . ' THEN ' . $sort;
                $noteIds[]  = $id;
            } else {
                $cases .= ' WHEN ' . $id . ' THEN ' . $sort;
                $ids[]  = $id;
            }
            $sort += 10;
        }
        if (!empty($ids)) {
            $idCsv = implode(',', $ids);
            $this->db->Clear();
            $this->db->Execute(
                'UPDATE ' . DB_PREFIX . 'court_award
                    SET sort_order = CASE court_award_id' . $cases . ' END,
                        row_version = row_version + 1
                  WHERE court_id = ' . $court_id . '
                    AND court_award_id IN (' . $idCsv . ')
                    AND status <> \'given\''
            );
        }
        if (!empty($noteIds)) {
            $this->db->Clear();
            $this->db->Execute(
                'UPDATE ' . DB_PREFIX . 'court_note
                    SET sort_order = CASE court_note_id' . $noteCases . ' END,
                        row_version = row_version + 1
                  WHERE court_id = ' . $court_id . '
                    AND court_note_id IN (' . implode(',', $noteIds) . ')'
            );
        }
    }

    // -----------------------------------------------------------------------
    // Court notes — non-award line items on the running order ("autocrat
    // announcements", "officer changeover"). Stored in court_note, NOT
    // court_award: every court_award row is a candidate for the stage/finalize
    // pipeline that writes the permanent player-award record, so a note kept
    // there would be one missed filter away from being granted as an award.
    // court_note.sort_order shares one number space with court_award.sort_order.
    // -----------------------------------------------------------------------

    /**
     * The sort_order that puts a new line at the 'top' or 'bottom' of a court's
     * whole running order (awards and notes together). 10 on an empty court.
     *
     * Two queries, not a UNION: the award half is the one addAward has always
     * depended on, and it must keep answering on a database where court_note does
     * not exist yet — there the note half simply contributes nothing.
     */
    private function edgeSortOrder($court_id, $position)
    {
        $court_id = (int)$court_id;
        $lo = null;
        $hi = null;
        foreach (['court_award', 'court_note'] as $table) {
            $this->db->Clear();
            $rs = $this->db->DataSet(
                'SELECT MIN(sort_order) AS lo, MAX(sort_order) AS hi
                   FROM ' . DB_PREFIX . $table . ' WHERE court_id = ' . $court_id
            );
            if ($rs && $rs->Next() && $rs->hi !== null) {
                $lo = $lo === null ? (int)$rs->lo : min($lo, (int)$rs->lo);
                $hi = $hi === null ? (int)$rs->hi : max($hi, (int)$rs->hi);
            }
        }
        if ($hi === null) {
            return 10;
        }
        return $position === 'top' ? $lo - 10 : $hi + 10;
    }

    /**
     * Add a note at the 'top' or 'bottom' of a court's running order. Returns the
     * note payload, or false when the title is blank.
     */
    public function addNote($court_id, $title, $details, $position, $created_by, $people = [])
    {
        $court_id = (int)$court_id;
        $title    = mb_substr(trim((string)$title), 0, 150);
        $details  = trim((string)$details);
        if (!valid_id($court_id) || $title === '') {
            return false;
        }
        $sort = $this->edgeSortOrder($court_id, $position === 'top' ? 'top' : 'bottom');

        $this->db->Clear();
        $this->db->Execute(
            'INSERT INTO ' . DB_PREFIX . 'court_note (court_id, title, details, sort_order, created_by)
             VALUES (' . $court_id . ', \'' . $this->esc($title) . '\', \'' . $this->esc($details) . '\',
                     ' . $sort . ', ' . (int)$created_by . ')'
        );
        // Connection-scoped id (see addAward) — never a "highest id for this court".
        $this->db->Clear();
        $idr = $this->db->DataSet('SELECT LAST_INSERT_ID() AS court_note_id');
        $court_note_id = ($idr && $idr->Next()) ? (int)$idr->court_note_id : 0;
        if ($court_note_id <= 0) {
            return false;
        }
        $this->writeNotePeople($court_note_id, $people);

        return [
            'CourtNoteId' => $court_note_id,
            'Title'       => $title,
            'Details'     => $details,
            'SortOrder'   => $sort,
            'People'      => $this->notePeople([$court_note_id])[$court_note_id] ?? [],
        ];
    }

    /** The most people one note can name. A changeover is two; a list is a dozen. */
    public const NOTE_PEOPLE_MAX = 20;

    /**
     * Replace a note's associated people with $people (mundane ids, in the order
     * given). Ids that are not real players are dropped, as are repeats, and the list
     * is capped at NOTE_PEOPLE_MAX. Returns the ids actually stored.
     *
     * @param array<int|string> $people
     * @return list<int>
     */
    private function writeNotePeople(int $court_note_id, $people): array
    {
        $ids = [];
        foreach (is_array($people) ? $people : [] as $id) {
            $id = (int)$id;
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        $ids = array_slice($ids, 0, self::NOTE_PEOPLE_MAX);
        if ($ids) {
            $this->db->Clear();
            $rs = $this->db->DataSet('SELECT mundane_id FROM ' . DB_PREFIX . 'mundane
                                      WHERE mundane_id IN (' . implode(',', $ids) . ')');
            $real = [];
            if ($rs) {
                while ($rs->Next()) {
                    $real[(int)$rs->mundane_id] = true;
                }
            }
            $ids = array_values(array_filter($ids, fn ($id) => isset($real[$id])));
        }

        $this->db->Clear();
        $this->db->Execute('DELETE FROM ' . DB_PREFIX . 'court_note_person WHERE court_note_id = ' . $court_note_id);
        if ($ids) {
            $values = [];
            foreach ($ids as $i => $id) {
                $values[] = '(' . $court_note_id . ', ' . $id . ', ' . ($i + 1) . ')';
            }
            $this->db->Clear();
            $this->db->Execute('INSERT INTO ' . DB_PREFIX . 'court_note_person (court_note_id, mundane_id, sort_order)
                                VALUES ' . implode(', ', $values));
        }

        return $ids;
    }

    /**
     * Each note's associated people, in the order they were added:
     * [court_note_id => [[MundaneId, Persona, ParkAbbrev, IsLegend], ...]].
     *
     * @param list<int> $noteIds
     * @return array<int, list<array{MundaneId:int, Persona:string, ParkAbbrev:string, IsLegend:bool}>>
     */
    private function notePeople(array $noteIds): array
    {
        $noteIds = array_values(array_filter(array_map('intval', $noteIds)));
        if (!$noteIds) {
            return [];
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT np.court_note_id, np.mundane_id, m.persona, m.is_legend, p.abbreviation AS park_abbrev
               FROM ' . DB_PREFIX . 'court_note_person np
               JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = np.mundane_id
               LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id
              WHERE np.court_note_id IN (' . implode(',', $noteIds) . ')
              ORDER BY np.court_note_id, np.sort_order, np.mundane_id'
        );
        $out = [];
        if ($rs) {
            while ($rs->Next()) {
                $out[(int)$rs->court_note_id][] = [
                    'MundaneId'  => (int)$rs->mundane_id,
                    'Persona'    => (string)$rs->persona,
                    'ParkAbbrev' => (string)($rs->park_abbrev ?? ''),
                    'IsLegend'   => (int)$rs->is_legend === 1,
                ];
            }
        }

        return $out;
    }

    /** A court's notes in running order: [CourtNoteId, Title, Details, SortOrder, People]. */
    public function getCourtNotes($court_id)
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT court_note_id, title, details, sort_order
               FROM ' . DB_PREFIX . 'court_note
              WHERE court_id = ' . (int)$court_id . '
              ORDER BY sort_order, court_note_id'
        );
        $notes = [];
        if ($rs) {
            while ($rs->Next()) {
                $notes[] = [
                    'CourtNoteId' => (int)$rs->court_note_id,
                    'Title'       => $rs->title,
                    'Details'     => $rs->details ?? '',
                    'SortOrder'   => (int)$rs->sort_order,
                    'People'      => [],
                ];
            }
        }
        $people = $this->notePeople(array_column($notes, 'CourtNoteId'));
        foreach ($notes as &$note) {
            $note['People'] = $people[$note['CourtNoteId']] ?? [];
        }
        unset($note);
        return $notes;
    }

    /**
     * Rewrite a note's title, details and — when $people is an array — its associated
     * people. False when the title is blank or the note is gone. null leaves the people
     * as they are, for a caller that does not send them.
     */
    public function updateNote($court_note_id, $title, $details, $people = null)
    {
        $court_note_id = (int)$court_note_id;
        $title         = mb_substr(trim((string)$title), 0, 150);
        if (!valid_id($court_note_id) || $title === '') {
            return false;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'UPDATE ' . DB_PREFIX . 'court_note
                SET title = \'' . $this->esc($title) . '\',
                    details = \'' . $this->esc(trim((string)$details)) . '\',
                    row_version = row_version + 1
              WHERE court_note_id = ' . $court_note_id
        );
        $ok = $rs && $rs->Size() == 1;
        if ($ok && is_array($people)) {
            $this->writeNotePeople($court_note_id, $people);
        }
        return $ok;
    }

    public function removeNote($court_note_id)
    {
        $this->db->Clear();
        $this->db->Execute('DELETE FROM ' . DB_PREFIX . 'court_note
                       WHERE court_note_id = ' . (int)$court_note_id);
        $this->db->Clear();
        $this->db->Execute('DELETE FROM ' . DB_PREFIX . 'court_note_person
                       WHERE court_note_id = ' . (int)$court_note_id);
    }

    /** court_id that owns a note, or 0 if absent (for requireCourtAuth). */
    public function getCourtNoteCourtId($court_note_id)
    {
        $this->db->Clear();
        $r = $this->db->DataSet('SELECT court_id FROM ' . DB_PREFIX . 'court_note
                            WHERE court_note_id = ' . (int)$court_note_id . ' LIMIT 1');
        return ($r && $r->Next()) ? (int)$r->court_id : 0;
    }

    public function addArtisan($court_award_id, $mundane_id, $contribution)
    {
        $court_award_id = (int)$court_award_id;
        $mundane_id     = (int)$mundane_id;
        $this->db->Clear();
        $this->db->Execute(
            'INSERT INTO ' . DB_PREFIX . 'court_award_artisan
             (court_award_id, mundane_id, contribution)
             VALUES (' . $court_award_id . ', ' . $mundane_id . ',
                     \'' . $this->esc($contribution) . '\')'
        );
        // Connection-scoped id (see addAward) — a "highest id for this court_award"
        // re-query hands back another officer's artisan row under concurrent adds.
        $this->db->Clear();
        $idr = $this->db->DataSet('SELECT LAST_INSERT_ID() AS court_award_artisan_id');
        $artisan_id = ($idr && $idr->Next()) ? (int)$idr->court_award_artisan_id : 0;

        $this->db->Clear();
        $pr = $this->db->DataSet('SELECT persona, is_legend FROM ' . DB_PREFIX . 'mundane
                              WHERE mundane_id = ' . $mundane_id . ' LIMIT 1');
        $found   = $pr && $pr->Next();
        $persona = $found ? (string)$pr->persona : '';
        return [
            'CourtAwardArtisanId' => $artisan_id,
            'MundaneId'           => $mundane_id,
            'Persona'             => $persona,
            // The planner draws the Legend pill from this on a freshly added row, as it does on a reload.
            'IsLegend'            => $found && (int)$pr->is_legend === 1,
            'Contribution'        => $contribution,
        ];
    }

    /** court_id owning an artisan row, or null if the artisan does not exist. */
    public function getArtisanCourtId($artisan_id)
    {
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT ca.court_id
             FROM ' . DB_PREFIX . 'court_award_artisan caa
             LEFT JOIN ' . DB_PREFIX . 'court_award ca ON ca.court_award_id = caa.court_award_id
             WHERE caa.court_award_artisan_id = ' . (int)$artisan_id . ' LIMIT 1'
        );
        if (!$r || !$r->Next()) {
            return null;
        }
        return (int)$r->court_id;
    }

    /** Delete an artisan row. */
    public function removeArtisan($artisan_id)
    {
        $this->db->Clear();
        $this->db->Execute('DELETE FROM ' . DB_PREFIX . 'court_award_artisan
                       WHERE court_award_artisan_id = ' . (int)$artisan_id);
    }

    /** Full court_award + owning-court context needed to grant, or null. */
    public function getCourtAwardForGrant($court_award_id)
    {
        $this->db->Clear();
        $ca = $this->db->DataSet(
            'SELECT ca.court_award_id, ca.mundane_id, ca.kingdomaward_id, ca.rank,
                    ca.notes, ca.status,
                    c.court_date, c.kingdom_id AS c_kingdom_id, c.park_id AS c_park_id,
                    c.issued_by AS c_issued_by,
                    c.event_calendardetail_id, c.status AS court_status
             FROM ' . DB_PREFIX . 'court_award ca
             JOIN ' . DB_PREFIX . 'court c ON c.court_id = ca.court_id
             WHERE ca.court_award_id = ' . (int)$court_award_id . ' LIMIT 1'
        );
        if (!$ca || !$ca->Next()) {
            return null;
        }
        return [
            'CourtAwardId'          => (int)$ca->court_award_id,
            'MundaneId'             => (int)$ca->mundane_id,
            'KingdomAwardId'        => (int)$ca->kingdomaward_id,
            'Rank'                  => (int)$ca->rank,
            'Notes'                 => $ca->notes ?? '',
            'Status'                => $ca->status,
            'CourtDate'             => $ca->court_date,
            'KingdomId'             => (int)$ca->c_kingdom_id,
            'ParkId'                => (int)$ca->c_park_id,
            'IssuedBy'              => (string)$ca->c_issued_by,
            'IsKingdomCourt'        => self::isKingdomCourt($ca->c_park_id, $ca->c_issued_by),
            'EventCalendarDetailId' => (int)$ca->event_calendardetail_id,
            'CourtStatus'           => $ca->court_status,
        ];
    }

    /** Resolve an event_id from an event_calendardetail_id (0 if none). */
    public function getEventIdFromCalendarDetail($event_calendardetail_id)
    {
        $event_calendardetail_id = (int)$event_calendardetail_id;
        if ($event_calendardetail_id <= 0) {
            return 0;
        }
        $this->db->Clear();
        $ev = $this->db->DataSet(
            'SELECT event_id FROM ' . DB_PREFIX . 'event_calendardetail
             WHERE event_calendardetail_id = ' . $event_calendardetail_id . ' LIMIT 1'
        );
        return ($ev && $ev->Next()) ? (int)$ev->event_id : 0;
    }

    /** Release a claimed grant when the downstream award insert fails. */
    public function revertAwardStatus($court_award_id, $status)
    {
        $this->db->Clear();
        $this->db->Execute(
            'UPDATE ' . DB_PREFIX . 'court_award
                SET status = \'' . $this->esc($status) . '\', row_version = row_version + 1
              WHERE court_award_id = ' . (int)$court_award_id . ' AND status = \'given\''
        );
        if ($status === 'cancelled') {
            $this->endRegaliaAccess([(int)$court_award_id]);
        }
    }

    // -----------------------------------------------------------------------
    // Stage / finalize (spec 2026-07-11-court-planner-stage-finalize-design.md)
    //
    // Granting at court now *stages* a row (captures giver/reason/rank without
    // touching the permanent player record). A separate finalize step commits
    // every staged row via add_player_award and flips it to 'given'.
    // -----------------------------------------------------------------------

    /**
     * Stage a grant in a single atomic UPDATE: capture giver/citation/rank and
     * mark the row 'staged'. Guarded so a double-submit can't double-stage
     * (won't touch rows already given/cancelled/staged). Optional S5 optimistic
     * lock via $expectedRowVersion, mirroring skipAward/setAwardStatus, so two
     * officers granting the same award from two annotated printouts can't
     * clobber each other. row_version is always bumped on a match, so 0 rows
     * changed == guard hit / stale / gone. Returns true iff exactly one row
     * changed.
     */
    public function stageAward($court_award_id, $given_by_mundane_id, $public_comment, $rank, $expectedRowVersion = null)
    {
        if ($this->isHiddenRecCitation((int)$court_award_id, (string)$public_comment)) {
            return false;
        }
        // Recipients and artisans may be Legends; the one giving the award may not,
        // unless the court was held before today.
        if (Legend::isLegend((int)$given_by_mundane_id) && !$this->courtHeldBeforeToday($this->getCourtAwardCourtId($court_award_id))) {
            return false;
        }
        $where = 'court_award_id = ' . (int)$court_award_id . '
                AND status NOT IN (\'given\', \'cancelled\', \'staged\')';
        if ($expectedRowVersion !== null) {
            $where .= ' AND row_version = ' . (int)$expectedRowVersion;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'UPDATE ' . DB_PREFIX . 'court_award SET
                 status = \'staged\',
                 given_by_mundane_id = ' . (int)$given_by_mundane_id . ',
                 public_comment = \'' . $this->esc($public_comment) . '\',
                 rank = ' . (int)$rank . ',
                 row_version = row_version + 1
              WHERE ' . $where
        );
        return $rs && $rs->Size() == 1;
    }

    /**
     * Undo a stage: 'staged' -> 'planned'. No player-record trace to reverse.
     *
     * Also clears the giver the stage captured. Leaving it behind meant an undone
     * grant kept the giver the officer had just withdrawn, and any later route back
     * to 'staged' would let finalize commit that rejected giver to the permanent
     * record: commitStagedAward's backstop only refuses a row with NO giver, and
     * this row would still have one.
     *
     * The public citation is deliberately KEPT. It is not only the stage's capture:
     * it is the same column the officer fills in when adding or editing the line,
     * and blanking it here erased text typed long before the grant. A line with no
     * recommendation has nothing to fall back on, so a court that was bulk-recorded,
     * undone line by line and granted again was finalized with every hand-typed
     * citation gone. The citation stays visible and editable on the planned line,
     * and every publish path still gates it (effectiveCitation).
     *
     * S5 optimistic lock: pass $expectedRowVersion to require the client's token
     * still be current (mirrors stageAward/skipAward — same WHERE-clause guard,
     * same DataSet()+Size()==1 shape). Uses DataSet rather than Execute()
     * specifically so the affected-row count is observable: Execute() returns
     * void, which is how this method previously reported success unconditionally
     * even when its WHERE matched nothing (a concurrent skip had already moved
     * the row out of 'staged').
     */
    public function unstageAward($court_award_id, $expectedRowVersion = null)
    {
        $where = 'court_award_id = ' . (int)$court_award_id . ' AND status = \'staged\'';
        if ($expectedRowVersion !== null) {
            $where .= ' AND row_version = ' . (int)$expectedRowVersion;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'UPDATE ' . DB_PREFIX . 'court_award
                SET status = \'planned\',
                    given_by_mundane_id = 0,
                    row_version = row_version + 1
              WHERE ' . $where
        );
        return $rs && $rs->Size() == 1;
    }

    /**
     * All staged rows on a court with every field finalize needs to call
     * add_player_award, plus the owning court's context (park/kingdom/date/event).
     *
     * $caller_uid: RecReason is blanked on lines whose Monarchy Only rec the caller
     * may not see (see withholdHiddenRecs). The commit never publishes a hidden rec's
     * reason anyway; this keeps it out of the caller's hands too.
     */
    public function getStagedAwards($court_id, $caller_uid = 0)
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ca.court_award_id, ca.mundane_id, ca.kingdomaward_id, ca.rank,
                    ca.given_by_mundane_id, ca.public_comment, ca.notes,
                    ca.pass_to_local, ca.recommendations_id,
                    rec.reason AS rec_reason, IFNULL(rec.monarchy_only, 0) AS rec_monarchy_only,
                    c.park_id, c.kingdom_id, c.court_date, c.event_calendardetail_id
             FROM ' . DB_PREFIX . 'court_award ca
             JOIN ' . DB_PREFIX . 'court c ON c.court_id = ca.court_id
             LEFT JOIN ' . DB_PREFIX . 'recommendations rec ON rec.recommendations_id = ca.recommendations_id
             WHERE ca.court_id = ' . (int)$court_id . '
               AND ca.status = \'staged\'
             ORDER BY ca.sort_order, ca.court_award_id'
        );
        $rows = [];
        if ($rs) {
            while ($rs->Next()) {
                $rows[] = [
                    'CourtAwardId'          => (int)$rs->court_award_id,
                    'MundaneId'             => (int)$rs->mundane_id,
                    'KingdomAwardId'        => (int)$rs->kingdomaward_id,
                    'Rank'                  => (int)$rs->rank,
                    'GivenByMundaneId'      => $rs->given_by_mundane_id ? (int)$rs->given_by_mundane_id : 0,
                    'PublicComment'         => $rs->public_comment ?? '',
                    'Notes'                 => $rs->notes ?? '',
                    'RecReason'             => $rs->rec_reason ?? '',
                    'RecMonarchyOnly'       => (int)$rs->rec_monarchy_only !== 0,
                    'PassToLocal'           => (bool)(int)$rs->pass_to_local,
                    'RecommendationsId'     => $rs->recommendations_id ? (int)$rs->recommendations_id : 0,
                    'ParkId'                => (int)$rs->park_id,
                    'KingdomId'             => (int)$rs->kingdom_id,
                    'CourtDate'             => $rs->court_date,
                    'EventCalendarDetailId' => (int)$rs->event_calendardetail_id,
                ];
            }
        }
        return $this->withholdHiddenRecs($rows, (int)$caller_uid);
    }

    /**
     * Monarchy Only on a court line. A court line can carry a rec its court's
     * managers may not see: a kingdom officer may put a kingdom-level hide on a PARK
     * court, and a rec can be hidden after its line was staged. Such a caller keeps
     * RecMonarchyOnly (the planner shows the "Monarchy Only" notice) but gets no
     * RecReason and no RecByPersona. A caller who is the line's RECIPIENT gets
     * RecMonarchyOnly = false as well: they must not learn a hidden rec backs it.
     * Visibility is RecommendationVisibility's rule, for the caller (the session user threaded from the controller); 0 sees none.
     */
    private function withholdHiddenRecs(array $rows, int $caller_uid): array
    {
        $vis  = Ork3::$Lib->recommendationvisibility;
        $seen = [];
        foreach ($rows as $i => $row) {
            $rid = (int)($row['RecommendationsId'] ?? 0);
            if (empty($row['RecMonarchyOnly']) || $rid <= 0) {
                continue;
            }
            // A stored citation that IS the hidden reason (saved while the rec was
            // public) is never published, so it is not handed to anyone as the line's
            // citation: the Grant modal would pre-fill it and Save would re-post it,
            // and the server refuses that text — a line nobody could save. Presented
            // empty, the next save clears it. (Commit withholds it independently.)
            $rows[$i]['PublicComment'] = self::publishable_citation(
                (string)($row['PublicComment'] ?? ''),
                (string)($row['RecReason'] ?? ''),
                true
            );
            // A court manager who is this line's RECIPIENT must not learn a hidden rec
            // backs their own line at all: no notice, no reason, no recommender, and no
            // rec id (the "from a recommendation" marker and pass-to-local control key on
            // it). Nothing is left to inherit, so this cannot leak a citation either;
            // commit and pass-to-local read the rec id from the database.
            if ($caller_uid > 0 && $caller_uid === (int)($row['MundaneId'] ?? 0)) {
                $rows[$i]['RecMonarchyOnly'] = false;
                $rows[$i]['RecReason']       = '';
                if (array_key_exists('RecByPersona', $row)) {
                    $rows[$i]['RecByPersona'] = null;
                }
                // getCourtAwards rows say "no rec" as null + IsWalkOn; getStagedAwards as 0.
                if (array_key_exists('IsWalkOn', $row)) {
                    $rows[$i]['RecommendationsId'] = null;
                    $rows[$i]['IsWalkOn']          = true;
                } else {
                    $rows[$i]['RecommendationsId'] = 0;
                }
                continue;
            }
            if (!isset($seen[$rid])) {
                $seen[$rid] = $vis->canSeeRecId($caller_uid, $rid);
            }
            if (!$seen[$rid]) {
                $rows[$i]['RecReason'] = '';
                if (array_key_exists('RecByPersona', $row)) {
                    $rows[$i]['RecByPersona'] = null;
                }
            }
        }
        return $rows;
    }

    /**
     * Atomic finalize claim: flip 'staged' -> 'given' only if still 'staged'.
     * Returns true iff this caller won the transition (exactly one row changed),
     * so two concurrent finalizes can't both commit the same row (double-grant).
     */
    public function claimStagedForGrant($court_award_id)
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'UPDATE ' . DB_PREFIX . 'court_award
                SET status = \'given\', row_version = row_version + 1
              WHERE court_award_id = ' . (int)$court_award_id . '
                AND status = \'staged\''
        );
        return $rs && $rs->Size() == 1;
    }

    /**
     * Link the created player-record award id back onto a finalized court row.
     *
     * Also the commit stamp for the line, folded into the one UPDATE the commit
     * already had to make:
     *   - clears last_finalize_error, so a failure recorded by an earlier attempt
     *     does not outlive the attempt that succeeded;
     *   - freezes the RESOLVED citation into public_comment when the line had none
     *     of its own. commitStagedAward publishes `public_comment ?: rec.reason`,
     *     so an INHERITED citation reached ork_awards.note while ca.public_comment
     *     stayed empty — and the public Court Report, which reads ca.public_comment
     *     with no recommendations join, printed "—" for exactly those rows. Three
     *     surfaces, three answers to "what was the citation?". Writing back what
     *     was actually published makes the court line the single source of truth.
     *     Never rewrites text an officer typed.
     */
    public function setAwardId($court_award_id, $award_id, $resolved_citation = null, $replace_citation = false)
    {
        $sets = 'award_id = ' . (int)$award_id . ',
                 last_finalize_error = NULL,
                 row_version = row_version + 1';
        if ($replace_citation) {
            // The stored citation was withheld at commit (a hidden rec's reason):
            // overwrite it with what was actually published.
            $sets .= ', public_comment = \'' . $this->esc((string)$resolved_citation) . '\'';
        } elseif (is_string($resolved_citation) && $resolved_citation !== '') {
            $sets .= ', public_comment = CASE
                           WHEN public_comment IS NULL OR public_comment = \'\'
                           THEN \'' . $this->esc($resolved_citation) . '\'
                           ELSE public_comment END';
        }
        $this->db->Clear();
        $this->db->Execute(
            'UPDATE ' . DB_PREFIX . 'court_award
                SET ' . $sets . '
              WHERE court_award_id = ' . (int)$court_award_id
        );
    }

    /**
     * All grant fields for ONE court_award (owning court context included), with
     * NO status filter — commitStagedAward needs them AFTER it has claimed the
     * row 'given'. Mirrors the per-row shape of getStagedAwards(). Null if absent.
     */
    public function getAwardForCommit($court_award_id)
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ca.court_award_id, ca.mundane_id, ca.kingdomaward_id, ca.rank,
                    ca.given_by_mundane_id, ca.public_comment, ca.public_comment_cleared,
                    ca.notes, ca.pass_to_local, ca.recommendations_id,
                    rec.reason AS rec_reason, IFNULL(rec.monarchy_only, 0) AS rec_monarchy_only,
                    c.park_id, c.kingdom_id, c.court_date, c.event_calendardetail_id
             FROM ' . DB_PREFIX . 'court_award ca
             JOIN ' . DB_PREFIX . 'court c ON c.court_id = ca.court_id
             LEFT JOIN ' . DB_PREFIX . 'recommendations rec ON rec.recommendations_id = ca.recommendations_id
             WHERE ca.court_award_id = ' . (int)$court_award_id . ' LIMIT 1'
        );
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return [
            'CourtAwardId'          => (int)$rs->court_award_id,
            'MundaneId'             => (int)$rs->mundane_id,
            'KingdomAwardId'        => (int)$rs->kingdomaward_id,
            'Rank'                  => (int)$rs->rank,
            'GivenByMundaneId'      => $rs->given_by_mundane_id ? (int)$rs->given_by_mundane_id : 0,
            'PublicComment'         => $rs->public_comment ?? '',
            'PublicCommentCleared'  => (bool)(int)$rs->public_comment_cleared,
            'Notes'                 => $rs->notes ?? '',
            'RecReason'             => $rs->rec_reason ?? '',
            'RecMonarchyOnly'       => (int)$rs->rec_monarchy_only !== 0,
            'PassToLocal'           => (bool)(int)$rs->pass_to_local,
            'RecommendationsId'     => $rs->recommendations_id ? (int)$rs->recommendations_id : 0,
            'ParkId'                => (int)$rs->park_id,
            'KingdomId'             => (int)$rs->kingdom_id,
            'CourtDate'             => $rs->court_date,
            'EventCalendarDetailId' => (int)$rs->event_calendardetail_id,
        ];
    }

    /**
     * The only fields that can still change while a line sits 'staged'.
     *
     * A single primary-key lookup with no joins. finalize already bulk-loaded
     * every other field via getStagedAwards, and those are immutable in 'staged':
     * rank and given_by move only through stageAward (which refuses a staged row),
     * unstageAward and bulkStagePlanned (both of which take the row OUT of
     * 'staged', so the atomic claim would have lost). Only notes, public_comment
     * and its explicit public_comment_cleared marker are writable in place, by
     * updateAward — so those are what a commit must re-read rather than trust from
     * the batch. Returns null if the row vanished.
     */
    public function getAwardCommitFields($court_award_id)
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ca.rank, ca.given_by_mundane_id, ca.public_comment, ca.public_comment_cleared, ca.notes,
                    ca.recommendations_id, rec.reason AS rec_reason,
                    IFNULL(rec.monarchy_only, 0) AS rec_monarchy_only
               FROM ' . DB_PREFIX . 'court_award ca
               LEFT JOIN ' . DB_PREFIX . 'recommendations rec ON rec.recommendations_id = ca.recommendations_id
              WHERE ca.court_award_id = ' . (int)$court_award_id . ' LIMIT 1'
        );
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return [
            'Rank'             => (int)$rs->rank,
            'GivenByMundaneId' => $rs->given_by_mundane_id ? (int)$rs->given_by_mundane_id : 0,
            'PublicComment'    => $rs->public_comment ?? '',
            'PublicCommentCleared' => (bool)(int)$rs->public_comment_cleared,
            'Notes'            => $rs->notes ?? '',
            // The rec can be hidden after its line was staged; the commit must see
            // its CURRENT state, not the batch's — and its real reason and id, not
            // the caller-filtered copies getStagedAwards hands a court manager.
            'RecMonarchyOnly'  => (int)$rs->rec_monarchy_only !== 0,
            'RecReason'        => $rs->rec_reason ?? '',
            'RecommendationsId' => $rs->recommendations_id ? (int)$rs->recommendations_id : 0,
        ];
    }

    /**
     * Persist (or clear) the reason a finalize attempt failed for one line.
     *
     * finalize_court's only record of a failed commit used to be the JSON in a
     * one-time toast: if the tab crashed or the officer skimmed the modal, nothing
     * on the server distinguished "AddAward refused because X" from "same-run
     * duplicate" afterwards. Deliberately does NOT bump row_version — this is an
     * out-of-band diagnostic, not a change to the line the officers are editing,
     * and bumping would invalidate every open client's optimistic-lock token.
     */
    public function setLastFinalizeError($court_award_id, $error)
    {
        $error = trim((string)$error);
        $this->db->Clear();
        $this->db->Execute(
            'UPDATE ' . DB_PREFIX . 'court_award
                SET last_finalize_error = ' . ($error === '' ? 'NULL' : '\'' . $this->esc(mb_substr($error, 0, 1000)) . '\'') . '
              WHERE court_award_id = ' . (int)$court_award_id
        );
    }

    /**
     * S1 single idempotent commit path for ONE staged court line. This is the one
     * place a court row is committed to the permanent player record.
     *
     * Flow (all here, so the controller loop just calls this per row):
     *   1. Atomic claim 'staged' -> 'given' (claimStagedForGrant, Size()==1). The
     *      COURT-LINE identity IS the idempotency key: a line commits at most
     *      once. A double-click / concurrent finalize sees 0 rows and no-ops
     *      (returns ['status' => 'noop']) — SAFE TO CALL TWICE.
     *   2. Load the row's grant fields (row is no longer 'staged', so no filter).
     *   3. Throw-safe player-record write: Ork3::$Lib->player->AddAward is wrapped
     *      in try/catch (\Throwable). A thrown error OR a returned non-zero Status
     *      reverts the claim ('given' -> 'staged') so the row stays re-runnable and
     *      never ends 'given' with award_id IS NULL (QW3).
     *   4. On success, link award_id from the RETURNED insert id (AddAward now
     *      surfaces 'AwardId') — no date heuristic.
     *
     * $ctx must carry the acting user's 'Token' (AddAward records by_whom_id), and
     * may carry two optional finalize-loop optimizations:
     *   'Row'     the row getStagedAwards already returned for this line. Supplied,
     *             step (2) re-reads only the fields that can still change while a
     *             line is 'staged' (see getAwardCommitFields) instead of repeating
     *             getAwardForCommit's two-join fetch of data the caller has in hand.
     *   'EventId' the court's resolved event id. The event is a property of the
     *             COURT, so finalize resolved the identical value once per row.
     *
     * Both are pure optimizations: omit them and the original single-row path runs.
     *
     * Returns one of:
     *   ['status' => 'ok',    'award_id' => int, 'row' => array]  committed now
     *   ['status' => 'noop']                                       already resolved
     *   ['status' => 'duplicate', 'court_award_id' => int, 'row' => array]
     *        the permanent ledger already carries this honor — line cancelled,
     *        nothing written (see ledgerAlreadyHasHonor)
     *   ['status' => 'error', 'error' => string, 'court_award_id' => int]
     */
    public function commitStagedAward($court_award_id, $ctx)
    {
        $court_award_id = (int)$court_award_id;

        // (1) Idempotency key: claim the line. Loser (already given/cancelled/not
        // staged) no-ops.
        if (!$this->claimStagedForGrant($court_award_id)) {
            return ['status' => 'noop', 'court_award_id' => $court_award_id];
        }

        // (2) Load grant fields (row is 'given' now — fetch without status filter).
        // With a pre-loaded row in hand, only the mutable capture fields are
        // re-read; everything else came from the caller's own bulk query.
        $preloaded = (isset($ctx['Row']) && is_array($ctx['Row'])
            && (int)($ctx['Row']['CourtAwardId'] ?? 0) === $court_award_id)
            ? $ctx['Row'] : null;

        if ($preloaded !== null) {
            $fresh = $this->getAwardCommitFields($court_award_id);
            $row   = $fresh === null ? null : array_merge($preloaded, $fresh);
        } else {
            $row = $this->getAwardForCommit($court_award_id);
        }

        if (!$row) {
            $this->revertAwardStatus($court_award_id, 'staged');
            $this->setLastFinalizeError($court_award_id, 'Award row vanished during commit.');
            return [
                'status'         => 'error',
                'court_award_id' => $court_award_id,
                'error'          => 'Award row vanished during commit.',
            ];
        }

        // Giver backstop: never commit a row with no recorded giver.
        if ($row['GivenByMundaneId'] <= 0) {
            $err = 'No giver recorded — re-grant this award and choose who conferred it.';
            $this->revertAwardStatus($court_award_id, 'staged');
            $this->setLastFinalizeError($court_award_id, $err);
            return [
                'status'         => 'error',
                'court_award_id' => $court_award_id,
                'error'          => $err,
            ];
        }

        // Permanent-ledger duplicate guard. Every other guard on this path is
        // per-REQUEST (finalize's $committedClusters) or per-COURT (addAward's probe
        // is scoped WHERE court_id = ...), and claimStagedForGrant only guarantees
        // one LINE commits once — not that one HONOR is granted once. A retried
        // finalize with a freshly staged walk-on, or the same honor staged on two
        // courts, therefore reached AddAward (which has no duplicate guard and saves
        // unconditionally) twice. Check ork_awards itself immediately before the
        // write, and resolve the line without granting when it is already there.
        // Computed here rather than below because the guard must test exactly the
        // date AddAward is about to write — that identity is what makes a retried
        // finalize match by construction.
        // validDate(), not `?:` — '0000-00-00' is what a malformed court date
        // becomes under this codebase's non-strict sql_mode, and it is TRUTHY, so
        // the old fallback wrote it onto the permanent record as the awarded date
        // (and printed it as "December 31, 1969" on the public report). Anything
        // that is not a real calendar date falls back to today, as an undated
        // court always has.
        $date = $this->validDate((string)$row['CourtDate']) ?? date('Y-m-d');
        if ($this->ledgerAlreadyHasHonor($row['MundaneId'], $row['KingdomAwardId'], $row['Rank'], $date)) {
            // Cancel rather than revert to 'staged': a staged line would simply
            // re-attempt (and re-skip) on every later finalize. Same terminal state
            // the same-run duplicate path uses.
            $this->revertAwardStatus($court_award_id, 'cancelled');
            return [
                'status'         => 'duplicate',
                'court_award_id' => $court_award_id,
                'row'            => $row,
            ];
        }

        // The event is a property of the COURT, so a finalize loop resolves the
        // identical id for every line; honor a caller that already did the lookup.
        $event_id = isset($ctx['EventId'])
            ? (int)$ctx['EventId']
            : $this->getEventIdFromCalendarDetail($row['EventCalendarDetailId']);
        // Public citation precedence, per spec 6.1: the officer's public comment,
        // else the originating recommendation's reason, else nothing. `Notes` is the
        // INTERNAL officer note ("hold until the drama settles", "Regent objects") —
        // it is never a citation. ork_awards.note renders on the recipient's public
        // profile to every visitor, and post-finalize undo is out of scope, so a
        // leak here is permanent and hand-editable only by an award admin.
        //
        // ...unless the officer EXPLICITLY cleared the citation. The editor's
        // "(Clear)" action promises that nothing of the recommendation's wording
        // will be published for this award; without an explicit flag an emptied
        // box is indistinguishable from a never-touched one, so the fallback fired
        // anyway and published the confidential (often anonymous) recommender's
        // reason to a permanent, un-undoable record. public_comment_cleared
        // carries that intent; a line nobody cleared inherits exactly as before.
        //
        // A Monarchy Only rec's reason is never inherited, whatever the line's flag
        // says: the rec may have been hidden after its line was staged (the flag was
        // set only at add time), and RecMonarchyOnly is re-read at commit.
        //
        // ...and never as a TYPED citation either. A line staged (or saved) while
        // its rec was public can carry the reason verbatim in public_comment — Grant
        // modal pre-fill, Record view "Given", "(Start from Rec)" + Save, then Bulk
        // Record Grants — and the rec can be hidden before finalize. The commit
        // re-reads both, publishes nothing in that case, and setAwardId blanks the
        // stored citation so the public Court Report agrees.
        //
        // Both rules live in effectiveCitation(), which Scrollery's court print run
        // also uses, so a scroll printed before court carries the citation this
        // commit will publish.
        $note = self::effectiveCitation(
            (string)$row['PublicComment'],
            !empty($row['PublicCommentCleared']),
            (string)($row['RecReason'] ?? ''),
            !empty($row['RecMonarchyOnly'])
        );
        // Withheld = the gate blanked a typed citation. Only a non-empty typed
        // comment can be gated: an inherited reason is inherited only when the rec
        // is NOT Monarchy Only, and the gate fires only when it is.
        $withheld = (string)$row['PublicComment'] !== '' && $note !== (string)$row['PublicComment'];

        // (3) Throw-safe player-record write. add_player_award returns the FLAT
        // shape: Status (int, 0=success), Error, Detail (+ our new AwardId).
        try {
            $r = Ork3::$Lib->player->AddAward([
                'Token'          => $ctx['Token'] ?? '',
                'RecipientId'    => $row['MundaneId'],
                'KingdomAwardId' => $row['KingdomAwardId'],
                'AwardId'        => 0,
                'Rank'           => $row['Rank'],
                'Date'           => $date,
                'GivenById'      => $row['GivenByMundaneId'],
                'CustomName'     => '',
                'Note'           => $note,
                'ParkId'         => $row['ParkId'],
                'KingdomId'      => $row['KingdomId'],
                'EventId'        => $event_id,
            ]);
        } catch (\Throwable $e) {
            // Revert the claim so finalize stays re-runnable; no orphaned 'given'.
            $err = 'Grant failed: ' . $e->getMessage();
            $this->revertAwardStatus($court_award_id, 'staged');
            $this->setLastFinalizeError($court_award_id, $err);
            return [
                'status'         => 'error',
                'court_award_id' => $court_award_id,
                'error'          => $err,
            ];
        }

        if ((int)($r['Status'] ?? 1) !== 0) {
            $err = ($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? '');
            $this->revertAwardStatus($court_award_id, 'staged');
            $this->setLastFinalizeError($court_award_id, $err);
            return [
                'status'         => 'error',
                'court_award_id' => $court_award_id,
                'error'          => $err,
            ];
        }

        // (4) Link the freshly-created ork_awards row via its RETURNED id.
        $award_id = (int)($r['AwardId'] ?? 0);
        // Freezes the citation that was actually published and clears any failure
        // recorded by an earlier attempt at this line, in the same statement.
        $this->setAwardId($court_award_id, $award_id, $note, $withheld);
        $row['PublicComment'] = $note;

        // Close the line's OWN recommendation now, in the domain. The caller's
        // token-authorized cluster resolve cannot: it answers "not found" for a
        // Monarchy Only rec the finalizing officer may not see (a kingdom-level
        // hide on a park court), which left the granted rec live to be granted
        // again. The court line authorizes acting on its own rec. Best-effort, like
        // the cluster resolve: a failure here never undoes the committed grant.
        if (!empty($row['RecommendationsId'])) {
            try {
                Ork3::$Lib->player->resolve_court_line_recommendation(
                    (int)$row['RecommendationsId'],
                    (int)$row['MundaneId'],
                    (int)Ork3::$Lib->authorization->IsAuthorized($ctx['Token'] ?? ''),
                    $award_id
                );
            } catch (\Throwable $e) { /* best-effort */
            }
        }

        return [
            'status'   => 'ok',
            'award_id' => $award_id,
            'row'      => $row,
        ];
    }

    /**
     * True when the permanent record already carries this honor for this player.
     *
     * Match: same recipient, same kingdomaward, the EXACT same rank, not revoked.
     *
     * EXACT EQUALITY, NOT `rank >=` — do not "tighten" this back. `>=` is the right
     * reading for SUGGESTING ungranted awards (getUngrantedFromLastCourt), where a
     * held rank 5 does cover rank 3. It is wrong as a duplicate guard, because
     * recording a LOWER rank after a higher one is a routine officer pattern, not a
     * duplicate: officers backfill ladder history all the time (measured on the
     * prod-derived DB: 11,370 ork_awards rows since 2022 on is_ladder awards are a
     * same-or-lower rank recorded after a higher one for the same player +
     * kingdomaward). With `>=` this guard would silently CANCEL such a line —
     * refusing to record an honor an officer announced at court, a worse failure
     * than the duplicate it exists to prevent. It also made the guard depend on
     * commit order: getStagedAwards orders by ca.sort_order, and real courts carry
     * a rank 4 line sorted ahead of a rank 3 line for the same player+award.
     *
     * Equality alone is still NOT a duplicate predicate, because it is time-blind:
     * the same honor at the same rank is legitimately re-earned years apart. On the
     * prod-derived DB, exact-rank repeats since 2022 on the awards this guard covers
     * break down as 1,123 same-day, 382 within a month, 1,044 within a year and
     * 1,584 MORE THAN A YEAR apart — e.g. Order of the Warrior rank 6 re-earned in
     * 2026 after 2004. Equality alone would refuse all of those.
     *
     * So the guard is scoped to the COURT DATE: a duplicate is the same honor, at
     * the same rank, on the same day — one ceremony recorded twice. The date passed
     * in is the exact value AddAward is about to write, so (a) a retried finalize
     * matches by construction, and (b) the same honor staged on two courts is caught
     * whenever they share a date. When the dates differ, the second grant is
     * indistinguishable from a legitimate re-earning, and cancelling it would be
     * refusing to record an honor an officer announced — so it is allowed through,
     * and the in-run $committedClusters guard in finalize_court still catches true
     * same-run siblings.
     *
     * Rank is normalized identically on both sides (absent/NULL and 0 compare
     * equal), so a rank-0 line is only blocked by another rank-0 row.
     *
     * Scope: awards not ordinarily held twice on one day. NOTE this is narrower than
     * "held once": repeatable tournament titles (Weaponmaster, Squire, Man-at-Arms,
     * Custom Title) carry is_title = 1 and ARE re-earned — which is precisely why
     * the date predicate above, not the flag test below, is what keeps them working.
     * A CUSTOM award (class.Report.php's
     * isCustom: base award is_ladder = 0 AND is_title = 0) is legitimately
     * repeatable and must never be blocked. The per-kingdom flags are read
     * alongside the base award's because a kingdom's own override is authoritative
     * for that kingdom; an award flagged either way is non-repeatable, and only a
     * row that is custom by BOTH readings is treated as repeatable.
     *
     * ka.is_ladder is now part of that test. It was previously left out because
     * the column existed in dev/prod but not in the ork_test schema, and a missing
     * column fails the whole probe open — so a kingdom that flagged a base CUSTOM
     * award as its own ladder award was not covered, and those honors could be
     * granted twice at the same rank (26 kingdomawards were in that state on the
     * dev DB). db-migrations/2026-09-09-court-planner-review-fixes.sql adds the
     * column to the test schema, so the code can read it honestly everywhere.
     */
    private function ledgerAlreadyHasHonor($mundane_id, $kingdomaward_id, $rank, $award_date)
    {
        $mundane_id      = (int)$mundane_id;
        $kingdomaward_id = (int)$kingdomaward_id;
        $rank            = (int)$rank;
        $award_date      = trim((string)$award_date);
        if ($mundane_id <= 0 || $kingdomaward_id <= 0 || !$this->validDate($award_date)) {
            return false;
        }

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT 1 AS dup
             FROM ' . DB_PREFIX . 'kingdomaward ka
             LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id
             WHERE ka.kingdomaward_id = ' . $kingdomaward_id . '
               AND (' . self::sqlEffectiveIsLadder() . ' = 1
                    OR ' . self::SQL_EFFECTIVE_IS_TITLE . ' = 1)
               AND EXISTS (
                   SELECT 1 FROM ' . DB_PREFIX . 'awards oa
                    WHERE oa.mundane_id = ' . $mundane_id . '
                      AND oa.kingdomaward_id = ' . $kingdomaward_id . '
                      AND COALESCE(oa.rank, 0) = ' . $rank . '
                      AND oa.date = \'' . $this->esc($award_date) . '\'
                      AND (oa.revoked = 0 OR oa.revoked IS NULL)
               )
             LIMIT 1'
        );
        return (bool)($rs && $rs->Next());
    }

    /**
     * S1 server-side cross-path reconcile. When the Recs-Manager grantaward path
     * writes an ork_awards row directly, call this so any court line still OPEN
     * for that recommendation ('planned'/'announced'/'staged') is marked 'given'
     * and linked to that awards row in the SAME request — a later finalize then
     * sees it already committed and cannot re-grant. Client-side data-courts is no
     * longer trusted for correctness.
     *
     * Guarded UPDATE (only open rows). Matches on the exact recommendations_id
     * AND, as defense-in-depth, on the cluster key (mundane_id + kingdomaward_id
     * + rank) when the caller supplies it — so a court line created under a
     * sibling/older cluster-representative rec id, or an ad-hoc line for the same
     * person+award+rank, is still reconciled and cannot be re-granted at finalize.
     * This mirrors the cluster-wide resolve the finalize path already performs.
     *
     * $court_action carries the officer's choice from the Recs-Manager grant modal
     * and decides the terminal status of the reconciled lines:
     *   'leave'  -> 'given'     (the award is announced at that court)
     *   'remove' -> 'cancelled' (granted outside court; drop it from the running
     *                            order, but soft-cancel — never hard-DELETE, so the
     *                            audit trace of the planned line survives)
     * Either way the awards row and giver are linked for provenance, and the line
     * leaves the open set so finalize cannot re-grant it.
     *
     * SCOPE. recommendations_id is a global primary key and the cluster key matches
     * across every court in the database, so the match alone names rows this officer
     * may have no authority over — and rows on courts that are already history. Two
     * guards, both required:
     *   - `c.status <> 'complete'`. A finalized court's line is the public record of a
     *     ceremony that already happened. Finalize's "Leave As-Is and Close" path
     *     legitimately leaves 'planned' lines behind on a completed court, so without
     *     this a grant months later would flip one to 'given', stamp it with today's
     *     award id and giver, and publish an honor on the Court Report that was never
     *     read from the throne. Those reports are served without a login.
     *   - canManage($actor_uid, ...) re-derived per candidate row from ITS OWN court's
     *     kingdom/park. Nothing else in the grantaward request path authorizes against
     *     the court_award rows being mutated.
     * Candidates are therefore selected, filtered, and only then updated by explicit
     * id. An $actor_uid of 0 authorizes nothing and reconciles nothing.
     *
     * Returns the number of court lines reconciled.
     */
    public function reconcileGrantForRecommendation($recommendations_id, $awards_id, $given_by_mundane_id, $rank = null, $mundane_id = 0, $kingdomaward_id = 0, $court_action = 'leave', $actor_uid = 0)
    {
        $recommendations_id = (int)$recommendations_id;
        $mundane_id         = (int)$mundane_id;
        $kingdomaward_id    = (int)$kingdomaward_id;
        $rank               = ($rank === null) ? null : (int)$rank;

        // Build the match: exact rec id OR the cluster key. At least one must be usable.
        $matches = [];
        if ($recommendations_id > 0) {
            $matches[] = 'ca.recommendations_id = ' . $recommendations_id;
        }
        if ($mundane_id > 0 && $kingdomaward_id > 0) {
            // Qualified: the candidate query joins recommendations, which shares
            // these column names.
            $clusterMatch = 'ca.mundane_id = ' . $mundane_id . ' AND ca.kingdomaward_id = ' . $kingdomaward_id;
            if ($rank !== null) {
                $clusterMatch .= ' AND ca.rank = ' . $rank;
            }
            $matches[] = '(' . $clusterMatch . ')';
        }
        if (!$matches) {
            return 0;
        }

        $actor_uid = (int)$actor_uid;
        if ($actor_uid <= 0) {
            return 0;
        }

        // Candidates: open lines matching the honor, on a court that is not already
        // finalized history.
        $this->db->Clear();
        $cand = $this->db->DataSet(
            'SELECT ca.court_award_id, c.kingdom_id, c.park_id, ca.public_comment,
                    rec.reason AS rec_reason, IFNULL(rec.monarchy_only, 0) AS rec_monarchy_only
               FROM ' . DB_PREFIX . 'court_award ca
               JOIN ' . DB_PREFIX . 'court c ON c.court_id = ca.court_id
               LEFT JOIN ' . DB_PREFIX . 'recommendations rec ON rec.recommendations_id = ca.recommendations_id
              WHERE (' . implode(' OR ', $matches) . ')
                AND ca.status IN (\'planned\', \'announced\', \'staged\')
                AND c.status <> \'complete\''
        );
        $ids   = [];
        $blank = [];
        if ($cand) {
            $authCache = [];
            while ($cand->Next()) {
                $kid = (int)$cand->kingdom_id;
                $pid = (int)$cand->park_id;
                $key = $kid . ':' . $pid;
                if (!array_key_exists($key, $authCache)) {
                    $authCache[$key] = $this->canManage($actor_uid, $kid, $pid);
                }
                if ($authCache[$key]) {
                    $ids[] = (int)$cand->court_award_id;
                    // A 'given' line's citation is what the public Court Report
                    // prints: a hidden rec's reason saved while it was public is blanked.
                    $pc = (string)($cand->public_comment ?? '');
                    if (self::publishable_citation($pc, (string)($cand->rec_reason ?? ''), (int)$cand->rec_monarchy_only !== 0) !== $pc) {
                        $blank[] = (int)$cand->court_award_id;
                    }
                }
            }
        }
        if (!$ids) {
            return 0;
        }

        $award_id = (int)$awards_id;
        $giver    = (int)$given_by_mundane_id;

        $terminal = ($court_action === 'remove') ? 'cancelled' : 'given';
        $sets = 'ca.status = \'' . $terminal . '\', ca.row_version = ca.row_version + 1';
        if ($award_id > 0) {
            $sets .= ', ca.award_id = ' . $award_id;
        }
        if ($giver > 0) {
            $sets .= ', ca.given_by_mundane_id = ' . $giver;
        }
        if ($blank) {
            $sets .= ', ca.public_comment = IF(ca.court_award_id IN (' . implode(',', $blank) . "), '', ca.public_comment)";
        }

        // The UPDATE re-asserts every condition the candidate SELECT relied on that
        // SQL can express — the open line status AND `c.status <> 'complete'` — by
        // joining the court again. Between the SELECT above and this write another
        // officer can finalize the court; without the re-check the write would flip a
        // line on a now-finalized court to 'given' and publish an honor on the
        // login-free Court Report for a ceremony where it was never announced. With
        // it, that row simply fails to match and is left alone. (Per-row canManage()
        // cannot be expressed in SQL; it is already baked into $ids, which name the
        // only rows this statement can touch.)
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'UPDATE ' . DB_PREFIX . 'court_award ca
               JOIN ' . DB_PREFIX . 'court c ON c.court_id = ca.court_id
                SET ' . $sets . '
              WHERE ca.court_award_id IN (' . implode(',', $ids) . ')
                AND ca.status IN (\'planned\', \'announced\', \'staged\')
                AND c.status <> \'complete\''
        );

        // Report what was actually written, never what was intended. A shortfall
        // against the candidate set means a court finalized (or a line changed)
        // underneath us and those lines were deliberately not rewritten; the caller
        // surfaces this count to the officer as the number of court lines reconciled.
        $affected = $rs ? (int)$rs->Size() : 0;
        if ($terminal === 'cancelled' && $affected > 0) {
            $this->endRegaliaAccess($ids);
        }
        return max(0, $affected);
    }

    /** Mark a court complete + finalized (audit: who/when). */
    public function setCourtFinalized($court_id, $uid)
    {
        $this->db->Clear();
        $this->db->Execute(
            'UPDATE ' . DB_PREFIX . 'court SET
                 status = \'complete\',
                 finalized_at = NOW(),
                 finalized_by = ' . (int)$uid . '
              WHERE court_id = ' . (int)$court_id
        );
    }

    /** Set the run-vs-plan mode of a court. Rejects an invalid mode. */
    public function setCourtMode($court_id, $mode)
    {
        if (!in_array($mode, ['run', 'plan'], true)) {
            return false;
        }
        $this->db->Clear();
        $this->db->Execute(
            'UPDATE ' . DB_PREFIX . 'court SET mode = \'' . $this->esc($mode) . '\'
              WHERE court_id = ' . (int)$court_id
        );
        return true;
    }

    /**
     * Resolve one officer role to a giver descriptor, or null if the seat is
     * vacant. Officer -> mundane persona, most-recent seat wins.
     */
    private function lookupOfficerGiver($kingdom_id, $park_id, $role, $role_label)
    {
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT o.mundane_id, m.persona
             FROM ' . DB_PREFIX . 'officer o
             LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = o.mundane_id
             WHERE o.kingdom_id = ' . (int)$kingdom_id . '
               AND o.park_id = ' . (int)$park_id . '
               AND o.role = \'' . $this->esc($role) . '\'
             ORDER BY o.officer_id DESC
             LIMIT 1'
        );
        if (!$r || !$r->Next() || (int)$r->mundane_id <= 0) {
            return null;
        }
        return [
            'mundane_id' => (int)$r->mundane_id,
            'persona'    => $r->persona ?? '',
            'role'       => $role_label,
        ];
    }

    /**
     * The officer who should record this court's grants (spec 0.7).
     *
     * Recording court is the Prime Minister's responsibility under Corpora. Park
     * courts prefer the park's own officers over kingdom officers: a kingdom PM
     * auto-assigned to a park's court is a cross-scope assignment nobody asked for.
     *
     * Returns 0 when nothing matches; the caller falls back to the publisher.
     */
    public function getDefaultRecorder($kingdom_id, $park_id = 0)
    {
        $kingdom_id = (int)$kingdom_id;
        $park_id    = (int)$park_id;

        $candidates = $park_id > 0
            ? [[$park_id, 'Prime Minister'], [$park_id, 'Monarch'], [$park_id, 'Regent'], [0, 'Prime Minister']]
            : [[0, 'Prime Minister']];

        foreach ($candidates as $c) {
            // lookupOfficerGiver returns ['mundane_id' => int, 'persona' => string,
            // 'role' => string] — lowercase keys. Reading 'MundaneId' here would
            // always miss and silently fall through to the publisher.
            $officer = $this->lookupOfficerGiver($kingdom_id, $c[0], $c[1], $c[1]);
            if (!empty($officer['mundane_id'])) {
                return (int)$officer['mundane_id'];
            }
        }

        return 0;
    }

    /**
     * Who may give this court's awards, and who does unless a line says otherwise.
     *   Kingdom's own court:      the kingdom's officers.
     *   Kingdom Court at a park:  the kingdom's officers, then the park's.
     *   Local park court:         the park's officers, then the Kingdom Monarch and Regent.
     * Vacant seats are omitted. The Monarch of the issuing body is the default until
     * an officer designates another grantor for the court (updateCourt 'Grantor').
     *
     * DATE AWARENESS. ork_officer is replaced in place and keeps no history, so
     * reading it live answers "who holds the throne today", never "who held it at
     * this court". The commonest reason a court goes unrecorded for weeks is a
     * reign change — so a Midreign court typed up after Coronation credited the
     * INCOMING monarch as the giver of every line, permanently, on the recipients'
     * permanent records and on the login-free public report. A snapshot of the
     * roster is therefore taken when the court is published and when its packet is
     * first printed (snapshotCourtGivers), and a court whose date has already
     * passed is served that snapshot instead of today's seats.
     *
     * Returns:
     *   default      the court's grantor: the designated one, else 'monarch'; null
     *                when neither is known
     *   pills        every other officer, in roster order
     *   officers     the whole roster
     *   monarch      the automatic default, whatever is designated
     *   designated   whether an officer chose 'default'
     *   snapshot     whether the roster is the one stored at publication
     *   live_default who holds the Monarch's seat right now, so a caller can warn that
     *                the court is being recorded under a Crown that is no longer seated
     * Each giver is ['mundane_id', 'persona', 'role' => 'Kingdom Regent',
     * 'scope' => 'kingdom'|'park'|'other', 'title' => 'Regent'].
     */
    public function getCourtGiverOptions($court_id)
    {
        $this->db->Clear();
        $cr = $this->db->DataSet(
            'SELECT c.kingdom_id, c.park_id, c.issued_by, c.court_date, c.giver_snapshot,
                    c.grantor_mundane_id, c.grantor_scope, c.grantor_role, gm.persona AS grantor_persona
               FROM ' . DB_PREFIX . 'court c
               LEFT JOIN ' . DB_PREFIX . 'mundane gm ON gm.mundane_id = c.grantor_mundane_id
              WHERE c.court_id = ' . (int)$court_id . ' LIMIT 1'
        );
        if (!$cr || !$cr->Next()) {
            return [
                'default' => null, 'pills' => [], 'officers' => [], 'monarch' => null,
                'designated' => false, 'snapshot' => false, 'live_default' => null,
            ];
        }
        $kingdom_id    = (int)$cr->kingdom_id;
        $park_id       = (int)$cr->park_id;
        $kingdom_court = self::isKingdomCourt($cr->park_id, $cr->issued_by);
        $court_date    = $this->validDate((string)($cr->court_date ?? ''));
        $snapshot      = $this->decodeGiverSnapshot($cr->giver_snapshot ?? '');
        $grantor       = (int)$cr->grantor_mundane_id > 0
            ? self::giverEntry($cr->grantor_mundane_id, $cr->grantor_persona, $cr->grantor_scope, $cr->grantor_role)
            : null;

        $live         = $this->resolveLiveGiverOptions($kingdom_id, $park_id, $kingdom_court);
        $use_snapshot = $snapshot !== null && $court_date !== null && $court_date < date('Y-m-d');
        $roster       = $use_snapshot ? $snapshot : $live;
        $default      = $grantor ?? $roster['monarch'];

        return [
            'default'      => $default,
            'pills'        => array_values(array_filter($roster['officers'], static function ($o) use ($default) {
                return $default === null || $o['role'] !== $default['role'] || $o['mundane_id'] !== $default['mundane_id'];
            })),
            'officers'     => $roster['officers'],
            'monarch'      => $roster['monarch'],
            'designated'   => $grantor !== null,
            'snapshot'     => $use_snapshot,
            'live_default' => $live['monarch'],
        ];
    }

    /**
     * Who gives one line, first match wins: the giver captured when it was granted,
     * the line's own grantor, the court's. $line is a getCourtAwards() row and
     * $options is getCourtGiverOptions(). Null when nobody is known.
     *
     * @return array{mundane_id: int, persona: string, role: string, scope: string, title: string}|null
     */
    public static function lineGrantor(array $line, array $options): ?array
    {
        $own = (int)($line['GrantorMundaneId'] ?? 0) > 0
            ? self::giverEntry($line['GrantorMundaneId'], $line['GrantorPersona'] ?? '', $line['GrantorScope'] ?? '', $line['GrantorTitle'] ?? '')
            : null;
        $planned  = $own ?? ($options['default'] ?? null);
        $captured = (int)($line['GivenByMundaneId'] ?? 0);
        if ($captured <= 0) {
            return $planned;
        }
        // The capture is only a person; the seat comes from wherever they were picked.
        foreach (array_merge([$planned], $options['officers'] ?? []) as $giver) {
            if ($giver !== null && (int)$giver['mundane_id'] === $captured) {
                return $giver;
            }
        }
        return self::giverEntry($captured, $line['GivenByPersona'] ?? '', 'other', '');
    }

    /** One giver, labelled by the seat they give from. */
    private static function giverEntry($mundane_id, $persona, $scope, $title): array
    {
        $scope = in_array($scope, ['kingdom', 'park'], true) && (string)$title !== '' ? (string)$scope : 'other';
        $title = $scope === 'other' ? 'Other' : (string)$title;
        return [
            'mundane_id' => (int)$mundane_id,
            'persona'    => (string)$persona,
            'role'       => $scope === 'other' ? 'Other' : ucfirst($scope) . ' ' . $title,
            'scope'      => $scope,
            'title'      => $title,
        ];
    }

    /**
     * Read a grantor choice for a court. $choice is '' for the automatic one,
     * 'kingdom:<mundane_id>:<title>' or 'park:<mundane_id>:<title>' for a seat on the
     * court's roster, or 'other:<mundane_id>' for any player. The seat's holder is part
     * of the choice so a seat that changed hands is refused, not quietly swapped.
     *
     * Returns a giver entry, [] for the automatic choice, or null when it is refused.
     */
    public function resolveGrantor($court_id, $choice): ?array
    {
        $choice = trim((string)$choice);
        if ($choice === '') {
            return [];
        }
        if (!preg_match('/^(kingdom|park|other):([1-9][0-9]*)(?::(.+))?$/', $choice, $m)) {
            return null;
        }
        $mundane_id = (int)$m[2];
        $entry      = null;
        if ($m[1] === 'other') {
            $this->db->Clear();
            $r = $this->db->DataSet('SELECT persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $mundane_id . ' LIMIT 1');
            if ($r && $r->Next()) {
                $entry = self::giverEntry($mundane_id, $r->persona ?? '', 'other', '');
            }
        } else {
            foreach ($this->getCourtGiverOptions($court_id)['officers'] as $officer) {
                if ($officer['mundane_id'] === $mundane_id && $officer['scope'] === $m[1] && $officer['title'] === ($m[3] ?? '')) {
                    $entry = $officer;
                    break;
                }
            }
        }
        // The stageAward() rule: a Legend gives only at a court held before today.
        if ($entry !== null && Legend::isLegend($mundane_id) && !$this->courtHeldBeforeToday($court_id)) {
            return null;
        }
        return $entry;
    }

    /** The SET clauses that store a resolveGrantor() answer, on a court or a line. */
    private function grantorSets(array $grantor): array
    {
        if (!$grantor) {
            return ['grantor_mundane_id = NULL', 'grantor_scope = NULL', 'grantor_role = NULL'];
        }
        return [
            'grantor_mundane_id = ' . (int)$grantor['mundane_id'],
            'grantor_scope = \'' . $this->esc($grantor['scope']) . '\'',
            'grantor_role = ' . ($grantor['scope'] === 'other' ? 'NULL' : '\'' . $this->esc($grantor['title']) . '\''),
        ];
    }

    /**
     * Store the court's giver roster as it stands now, unless one is already
     * stored — the whole point is to capture the seats as they were, so the first
     * write wins. Called when a court is published and when its packet is printed.
     */
    public function snapshotCourtGivers($court_id)
    {
        $court_id = (int)$court_id;
        if (!valid_id($court_id)) {
            return false;
        }

        $this->db->Clear();
        $cr = $this->db->DataSet(
            'SELECT kingdom_id, park_id, issued_by, giver_snapshot FROM ' . DB_PREFIX . 'court
              WHERE court_id = ' . $court_id . ' LIMIT 1'
        );
        if (!$cr || !$cr->Next()) {
            return false;
        }
        if ($this->decodeGiverSnapshot($cr->giver_snapshot ?? '') !== null) {
            return false;
        }

        $live = $this->resolveLiveGiverOptions((int)$cr->kingdom_id, (int)$cr->park_id, self::isKingdomCourt($cr->park_id, $cr->issued_by));
        if (!$live['officers']) {
            // Nothing seated to record; leave the column empty so a later publish
            // or print can still capture a real roster.
            return false;
        }

        $json = json_encode($live);
        if (!is_string($json)) {
            return false;
        }

        $this->db->Clear();
        $this->db->Execute(
            'UPDATE ' . DB_PREFIX . 'court
                SET giver_snapshot = \'' . $this->esc($json) . '\'
              WHERE court_id = ' . $court_id . '
                AND (giver_snapshot IS NULL OR giver_snapshot = \'\')'
        );
        return true;
    }

    /** Decode a stored giver snapshot, or null when there isn't a usable one. */
    private function decodeGiverSnapshot($raw)
    {
        $raw = trim((string)$raw);
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        // Rosters stored before courts had a grantor: 'default' and 'pills', whose only
        // seat label is role ("Kingdom Regent").
        if (!isset($decoded['officers'])) {
            if (!array_key_exists('default', $decoded)) {
                return null;
            }
            $decoded = [
                'monarch'  => $decoded['default'],
                'officers' => array_merge([$decoded['default']], is_array($decoded['pills'] ?? null) ? $decoded['pills'] : []),
            ];
        }
        $entry = static function ($g) {
            if (!is_array($g) || (int)($g['mundane_id'] ?? 0) <= 0) {
                return null;
            }
            [$scope, $title] = array_pad(explode(' ', (string)($g['role'] ?? ''), 2), 2, '');
            return self::giverEntry($g['mundane_id'], $g['persona'] ?? '', strtolower($scope), $title);
        };
        return [
            'monarch'  => $entry($decoded['monarch'] ?? null),
            'officers' => is_array($decoded['officers']) ? array_values(array_filter(array_map($entry, $decoded['officers']))) : [],
        ];
    }

    /**
     * The giver roster as the officer table stands right now: ['monarch', 'officers'],
     * issuing body first. $park_id is where the court is held, 0 for the kingdom's own.
     */
    private function resolveLiveGiverOptions($kingdom_id, $park_id, $kingdom_court)
    {
        $kingdom_id = (int)$kingdom_id;
        $park_id    = (int)$park_id;

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT o.mundane_id, o.park_id, o.role, m.persona
               FROM ' . DB_PREFIX . 'officer o
               LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = o.mundane_id
              WHERE o.kingdom_id = ' . $kingdom_id . '
                AND o.park_id IN (0, ' . $park_id . ')
              ORDER BY o.officer_id DESC'
        );
        // Most recent row for a seat wins, a vacant one included.
        $seats = [];
        while ($rs && $rs->Next()) {
            $scope = (int)$rs->park_id > 0 ? 'park' : 'kingdom';
            $seats[$scope][(string)$rs->role] ??= self::giverEntry($rs->mundane_id, $rs->persona, $scope, $rs->role);
        }

        $order    = $kingdom_court
            ? ['kingdom' => self::GRANTOR_SEATS, 'park' => self::GRANTOR_SEATS]
            : ['park' => self::GRANTOR_SEATS, 'kingdom' => ['Monarch', 'Regent']];
        $officers = [];
        foreach ($order as $scope => $titles) {
            foreach ($titles as $title) {
                if (($seats[$scope][$title]['mundane_id'] ?? 0) > 0) {
                    $officers[] = $seats[$scope][$title];
                }
            }
        }

        $monarch = $seats[$kingdom_court ? 'kingdom' : 'park']['Monarch'] ?? null;
        return [
            'monarch'  => $monarch !== null && $monarch['mundane_id'] > 0 ? $monarch : null,
            'officers' => $officers,
        ];
    }

    /**
     * Rows from the most recent completed court at this level that are still
     * awardable: not already 'given' and the recipient does not already hold that
     * award/rank (already-has check mirrors Report's awards-table EXISTS). Feeds
     * the "prepopulate skipped-from-last-court" banner (spec 6.5).
     */
    public function getUngrantedFromLastCourt($kingdom_id, $park_id)
    {
        $kingdom_id = (int)$kingdom_id;
        $park_id    = (int)$park_id;

        $this->db->Clear();
        $cr = $this->db->DataSet(
            'SELECT court_id FROM ' . DB_PREFIX . 'court
              WHERE kingdom_id = ' . $kingdom_id . '
                AND park_id = ' . $park_id . '
                AND status = \'complete\'
              ORDER BY court_date DESC, court_id DESC
              LIMIT 1'
        );
        if (!$cr || !$cr->Next()) {
            return [];
        }
        $last_court_id = (int)$cr->court_id;

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ca.court_award_id, ca.mundane_id, ca.kingdomaward_id, ca.rank,
                    ca.recommendations_id, ca.public_comment, ca.pass_to_local, ca.notes,
                    rec.reason AS rec_reason, IFNULL(rec.monarchy_only, 0) AS rec_monarchy_only,
                    m.persona, IFNULL(ka.name, a.name) AS award_name
             FROM ' . DB_PREFIX . 'court_award ca
             LEFT JOIN ' . DB_PREFIX . 'recommendations rec ON rec.recommendations_id = ca.recommendations_id
             LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = ca.mundane_id
             LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ca.kingdomaward_id
             LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id
             WHERE ca.court_id = ' . $last_court_id . '
               AND ca.status != \'given\'
               AND NOT EXISTS (
                   SELECT 1 FROM ' . DB_PREFIX . 'awards oa
                    WHERE oa.mundane_id = ca.mundane_id
                      AND oa.kingdomaward_id = ca.kingdomaward_id
                      AND oa.rank >= ca.rank
                      AND (oa.revoked = 0 OR oa.revoked IS NULL)
               )
             ORDER BY ca.sort_order, ca.court_award_id'
        );
        $rows = [];
        if ($rs) {
            while ($rs->Next()) {
                $rows[] = [
                    'CourtAwardId'      => (int)$rs->court_award_id,
                    'MundaneId'         => (int)$rs->mundane_id,
                    'Persona'           => $rs->persona ?? '',
                    'KingdomAwardId'    => (int)$rs->kingdomaward_id,
                    'AwardName'         => $rs->award_name ?? '',
                    'Rank'              => (int)$rs->rank,
                    'RecommendationsId' => $rs->recommendations_id ? (int)$rs->recommendations_id : 0,
                    // Copied onto the next court by prepopulate: never a hidden reason.
                    'PublicComment'     => self::publishable_citation((string)($rs->public_comment ?? ''), (string)($rs->rec_reason ?? ''), (int)$rs->rec_monarchy_only !== 0),
                    'PassToLocal'       => (bool)(int)$rs->pass_to_local,
                    'Notes'             => $rs->notes ?? '',
                ];
            }
        }
        return $rows;
    }

    /**
     * Cheap heartbeat state for the live multi-manager poll (spec 6.4).
     * court_award has no updated_at column, so `version` is an md5 of the row set
     * (court_award_id:status:sort_order:given_by:modified) plus court mode/status,
     * which changes on any edit, reorder, giver change, add, or remove. The court's
     * grantor, its notes and the
     * court's artisan rows are folded in too, so their adds and removes flip it as well.
     */
    public function getCourtState($court_id)
    {
        $court_id = (int)$court_id;

        $this->db->Clear();
        $cr = $this->db->DataSet(
            'SELECT mode, status, grantor_mundane_id, grantor_scope, grantor_role FROM ' . DB_PREFIX . 'court
              WHERE court_id = ' . $court_id . ' LIMIT 1'
        );
        $grantor      = '';
        $mode         = 'run';
        $court_status = '';
        if ($cr && $cr->Next()) {
            $mode         = $cr->mode ?? 'run';
            $court_status = $cr->status ?? '';
            $grantor      = (int)$cr->grantor_mundane_id . ':' . $cr->grantor_scope . ':' . $cr->grantor_role;
        }

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT court_award_id, status, sort_order, given_by_mundane_id, row_version, modified
             FROM ' . DB_PREFIX . 'court_award
             WHERE court_id = ' . $court_id . '
             ORDER BY court_award_id'
        );
        $awards     = [];
        $stampParts = [];
        if ($rs) {
            while ($rs->Next()) {
                $caid     = (int)$rs->court_award_id;
                $givenBy  = $rs->given_by_mundane_id ? (int)$rs->given_by_mundane_id : 0;
                $sortOrd  = (int)$rs->sort_order;
                $rowVer   = (int)$rs->row_version;
                $awards[] = [
                    'court_award_id'      => $caid,
                    'status'              => $rs->status,
                    'sort_order'          => $sortOrd,
                    'given_by_mundane_id' => $givenBy,
                    'row_version'         => $rowVer,
                ];
                // row_version is the authoritative optimistic-lock token; fold it
                // into the heartbeat stamp so any mutating write flips `version`.
                $stampParts[] = $caid . ':' . $rs->status . ':' . $sortOrd . ':'
                    . $givenBy . ':' . $rowVer . ':' . ($rs->modified ?? '');
            }
        }
        // Notes share the running order, so a peer's note add/edit/move/remove has to
        // flip `version` too or the heartbeat would never re-send the payload.
        $this->db->Clear();
        $ns = $this->db->DataSet(
            'SELECT court_note_id, sort_order, row_version
             FROM ' . DB_PREFIX . 'court_note
             WHERE court_id = ' . $court_id . '
             ORDER BY court_note_id'
        );
        if ($ns) {
            while ($ns->Next()) {
                $stampParts[] = 'n' . (int)$ns->court_note_id . ':' . (int)$ns->sort_order . ':' . (int)$ns->row_version;
            }
        }
        // Artisans: addArtisan/removeArtisan touch only court_award_artisan (they must
        // not bump the line's row_version, or the officer's own next guarded write would
        // read as stale), so fold that table in as one aggregate. Ids only ever grow, so
        // COUNT + SUM + MAX moves on an add, a remove, and a remove-then-add.
        $this->db->Clear();
        $as = $this->db->DataSet(
            'SELECT COUNT(*) AS n, COALESCE(SUM(caa.court_award_artisan_id), 0) AS s,
                    COALESCE(MAX(caa.court_award_artisan_id), 0) AS m
             FROM ' . DB_PREFIX . 'court_award_artisan caa
             JOIN ' . DB_PREFIX . 'court_award ca ON ca.court_award_id = caa.court_award_id
             WHERE ca.court_id = ' . $court_id
        );
        if ($as && $as->Next()) {
            $stampParts[] = 'a' . (int)$as->n . ':' . (int)$as->s . ':' . (int)$as->m;
        }
        $version = md5($court_status . '|' . $mode . '|' . $grantor . '|' . implode(',', $stampParts));

        return [
            'version'      => $version,
            'mode'         => $mode,
            'court_status' => $court_status,
            'awards'       => $awards,
        ];
    }

    /** Count of staged-but-not-finalized rows (unfinalized-staged safeguard). */
    public function countStagedAwards($court_id)
    {
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT COUNT(*) AS c FROM ' . DB_PREFIX . 'court_award
              WHERE court_id = ' . (int)$court_id . ' AND status = \'staged\''
        );
        return ($r && $r->Next()) ? (int)$r->c : 0;
    }

    /**
     * Plan-mode bulk stage: flip every 'planned' row on a court to 'staged',
     * filling the giver only where none was captured yet: the line's own grantor,
     * else the default (leaves any existing public_comment/rank untouched). Returns
     * the number staged.
     */
    public function bulkStagePlanned($court_id, $default_giver_mundane_id)
    {
        $court_id = (int)$court_id;
        $giver    = (int)$default_giver_mundane_id;
        $held     = $this->courtHeldBeforeToday($court_id);
        if (Legend::isLegend($giver) && !$held) {
            return 0;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'UPDATE ' . DB_PREFIX . 'court_award SET
                 status = \'staged\',
                 given_by_mundane_id = CASE
                     WHEN given_by_mundane_id IS NULL OR given_by_mundane_id = 0
                     THEN COALESCE(grantor_mundane_id, ' . $giver . ') ELSE given_by_mundane_id END,
                 row_version = row_version + 1
              WHERE court_id = ' . $court_id . ' AND status = \'planned\''
            // A grantor who was allowed when the court was in the past and is not now.
            . ($held ? '' : ' AND NOT EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'mundane lg
                    WHERE lg.mundane_id = grantor_mundane_id AND lg.is_legend = 1)')
        );
        return $rs ? (int)$rs->Size() : 0;
    }

    /**
     * Skip-remaining helper for the complete-court flow (spec 6.6): mark every
     * still-unresolved row ('planned'/'announced') on a court 'cancelled'. Leaves
     * 'staged'/'given'/'cancelled' rows untouched. Returns the number cancelled.
     */
    public function cancelUnresolved($court_id)
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'UPDATE ' . DB_PREFIX . 'court_award
                SET status = \'cancelled\', row_version = row_version + 1
              WHERE court_id = ' . (int)$court_id . '
                AND status IN (\'planned\', \'announced\')'
        );
        $cancelled = $rs ? (int)$rs->Size() : 0;
        if ($cancelled > 0) {
            $this->db->Clear();
            $ids = $this->db->DataSet('SELECT court_award_id FROM ' . DB_PREFIX . 'court_award
                                        WHERE court_id = ' . (int)$court_id . ' AND status = \'cancelled\'');
            $lines = [];
            while ($ids && $ids->Next()) {
                $lines[] = (int)$ids->court_award_id;
            }
            $this->endRegaliaAccess($lines);
        }
        return $cancelled;
    }

    /**
     * Every (mundane_id, kingdomaward_id, rank) this court already carries, as a
     * set of "m:ka:rank" keys.
     *
     * The bulk form of courtHasAward, for callers that are about to test a whole
     * batch: prepopulate-from-last-court ran one probe per candidate row, on top
     * of the ~7 queries each addAward costs, so one click on a decent-sized court
     * was several hundred round trips.
     */
    public function getCourtAwardKeys($court_id)
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT mundane_id, kingdomaward_id, rank FROM ' . DB_PREFIX . 'court_award
              WHERE court_id = ' . (int)$court_id
        );
        $keys = [];
        if ($rs) {
            while ($rs->Next()) {
                $keys[(int)$rs->mundane_id . ':' . (int)$rs->kingdomaward_id . ':' . (int)$rs->rank] = true;
            }
        }
        return $keys;
    }

    /**
     * Dedupe probe for the prepopulate-from-last-court flow (spec 6.5): does this
     * court already carry a row for the same recipient/award/rank?
     */
    public function courtHasAward($court_id, $mundane_id, $kingdomaward_id, $rank)
    {
        $this->db->Clear();
        $r = $this->db->DataSet(
            'SELECT 1 FROM ' . DB_PREFIX . 'court_award
              WHERE court_id = ' . (int)$court_id . '
                AND mundane_id = ' . (int)$mundane_id . '
                AND kingdomaward_id = ' . (int)$kingdomaward_id . '
                AND rank = ' . (int)$rank . '
              LIMIT 1'
        );
        return $r && $r->Next();
    }

    // -----------------------------------------------------------------------
    // Court awards
    // -----------------------------------------------------------------------

    /**
     * A court line's award kind: one of Award::OptionGroupOrder()'s labels, or
     * 'Custom Title' / 'Custom Award' for the two custom entries, which the dropdowns
     * list on their own.
     */
    private static function awardGroupFor($rs): string
    {
        $group = Award::OptionGroupLabelFor([
            'AwardName'      => (string)($rs->catalog_award_name ?? ''),
            'KingdomAwardId' => (int)$rs->kingdomaward_id,
            'IsLadder'       => (int)$rs->is_ladder,
            'IsTitle'        => (int)$rs->is_title,
            'TitleClass'     => (int)$rs->title_class,
            'Peerage'        => (string)($rs->peerage ?? ''),
        ], Award::pseudoLadderKingdomAwardIds());
        if ($group === 'Custom') {
            return (string)($rs->catalog_award_name ?? '') === 'Custom Title' ? 'Custom Title' : 'Custom Award';
        }

        return $group;
    }

    /** @var array<int, array{subject:string, object:string}>|null ork_pronoun, by id */
    private ?array $pronounRows = null;

    /**
     * A recipient's pronouns as a herald reads them: "she/her" for one set, "she/they"
     * when the player chose several. pronoun_custom (a JSON list of ork_pronoun ids per
     * case) wins over pronoun_id, as it does on the profile. '' when none are set.
     */
    private function pronounDisplay(int $pronounId, string $custom): string
    {
        if ($this->pronounRows === null) {
            $this->pronounRows = [];
            $this->db->Clear();
            $rs = $this->db->DataSet('SELECT pronoun_id, subject, object FROM ' . DB_PREFIX . 'pronoun');
            if ($rs) {
                while ($rs->Next()) {
                    $this->pronounRows[(int)$rs->pronoun_id] = [
                        'subject' => (string)$rs->subject,
                        'object'  => (string)$rs->object,
                    ];
                }
            }
        }
        $ids = [];
        $decoded = $custom !== '' ? json_decode($custom, true) : null;
        if (is_array($decoded) && is_array($decoded['s'] ?? null)) {
            foreach ($decoded['s'] as $id) {
                if (isset($this->pronounRows[(int)$id])) {
                    $ids[] = (int)$id;
                }
            }
        }
        if (!$ids && isset($this->pronounRows[$pronounId])) {
            $ids = [$pronounId];
        }
        $ids = array_values(array_unique($ids));
        if (!$ids) {
            return '';
        }
        if (count($ids) === 1) {
            $row = $this->pronounRows[$ids[0]];
            return trim($row['subject'] . '/' . $row['object'], '/');
        }
        return implode('/', array_map(fn ($id) => $this->pronounRows[$id]['subject'], $ids));
    }

    /**
     * Every line on a court, for the planner and the Record view. $caller_uid is the
     * officer viewing it: lines whose Monarchy Only rec they may not see come back
     * without RecReason / RecByPersona (withholdHiddenRecs). 0 = sees none.
     */
    public function getCourtAwards($court_id, $caller_uid = 0)
    {
        $this->pronounRows = null;   // re-read per call: one small table, once per court
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ca.court_award_id, ca.mundane_id, ca.kingdomaward_id, ca.rank,
                    ka.award_id AS base_award_id,
                    ca.recommendations_id, ca.sort_order, ca.pass_to_local,
                    ca.notes, ca.public_comment, ca.public_comment_cleared, ca.status, ca.scroll_status, ca.regalia_status,
                    ca.scroll_maker_id, ca.regalia_maker_id, ca.row_version,
                    ca.given_by_mundane_id, gb.persona AS given_by_persona,
                    ca.grantor_mundane_id, ca.grantor_scope, ca.grantor_role, gr.persona AS grantor_persona,
                    sm.persona AS scroll_maker_persona, rm.persona AS regalia_maker_persona,
                    m.persona, m.is_legend, p.abbreviation AS park_abbrev,
                    p.name AS park_name, m.pronoun_id, m.pronoun_custom, md.pronunciation_guide,
                    IFNULL(ka.name, a.name) AS award_name, a.name AS catalog_award_name, a.peerage,
                    COALESCE(ka.title_class, a.title_class, 0) AS title_class,
                    ' . self::sqlEffectiveIsLadder() . ' AS is_ladder,
                    ' . self::SQL_EFFECTIVE_IS_TITLE . ' AS is_title,
                    rec.reason AS rec_reason, rec.mask_giver, IFNULL(rec.monarchy_only, 0) AS rec_monarchy_only,
                    rb.persona AS rec_by_persona
             FROM ' . DB_PREFIX . 'court_award ca
             LEFT JOIN ' . DB_PREFIX . 'mundane m      ON m.mundane_id         = ca.mundane_id
             LEFT JOIN ' . DB_PREFIX . 'park p          ON p.park_id            = m.park_id
             LEFT JOIN ' . DB_PREFIX . 'mundane_design md ON md.mundane_id     = ca.mundane_id
             LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id   = ca.kingdomaward_id
             LEFT JOIN ' . DB_PREFIX . 'award a         ON a.award_id           = ka.award_id
             LEFT JOIN ' . DB_PREFIX . 'mundane sm      ON sm.mundane_id        = ca.scroll_maker_id
             LEFT JOIN ' . DB_PREFIX . 'mundane rm      ON rm.mundane_id        = ca.regalia_maker_id
             LEFT JOIN ' . DB_PREFIX . 'mundane gb      ON gb.mundane_id        = ca.given_by_mundane_id
             LEFT JOIN ' . DB_PREFIX . 'mundane gr      ON gr.mundane_id        = ca.grantor_mundane_id
             LEFT JOIN ' . DB_PREFIX . 'recommendations rec ON rec.recommendations_id = ca.recommendations_id
             LEFT JOIN ' . DB_PREFIX . 'mundane rb      ON rb.mundane_id        = rec.recommended_by_id
             WHERE ca.court_id = ' . (int)$court_id . '
             ORDER BY ca.sort_order, ca.court_award_id'
        );

        $awards = [];
        if ($rs) {
            while ($rs->Next()) {
                $awards[(int)$rs->court_award_id] = [
                    'CourtAwardId'      => (int)$rs->court_award_id,
                    'MundaneId'         => (int)$rs->mundane_id,
                    'Persona'           => $rs->persona,
                    'IsLegend'          => (int)$rs->is_legend === 1,
                    'ParkAbbrev'        => $rs->park_abbrev ?? '',
                    // For Court Cards: the recipient's home park in full, and how to say
                    // and refer to them — both already public on their profile header.
                    'ParkName'          => $rs->park_name ?? '',
                    'Pronouns'          => $this->pronounDisplay((int)($rs->pronoun_id ?? 0), (string)($rs->pronoun_custom ?? '')),
                    'Pronunciation'     => trim((string)($rs->pronunciation_guide ?? '')),
                    'KingdomAwardId'    => (int)$rs->kingdomaward_id,
                    // Base catalog id, so the Grant modal can look up what the
                    // recipient already holds via PlayerAjax/player/{id}/awardranks.
                    // That map is keyed by base award_id, EXCEPT kingdom-original
                    // ladders which are keyed "k<KingdomAwardId>" (Player::GetAwardMaxRanks).
                    'AwardId'           => (int)$rs->base_award_id,
                    'AwardName'         => $rs->award_name,
                    'IsLadder'          => (bool)(int)$rs->is_ladder,
                    'IsTitle'           => (bool)(int)$rs->is_title,
                    'Peerage'           => $rs->peerage ?? '',
                    'TitleClass'        => (int)$rs->title_class,
                    // The award's kind, by the same rule every award dropdown groups by
                    // (Award::OptionGroupLabelFor), for the planner's By Type sort.
                    'AwardGroup'        => self::awardGroupFor($rs),
                    'Rank'              => (int)$rs->rank,
                    'RecommendationsId' => $rs->recommendations_id ? (int)$rs->recommendations_id : null,
                    'IsWalkOn'          => $rs->recommendations_id === null,
                    'SortOrder'         => (int)$rs->sort_order,
                    'RowVersion'        => (int)$rs->row_version,
                    'GivenByMundaneId'  => $rs->given_by_mundane_id ? (int)$rs->given_by_mundane_id : 0,
                    'GivenByPersona'    => $rs->given_by_persona ?? '',
                    // The line's own planned grantor, 0 when it follows the court's
                    // (lineGrantor() settles which one applies).
                    'GrantorMundaneId'  => (int)$rs->grantor_mundane_id,
                    'GrantorPersona'    => $rs->grantor_persona ?? '',
                    'GrantorScope'      => $rs->grantor_scope ?? '',
                    'GrantorTitle'      => $rs->grantor_role ?? '',
                    'PassToLocal'       => (bool)(int)$rs->pass_to_local,
                    'Notes'             => $rs->notes ?? '',
                    'PublicComment'     => $rs->public_comment ?? '',
                    // Must round-trip: the client renders data-rec-cleared from this and
                    // the heartbeat reconcile refreshes it. Without it a peer's save posts
                    // PublicCommentCleared=0 and silently wipes another reeve's clear,
                    // which republishes the confidential recommendation reason at Finalize.
                    'PublicCommentCleared' => (bool)(int)($rs->public_comment_cleared ?? 0),
                    'Status'            => $rs->status,
                    'ScrollStatus'      => (int)$rs->scroll_status,
                    'RegaliaStatus'     => (int)$rs->regalia_status,
                    'ScrollMakerId'      => $rs->scroll_maker_id ? (int)$rs->scroll_maker_id : null,
                    'ScrollMakerPersona' => $rs->scroll_maker_persona ?? '',
                    'RegaliaMakerId'     => $rs->regalia_maker_id ? (int)$rs->regalia_maker_id : null,
                    'RegaliaMakerPersona' => $rs->regalia_maker_persona ?? '',
                    'RecReason'         => $rs->rec_reason ?? '',
                    // The planner must never offer, pre-fill or print a hidden rec's
                    // reason as the public citation (row hint, Grant modal, herald sheet).
                    'RecMonarchyOnly'   => (int)$rs->rec_monarchy_only !== 0,
                    'RecByPersona'      => (isset($rs->mask_giver) && (int)$rs->mask_giver) ? null : ($rs->rec_by_persona ?? null),
                    'Artisans'          => [],
                ];
            }
        }

        // Batch-load artisans
        if (!empty($awards)) {
            $ids = implode(',', array_keys($awards));
            $this->db->Clear();
            $ars = $this->db->DataSet(
                'SELECT caa.court_award_artisan_id, caa.court_award_id,
                        caa.mundane_id, caa.contribution, m.persona, m.is_legend
                 FROM ' . DB_PREFIX . 'court_award_artisan caa
                 LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = caa.mundane_id
                 WHERE caa.court_award_id IN (' . $ids . ')
                 ORDER BY caa.court_award_artisan_id'
            );
            if ($ars) {
                while ($ars->Next()) {
                    $cid = (int)$ars->court_award_id;
                    if (isset($awards[$cid])) {
                        $awards[$cid]['Artisans'][] = [
                            'CourtAwardArtisanId' => (int)$ars->court_award_artisan_id,
                            'MundaneId'           => (int)$ars->mundane_id,
                            'Persona'             => $ars->persona,
                            'IsLegend'            => (int)$ars->is_legend === 1,
                            'Contribution'        => $ars->contribution,
                        ];
                    }
                }
            }
        }

        // Regalia pieces ticked per line, and the pieces the award's name suggests.
        // null when the read fails: the planner then neither shows nor sends pieces,
        // so a failed read can never save an empty set over the stored one.
        try {
            $pieces = Regalia::courtPieces(array_keys($awards));
        } catch (Throwable $e) {
            error_log('Court: regalia pieces unavailable for court ' . (int)$court_id . ' (' . get_class($e) . ')');
            $pieces = null;
        }
        // Whether each ticked piece gives the line's maker access, only on lines
        // whose recipient the caller may assign makers for. Empty when
        // unreadable: the planner then shows no access line.
        try {
            $pieceAccess = $pieces ? Regalia::courtPieceAccess((int)$caller_uid, array_keys($pieces)) : [];
        } catch (Throwable $e) {
            error_log('Court: regalia access unavailable for court ' . (int)$court_id . ' (' . get_class($e) . ')');
            $pieceAccess = [];
        }
        foreach ($awards as $cid => $aw) {
            $awards[$cid]['RegaliaGarments']   = $pieces === null ? null : ($pieces[$cid] ?? []);
            $awards[$cid]['RegaliaAccess']     = (object)($pieceAccess[$cid] ?? []);
            $awards[$cid]['SuggestedGarments'] = Regalia::suggestGarments((string)$aw['AwardName'], $aw['IsTitle']);
        }

        return $this->withholdHiddenRecs(array_values($awards), (int)$caller_uid);
    }

    /**
     * Planned-but-not-yet-awarded court lines for one player, for the Player Profile.
     *
     * Only what $caller_uid may manage: canManage() is evaluated once per distinct
     * court, so a park officer gets neither kingdom courts nor another park's. A line
     * backed by a Monarchy Only rec the caller cannot see is withheld entirely, by the
     * same RecommendationVisibility rule getCourtAwards/withholdHiddenRecs use. A
     * complete court, and a cancelled or given line, never count. A caller viewing
     * their own profile (or a logged-out one) gets nothing, so a surprise award is not
     * spoiled. Courts sort by date ascending, undated last.
     *
     * @return list<array{CourtId:int,CourtName:string,CourtDate:?string,KingdomId:int,ParkId:int,ParkName:string,CourtAwardId:int,KingdomAwardId:int,AwardName:string,Rank:int,RecommendationsId:int}>
     */
    public function getPlayerPlannedCourtLines(int $mundane_id, int $caller_uid): array
    {
        if ($mundane_id <= 0 || $caller_uid <= 0 || $caller_uid === $mundane_id) {
            return [];
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT c.court_id, c.name AS court_name, c.court_date, c.kingdom_id, c.park_id,
                    IFNULL(p.name, \'\') AS park_name,
                    ca.court_award_id, ca.kingdomaward_id, ca.rank, ca.recommendations_id,
                    IFNULL(ka.name, a.name) AS award_name,
                    IFNULL(rec.monarchy_only, 0) AS rec_monarchy_only
               FROM ' . DB_PREFIX . 'court_award ca
               JOIN ' . DB_PREFIX . 'court c ON c.court_id = ca.court_id
               LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = c.park_id
               LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ca.kingdomaward_id
               LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id
               LEFT JOIN ' . DB_PREFIX . 'recommendations rec ON rec.recommendations_id = ca.recommendations_id
              WHERE ca.mundane_id = ' . (int)$mundane_id . '
                AND c.status != \'complete\'
                AND ca.status NOT IN (\'cancelled\', \'given\')
              ORDER BY (c.court_date IS NULL OR c.court_date = \'0000-00-00\'), c.court_date, c.court_id, ca.sort_order, ca.court_award_id'
        );
        // Read out in full first: canManage and canSeeRecId query through the same connection.
        $rows = [];
        if ($rs) {
            while ($rs->Next()) {
                $date = (string)($rs->court_date ?? '');
                $rows[] = [
                    'CourtId'           => (int)$rs->court_id,
                    'CourtName'         => (string)$rs->court_name,
                    'CourtDate'         => ($date === '' || strpos($date, '0000-00-00') === 0) ? null : substr($date, 0, 10),
                    'KingdomId'         => (int)$rs->kingdom_id,
                    'ParkId'            => (int)$rs->park_id,
                    'ParkName'          => (string)$rs->park_name,
                    'CourtAwardId'      => (int)$rs->court_award_id,
                    'KingdomAwardId'    => (int)$rs->kingdomaward_id,
                    'AwardName'         => (string)($rs->award_name ?? ''),
                    'Rank'              => (int)$rs->rank,
                    'RecommendationsId' => (int)$rs->recommendations_id,
                    '_hidden'           => (int)$rs->rec_monarchy_only !== 0,
                ];
            }
        }

        $vis     = Ork3::$Lib->recommendationvisibility;
        $manages = [];
        $seen    = [];
        $lines   = [];
        foreach ($rows as $row) {
            $cid = $row['CourtId'];
            $manages[$cid] ??= (bool)$this->canManage($caller_uid, $row['KingdomId'], $row['ParkId']);
            if (!$manages[$cid]) {
                continue;
            }
            $hidden = $row['_hidden'];
            unset($row['_hidden']);
            if ($hidden) {
                $rid = $row['RecommendationsId'];
                $seen[$rid] ??= $vis->canSeeRecId($caller_uid, $rid);
                if (!$seen[$rid]) {
                    continue;
                }
            }
            $lines[] = $row;
        }

        return $lines;
    }

    // -----------------------------------------------------------------------
    // Pending recommendations (for the add-from-rec modal)
    // -----------------------------------------------------------------------

    public function getPendingRecommendations($kingdom_id, $park_id = 0, $caller_uid = 0, $court_id = 0, $caller_token = '')
    {
        // Delegate the heavy lifting (Master-peerage cascade, custom-award carve-out,
        // award_id cross-check, snooze awareness, age, seconds, anon masking) to
        // Report->recommended_awards — the same data path the Kingdom Recs tab uses.
        // We then post-process to:
        //   - look up which recs are on THIS court vs SOME OTHER court
        //   - look up the park abbreviation (recommended_awards doesn't return it)
        //   - map the field names to what the Court Planner template expects
        $rawRecs = $this->scopedRecommendations($kingdom_id, $park_id, $caller_uid, $caller_token);
        if (empty($rawRecs)) {
            return [];
        }

        // Park abbreviation lookup — recommended_awards has ParkName but not abbrev.
        $parkIds = array_unique(array_filter(array_map(fn ($r) => (int)($r['ParkId'] ?? 0), $rawRecs)));
        $parkAbbrev = [];
        if (!empty($parkIds)) {
            $idCsv = implode(',', $parkIds);
            $this->db->Clear();
            $pr = $this->db->DataSet('SELECT park_id, abbreviation FROM ' . DB_PREFIX . 'park WHERE park_id IN (' . $idCsv . ')');
            if ($pr) {
                while ($pr->Next()) {
                    $parkAbbrev[(int)$pr->park_id] = (string)$pr->abbreviation;
                }
            }
        }

        // Per-rec court-plan mapping: which court is each rec on (if any)?
        $recIds = array_map(fn ($r) => (int)$r['RecommendationsId'], $rawRecs);
        $onCourt = [];  // recommendations_id => [court_id => true]
        if (!empty($recIds)) {
            $idCsv = implode(',', $recIds);
            $this->db->Clear();
            $cr = $this->db->DataSet(
                'SELECT recommendations_id, court_id FROM ' . DB_PREFIX . 'court_award
                 WHERE recommendations_id IN (' . $idCsv . ') AND status != \'cancelled\''
            );
            if ($cr) {
                while ($cr->Next()) {
                    $onCourt[(int)$cr->recommendations_id][(int)$cr->court_id] = true;
                }
            }
        }

        $curCourt = (int)$court_id;
        $out = [];
        // One row per HONOR, not per recommendation. Several people recommending the
        // same person for the same award is routine — the production data has clusters
        // of fifteen — and emitting one row each showed the officer a wall of visually
        // identical entries, every one of which added its own court line. Collapse them
        // on (mundane_id, kingdomaward_id, rank), the same key the grant and reconcile
        // paths treat as the honor, and carry a support count instead.
        $clusterIndex = [];
        foreach ($rawRecs as $r) {
            $rid = (int)$r['RecommendationsId'];
            $plans = $onCourt[$rid] ?? [];
            $isOnThis  = $curCourt > 0 && !empty($plans[$curCourt]);
            $isOnOther = !empty(array_diff_key($plans, [$curCourt => true]));
            // Skip recs already on THIS court — they can't be added again, and the user
            // can already see them in the main Order-of-Court list.
            if ($isOnThis) {
                continue;
            }
            $clusterKey = (int)$r['MundaneId'] . ':' . (int)$r['KingdomAwardId'] . ':' . (int)$r['Rank'];
            if (isset($clusterIndex[$clusterKey])) {
                // Fold the sibling into the row already emitted: keep the OLDEST
                // recommendation as the representative (it is the one whose reason and
                // date the officer is reading), and let any sibling's on-another-court
                // flag light the badge.
                $i = $clusterIndex[$clusterKey];
                $out[$i]['SupportCount']++;
                $out[$i]['SiblingRecIds'][] = $rid;
                if ($isOnOther) {
                    $out[$i]['IsOnOtherCourt'] = true;
                }
                if (($r['DateRecommended'] ?? '') !== ''
                    && ($out[$i]['DateRecommended'] === '' || $r['DateRecommended'] < $out[$i]['DateRecommended'])) {
                    $out[$i]['RecommendationsId'] = $rid;
                    $out[$i]['Reason']            = $r['Reason'];
                    $out[$i]['DateRecommended']   = $r['DateRecommended'];
                    $out[$i]['AgeDays']           = (int)($r['AgeDays'] ?? 0);
                    $out[$i]['IsAnonymous']       = !empty($r['IsAnonymous']);
                    $out[$i]['RecommendedByName'] = $r['RecommendedByName'] ?? null;
                }
                continue;
            }
            $clusterIndex[$clusterKey] = count($out);
            $out[] = [
                'RecommendationsId' => $rid,
                'MundaneId'         => (int)$r['MundaneId'],
                'Persona'           => $r['Persona'],
                'IsLegend'          => !empty($r['IsLegend']),
                'KingdomAwardId'    => (int)$r['KingdomAwardId'],
                'AwardName'         => $r['AwardName'],
                'IsLadder'          => (int)($r['Rank'] ?? 0) > 0,  // proxy: only used for "Rank N" suffix display
                // Report's authoritative ladder flag: what the Add from Recs rank filter
                // classifies on (Report::sqlRankRangePredicate's truth table).
                'IsLadderAward'     => !empty($r['IsLadder']),
                'Rank'              => (int)$r['Rank'],
                'Reason'            => $r['Reason'],
                'DateRecommended'   => $r['DateRecommended'],
                'ParkAbbrev'        => $parkAbbrev[(int)$r['ParkId']] ?? '',
                'AlreadyPlanned'    => false,           // preserved for backward compat (always false here since we filtered above)
                'IsOnOtherCourt'    => $isOnOther,
                // Pass-through eligibility/context flags from Reports
                'AlreadyHas'        => !empty($r['AlreadyHas']),
                'CoveredByMaster'   => !empty($r['CoveredByMaster']),
                'CurrentRank'       => isset($r['CurrentRank']) ? (int)$r['CurrentRank'] : null,
                'CurrentRankDate'   => $r['CurrentRankDate'] ?? null,
                'IsSnoozed'         => !empty($r['IsSnoozed']),
                'AgeDays'           => (int)($r['AgeDays'] ?? 0),
                'SecondsCount'      => (int)($r['SecondsCount'] ?? 0),
                'IsAnonymous'       => !empty($r['IsAnonymous']),
                'RecommendedByName' => $r['RecommendedByName'] ?? null,
                // How many people recommended this honor (1 = just the representative).
                'SupportCount'      => 1,
                'SiblingRecIds'     => [],
            ];
        }
        return $out;
    }

    /**
     * Uncollapsed open recs in scope that this caller may see. Report drops Monarchy
     * Only rows by the TOKEN, so both values must be passed; a bad or empty token sees
     * no hidden rec. $fresh reads past Report's 300-second cache, and leaves it as it is.
     */
    private function scopedRecommendations($kingdom_id, $park_id, $caller_uid, $caller_token, bool $fresh = false): array
    {
        $req = ['RequestedBy' => (int)$caller_uid, 'Token' => (string)$caller_token];
        if ($fresh) {
            $req['SkipCache'] = true;
        }
        if ($park_id > 0) {
            $req['ParkId']    = (int)$park_id;
            $req['KingdomId'] = 0;
        } else {
            $req['KingdomId'] = (int)$kingdom_id;
            $req['ParkId']    = 0;
        }
        $res = Ork3::$Lib->report->PlayerAwardRecommendations($req);

        return is_array($res) && isset($res['AwardRecommendations']) && is_array($res['AwardRecommendations'])
            ? $res['AwardRecommendations']
            : [];
    }

    // -----------------------------------------------------------------------
    // Smart Planning Grid
    // -----------------------------------------------------------------------

    /**
     * The order a line picks its rec in, and the only place that order is written:
     * recs that are neither snoozed nor on another court, then most seconds, then
     * oldest, then lowest id. Each row needs IsFallback, SecondsCount, DateRecommended
     * and RecommendationsId.
     */
    public static function sortSmartGridRecs(array $recs): array
    {
        $rank = static fn (array $r): array => [
            (bool)$r['IsFallback'],
            -(int)$r['SecondsCount'],
            (string)$r['DateRecommended'],
            (int)$r['RecommendationsId'],
        ];
        usort($recs, static fn (array $a, array $b): int => $rank($a) <=> $rank($b));

        return $recs;
    }

    /**
     * Resolves ladder grid columns to this kingdom's kingdomaward rows.
     *
     * ColumnAwards: column key => the kingdom's lowest kingdomaward_id, the row an
     * unlinked line is saved on. A column with no row here is absent, as with a
     * principality's grid showing a ladder inherited from its parent.
     * KaToColumn: each of the kingdom's kingdomaward_ids on the grid => column key.
     *
     * $ladderAwards is GetLadderAwardGrid's LadderAwards. Its pseudo columns are
     * tested first, as in the grid: a pseudo row can carry a catalog award_id.
     */
    public function getSmartGridColumns(int $kingdom_id, array $ladderAwards): array
    {
        $pseudoColumn = [];
        foreach ($ladderAwards as $key => $column) {
            foreach ($column['KingdomAwardIds'] ?? [] as $kaId) {
                $pseudoColumn[(int)$kaId] = (string)$key;
            }
        }

        $columnAwards = [];
        $kaToColumn   = [];
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT kingdomaward_id, award_id FROM ' . DB_PREFIX . 'kingdomaward
              WHERE kingdom_id = ' . $kingdom_id . '
              ORDER BY kingdomaward_id'
        );
        if ($rs) {
            while ($rs->Next()) {
                $kaId = (int)$rs->kingdomaward_id;
                $key  = $pseudoColumn[$kaId] ?? (string)(int)$rs->award_id;
                if (isset($ladderAwards[$key])) {
                    $columnAwards[$key] ??= $kaId;
                    $kaToColumn[$kaId]    = $key;
                }
            }
        }

        return ['ColumnAwards' => $columnAwards, 'KaToColumn' => $kaToColumn];
    }

    /**
     * What Smart Court paints from. Callers must have checked court authority: the
     * Court class is not in the JSON whitelist, and CourtAjax/smart_grid_state is the
     * one way in. Nothing here may enter the shared grid cache.
     *
     * Recs: usable open recs, in sortSmartGridRecs order, carrying only the listed
     * fields. Reason and recommender never leave the server.
     * OtherCourtLines: live ladder lines on the kingdom's other open courts that this
     * caller can manage, and on a park grid only for that park's players, the only rows
     * the crown paints on. IsFallback in Recs still counts every open court.
     * CourtLines: this court's live lines. Empty when $court_id is 0.
     *
     * Monarchy Only: a line can sit on a court whose managers cannot see its rec, so
     * neither line list may say a hidden rec is behind it. An OtherCourtLines row is
     * withheld outright, since this caller may have no authority over that court. A
     * CourtLines row stays, the caller runs this court, but loses its rec id.
     *
     * $fresh applies to Recs only: lines are never cached. It is for the refresh after
     * add_award refuses a rec, when a cached read could return that same stale rec.
     */
    public function getSmartGridState(int $kingdom_id, int $park_id, int $court_id, int $caller_uid, string $caller_token, bool $fresh = false): array
    {
        $vis    = Ork3::$Lib->recommendationvisibility;
        $viewer = $vis->viewerFromToken($caller_token);
        $seen   = [];
        $canSee = static function (int $recId) use ($vis, $viewer, &$seen): bool {
            return $seen[$recId] ??= $vis->canSeeRecId($viewer, $recId);
        };

        return [
            'Recs'            => $this->smartGridRecs($kingdom_id, $park_id, $court_id, $caller_uid, $caller_token, $fresh),
            'OtherCourtLines' => $this->smartGridOtherCourtLines($kingdom_id, $park_id, $court_id, $caller_uid, $canSee),
            'CourtLines'      => $court_id > 0 ? $this->smartGridCourtLines($court_id, $caller_uid, $canSee) : [],
        ];
    }

    /**
     * Uncollapsed on purpose: getPendingRecommendations folds a cluster into its
     * oldest rec, which would hide the most-seconded one.
     */
    private function smartGridRecs(int $kingdom_id, int $park_id, int $court_id, int $caller_uid, string $caller_token, bool $fresh): array
    {
        $rawRecs = $this->scopedRecommendations($kingdom_id, $park_id, $caller_uid, $caller_token, $fresh);
        if ($rawRecs === []) {
            return [];
        }

        $kingdomRows = [];
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT kingdomaward_id FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdom_id = ' . $kingdom_id
        );
        if ($rs) {
            while ($rs->Next()) {
                $kingdomRows[(int)$rs->kingdomaward_id] = true;
            }
        }

        $usable = [];
        foreach ($rawRecs as $r) {
            if ((int)$r['Rank'] > 0
                && empty($r['AlreadyHas'])
                && empty($r['CoveredByMaster'])
                && isset($kingdomRows[(int)$r['KingdomAwardId']])) {
                $usable[(int)$r['RecommendationsId']] = $r;
            }
        }
        if ($usable === []) {
            return [];
        }

        $onThisCourt  = [];
        $onOtherCourt = [];
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ca.recommendations_id, ca.court_id, c.status AS court_status
               FROM ' . DB_PREFIX . 'court_award ca
               JOIN ' . DB_PREFIX . 'court c ON c.court_id = ca.court_id
              WHERE ca.recommendations_id IN (' . implode(',', array_keys($usable)) . ')
                AND ca.status != \'cancelled\''
        );
        if ($rs) {
            while ($rs->Next()) {
                if ((int)$rs->court_id === $court_id) {
                    $onThisCourt[(int)$rs->recommendations_id] = true;
                } elseif ($rs->court_status !== 'complete') {
                    $onOtherCourt[(int)$rs->recommendations_id] = true;
                }
            }
        }

        $rows = [];
        foreach ($usable as $id => $r) {
            if (!isset($onThisCourt[$id])) {
                $rows[] = [
                    'RecommendationsId' => $id,
                    'MundaneId'         => (int)$r['MundaneId'],
                    'KingdomAwardId'    => (int)$r['KingdomAwardId'],
                    'Rank'              => (int)$r['Rank'],
                    'SecondsCount'      => (int)($r['SecondsCount'] ?? 0),
                    'IsFallback'        => !empty($r['IsSnoozed']) || isset($onOtherCourt[$id]),
                    'DateRecommended'   => $r['DateRecommended'] ?? '',
                ];
            }
        }

        $recs = [];
        foreach (self::sortSmartGridRecs($rows) as $row) {
            unset($row['DateRecommended']);
            $recs[] = $row;
        }

        return $recs;
    }

    private function smartGridOtherCourtLines(int $kingdom_id, int $park_id, int $court_id, int $caller_uid, callable $canSee): array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ca.mundane_id, ca.kingdomaward_id, ca.recommendations_id,
                    IFNULL(rec.monarchy_only, 0) AS rec_monarchy_only,
                    c.court_id, c.park_id AS court_park_id, c.name AS court_name
               FROM ' . DB_PREFIX . 'court_award ca
               JOIN ' . DB_PREFIX . 'court c ON c.court_id = ca.court_id
               JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ca.kingdomaward_id
               LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id
               JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = ca.mundane_id
               LEFT JOIN ' . DB_PREFIX . 'recommendations rec ON rec.recommendations_id = ca.recommendations_id
              WHERE c.kingdom_id = ' . $kingdom_id . '
                AND c.status != \'complete\'
                AND ca.status != \'cancelled\'
                AND c.court_id != ' . $court_id . '
                AND ' . self::sqlEffectiveIsLadder() . ' = 1
                ' . ($park_id > 0 ? 'AND m.park_id = ' . $park_id : '') . '
              ORDER BY c.court_id, ca.court_award_id'
        );
        // Read out in full first: canManage and $canSee query through the same connection.
        $rows = [];
        if ($rs) {
            while ($rs->Next()) {
                $rows[] = [
                    'HiddenRecId'    => (int)$rs->rec_monarchy_only !== 0 ? (int)$rs->recommendations_id : 0,
                    'CourtParkId'    => (int)$rs->court_park_id,
                    'MundaneId'      => (int)$rs->mundane_id,
                    'KingdomAwardId' => (int)$rs->kingdomaward_id,
                    'CourtId'        => (int)$rs->court_id,
                    'CourtName'      => $rs->court_name,
                ];
            }
        }

        $manages = [];
        $lines   = [];
        foreach ($rows as $row) {
            $hiddenRecId = $row['HiddenRecId'];
            $courtParkId = $row['CourtParkId'];
            unset($row['HiddenRecId'], $row['CourtParkId']);
            $manages[$row['CourtId']] ??= (bool)$this->canManage($caller_uid, $kingdom_id, $courtParkId);
            if ($manages[$row['CourtId']] && ($hiddenRecId === 0 || $canSee($hiddenRecId))) {
                $lines[] = $row;
            }
        }

        return $lines;
    }

    private function smartGridCourtLines(int $court_id, int $caller_uid, callable $canSee): array
    {
        $lines = [];
        foreach ($this->getCourtAwards($court_id, $caller_uid) as $award) {
            if ($award['Status'] === 'cancelled') {
                continue;
            }
            $recId = $award['RecommendationsId'];
            if ($recId !== null && $award['RecMonarchyOnly'] && !$canSee($recId)) {
                $recId = null;
            }
            $lines[] = [
                'CourtAwardId'      => $award['CourtAwardId'],
                'MundaneId'         => $award['MundaneId'],
                'Persona'           => $award['Persona'],
                'AwardName'         => $award['AwardName'],
                'KingdomAwardId'    => $award['KingdomAwardId'],
                'Rank'              => $award['Rank'],
                'RecommendationsId' => $recId,
                'Status'            => $award['Status'],
            ];
        }

        return $lines;
    }

    // -----------------------------------------------------------------------
    // Recommendation → court map (for Recommendations Manager)
    // -----------------------------------------------------------------------

    /**
     * Map of recommendation_id => list of courts it currently sits on, scoped.
     * Used by the Recommendations Manager to show court badges and the court filter.
     *
     * SCOPE. Identical to getCourtList() for the same arguments, and it has to be:
     * a badge naming a court that is missing from the filter dropdown makes the
     * Court='court:N' filter unreachable for that row (and the CSV export inherits
     * the mismatch). A kingdom request therefore also defaults to the kingdom's own
     * courts; pass $include_park_courts = true — on BOTH calls — to see, and filter
     * by, recommendations already scheduled on a subordinate park's court.
     */
    public function getRecommendationCourtMap($kingdom_id, $park_id = 0, $include_park_courts = false)
    {
        if (!valid_id($kingdom_id)) {
            return [];
        }
        $scope = 'c.kingdom_id = ' . (int)$kingdom_id;
        if ($park_id > 0) {
            $scope .= ' AND c.park_id = ' . (int)$park_id;
        } elseif (!$include_park_courts) {
            $scope .= ' AND (c.park_id = 0 OR c.issued_by = \'kingdom\')';
        }

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ca.recommendations_id AS rid, ca.court_award_id, c.court_id, c.name, c.court_date, c.status,
                    ca.scroll_status, ca.regalia_status, ca.scroll_maker_id, ca.regalia_maker_id
               FROM ' . DB_PREFIX . 'court_award ca
               JOIN ' . DB_PREFIX . 'court c ON c.court_id = ca.court_id
              WHERE ca.recommendations_id > 0
                AND ca.status <> \'cancelled\'
                AND ' . $scope . '
              ORDER BY c.court_date IS NULL, c.court_date ASC, c.court_id ASC'
        );

        $map = [];
        if ($rs) {
            while ($rs->Next()) {
                $rid = (int)$rs->rid;
                $map[$rid][] = [
                    'CourtId'      => (int)$rs->court_id,
                    'CourtAwardId' => (int)$rs->court_award_id,
                    'Name'         => $rs->name,
                    'CourtDate'    => $rs->court_date,
                    'Status'       => $rs->status,
                    // Line tracking (Court::SCROLL_* / REGALIA_* values), so the Recs
                    // Manager badge can show whether the scroll / regalia is in hand.
                    'ScrollStatus'   => (int)$rs->scroll_status,
                    'RegaliaStatus'  => (int)$rs->regalia_status,
                    'ScrollMakerId'  => (int)$rs->scroll_maker_id,
                    'RegaliaMakerId' => (int)$rs->regalia_maker_id,
                ];
            }
        }
        return $map;
    }

    // -----------------------------------------------------------------------
    // Kingdom award list (for ad-hoc award modal)
    // -----------------------------------------------------------------------

    public function getKingdomAwardOptions($kingdom_id)
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ka.kingdomaward_id, IFNULL(ka.name, a.name) AS award_name,
                    ' . self::sqlEffectiveIsLadder() . ' AS is_ladder,
                    ' . self::SQL_EFFECTIVE_IS_TITLE . ' AS is_title,
                    a.peerage
             FROM ' . DB_PREFIX . 'kingdomaward ka
             LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id
             WHERE ka.kingdom_id = ' . (int)$kingdom_id . '
             ORDER BY award_name'
        );
        $options = [];
        if ($rs) {
            while ($rs->Next()) {
                $options[] = [
                    'KingdomAwardId' => (int)$rs->kingdomaward_id,
                    'AwardName'      => $rs->award_name,
                    'IsLadder'       => (bool)(int)$rs->is_ladder,
                    'IsTitle'        => (bool)((int)$rs->is_title === 1 || !in_array((string)$rs->peerage, ['', 'None'], true)),
                ];
            }
        }
        return $options;
    }

    // -----------------------------------------------------------------------
    // Upcoming events (for linking a court to an event)
    // -----------------------------------------------------------------------

    public function getUpcomingEvents($kingdom_id)
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT cd.event_calendardetail_id, e.name, cd.event_start
             FROM ' . DB_PREFIX . 'event_calendardetail cd
             LEFT JOIN ' . DB_PREFIX . 'event e ON e.event_id = cd.event_id
             WHERE e.kingdom_id = ' . (int)$kingdom_id . '
               AND cd.event_start >= DATE_SUB(NOW(), INTERVAL 7 DAY)
             ORDER BY cd.event_start
             LIMIT 50'
        );
        $events = [];
        if ($rs) {
            while ($rs->Next()) {
                $events[] = [
                    'EventCalendarDetailId' => (int)$rs->event_calendardetail_id,
                    'Name'                  => $rs->name,
                    'EventStart'            => $rs->event_start,
                ];
            }
        }
        return $events;
    }

    /**
     * The single definition of the tracking statuses, in display order:
     * ['scroll' => [['value','label','hint','group','needsMaker','finished'], ...],
     * 'regalia' => [...]]. needsMaker: an item in this status wants an artisan; finished: it counts
     * as done for the line. Everything that lists, validates or groups a status derives from this.
     */
    public static function trackingStatusDefinitions(): array
    {
        $pending    = ['value' => self::SCROLL_PENDING, 'label' => 'Pending', 'hint' => 'Needed — nobody has it yet', 'group' => 'pending', 'needsMaker' => true, 'finished' => false];
        $print      = ['value' => self::SCROLL_SCROLLERY, 'label' => 'Scrollery Print', 'hint' => 'Goes in the bulk print', 'group' => 'print', 'needsMaker' => false, 'finished' => false];
        $assigned   = ['value' => self::SCROLL_ASSIGNED, 'label' => 'Assigned', 'hint' => 'An artisan has agreed to make it', 'group' => 'assigned', 'needsMaker' => true, 'finished' => false];
        $inProgress = ['value' => self::SCROLL_IN_PROGRESS, 'label' => 'In Progress', 'hint' => 'Being made', 'group' => 'inprogress', 'needsMaker' => true, 'finished' => false];
        $complete   = ['value' => self::SCROLL_COMPLETE, 'label' => 'Complete', 'hint' => '', 'group' => 'done', 'needsMaker' => false, 'finished' => true];
        $notNeeded  = ['value' => self::SCROLL_NOT_NEEDED, 'label' => 'Not Needed', 'hint' => "This line doesn't get one", 'group' => 'notneeded', 'needsMaker' => false, 'finished' => true];
        return [
            'scroll'  => [$pending, $print, $assigned, $inProgress, $complete, $notNeeded],
            'regalia' => [$pending, $assigned, $inProgress, $complete, $notNeeded],
        ];
    }

    /** Status values a tracking type accepts; [] for an unknown type. */
    public function allowedTrackingStatuses($type)
    {
        $defs = self::trackingStatusDefinitions();
        if (!is_string($type) || !isset($defs[$type])) {
            return [];
        }
        return array_column($defs[$type], 'value');
    }

    /**
     * Explicit, optimistic-locked write of a line's scroll_status/regalia_status.
     * Scrollery Print (scroll 3) is printed by the system, so any assigned
     * scroll maker is cleared with it.
     */
    public function setAwardTrackingStatus($courtAwardId, $type, $status, $rowVersion)
    {
        $status = (int)$status;
        if (!in_array($status, $this->allowedTrackingStatuses($type), true)) {
            return ['status' => 1, 'error' => 'Invalid type or status'];
        }
        $id = (int)$courtAwardId;

        $sets = $type . '_status = ' . $status . ', row_version = row_version + 1';
        if ($type === 'scroll' && $status === self::SCROLL_SCROLLERY) {
            $sets .= ', scroll_maker_id = NULL';
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'UPDATE ' . DB_PREFIX . 'court_award SET ' . $sets
            . ' WHERE court_award_id = ' . $id . ' AND row_version = ' . (int)$rowVersion
        );
        if ($rs && $rs->Size() == 1) {
            if ($type === 'regalia') {
                // Complete or Not Needed ends the maker's measurement access; moving
                // off it never restores it.
                $this->endRegaliaAccess([$id]);
            }
            return ['status' => 0, 'newStatus' => $status, 'RowVersion' => (int)$rowVersion + 1];
        }

        // 0 rows: either the line is gone or someone else moved its row_version.
        $this->db->Clear();
        $chk = $this->db->DataSet('SELECT court_award_id FROM ' . DB_PREFIX . 'court_award WHERE court_award_id = ' . $id);
        if (!$chk || !$chk->Next()) {
            return ['status' => 1, 'error' => 'Award not found'];
        }
        return ['status' => 9, 'stale' => true];
    }

    /**
     * Flip printed Scrollery lines (scroll_status 3) to Complete. Each line is
     * its own guarded UPDATE (this court, still 3, row_version as the client
     * saw it), so a chip a peer changed mid-print is left alone and reported
     * in Stale.
     *
     * The posted list is a request: elements that are not arrays are ignored, a
     * repeated id keeps its first entry (so a line is completed, and its
     * row_version bumped, at most once), and the list is capped at
     * Scroll::MAX_PRINT_RUN, the most one print run can hold. Ids past the cap
     * are neither completed nor reported as stale.
     *
     * Only lines the print log shows printed at or after $runStart (the stamp
     * scrollery_print_plan handed out) are completed: the run's bar opens before
     * anything has printed, and an unprinted line must not be marked done. With
     * $dryRun nothing is written; the answer is just Printed and NotPrinted.
     *
     * @param array $lines [['CourtAwardId' => int, 'RowVersion' => int], ...]
     * @return array status 1 + error for a bad stamp, else Completed, Stale,
     *               NotPrinted (and Printed on a dry run)
     */
    public function completePrintedScrolls($courtId, array $lines, string $runStart = '', bool $dryRun = false)
    {
        $d = DateTime::createFromFormat('Y-m-d H:i:s', $runStart);
        if (!$d || $d->format('Y-m-d H:i:s') !== $runStart) {
            return ['status' => 1, 'error' => 'This print run has no start time. Print the scrolls again.'];
        }
        $ids = [];
        foreach ($lines as $line) {
            if (is_array($line) && (int)($line['CourtAwardId'] ?? 0) > 0) {
                $ids[] = (int)$line['CourtAwardId'];
            }
        }
        $printed    = Ork3::$Lib->scrollprintlog->PrintedSince($ids, $runStart, (int)$courtId);
        $notPrinted = array_values(array_diff(array_unique($ids), $printed));
        if ($dryRun) {
            return ['status' => 0, 'Printed' => $printed, 'NotPrinted' => $notPrinted];
        }
        $printedSet = array_flip($printed);
        $lines = array_values(array_filter($lines, static function ($line) use ($printedSet) {
            return is_array($line) && isset($printedSet[(int)($line['CourtAwardId'] ?? 0)]);
        }));
        if ($lines === []) {
            return ['status' => 0, 'Completed' => [], 'Stale' => [], 'NotPrinted' => $notPrinted];
        }

        $run = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }
            $id = (int)($line['CourtAwardId'] ?? 0);
            if (isset($run[$id])) {
                continue;
            }
            if (count($run) >= Scroll::MAX_PRINT_RUN) {
                break;
            }
            $run[$id] = (int)($line['RowVersion'] ?? 0);
        }

        $completed = [];
        $stale     = [];
        foreach ($run as $id => $rowVersion) {
            $this->db->Clear();
            $rs = $this->db->DataSet(
                'UPDATE ' . DB_PREFIX . 'court_award
                    SET scroll_status = ' . self::SCROLL_COMPLETE . ', row_version = row_version + 1
                  WHERE court_award_id = ' . $id . '
                    AND court_id = ' . (int)$courtId . '
                    AND scroll_status = ' . self::SCROLL_SCROLLERY . '
                    AND row_version = ' . $rowVersion
            );
            if ($rs && $rs->Size() == 1) {
                $completed[] = $id;
            } else {
                $stale[] = $id;
            }
        }
        return ['status' => 0, 'Completed' => $completed, 'Stale' => $stale, 'NotPrinted' => $notPrinted];
    }
    // -----------------------------------------------------------------------
    // Court Report (public, read-only) — see docs/superpowers/specs/2026-05-28-court-report-design.md
    // -----------------------------------------------------------------------

    /**
     * Was this court dated before today? Such a court may have been held in a
     * Legend's lifetime and typed up after, so it may credit them as giver. An
     * undated court counts as today, as it does when finalized.
     */
    private function courtHeldBeforeToday($court_id)
    {
        $this->db->Clear();
        $r = $this->db->DataSet('SELECT court_date FROM ' . DB_PREFIX . 'court WHERE court_id = ' . (int)$court_id . ' LIMIT 1');
        return ($r && $r->Next()) ? $this->dateBeforeToday($r->court_date) : false;
    }

    /** The rule for courtHeldBeforeToday, given a court_date already in hand. */
    private function dateBeforeToday($date)
    {
        $date = $this->validDate((string)$date);
        return $date !== null && $date < date('Y-m-d');
    }

    /**
     * Validate a Y-m-d date string; return it if valid, else null.
     *
     * checkdate() is part of the contract, not decoration. Under this codebase's
     * non-strict sql_mode a malformed court date is stored as '0000-00-00', which
     * is shaped like a date and is TRUTHY in PHP — so it survived
     * commitStagedAward's `?: date('Y-m-d')` fallback, became the awarded date on
     * a player's permanent record and the key the ledger duplicate guard matches
     * on, and printed as "December 31, 1969" on the login-free Court Report. A
     * string that merely matches the pattern is not a date.
     */
    private function validDate($d)
    {
        if (!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
            return null;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $d : null;
    }

    /**
     * Resolve the heading/scope for a court report request.
     * Park scope ($park_id > 0): the park's name, plus its owning kingdom when the
     * caller did not already supply one. Kingdom scope: the kingdom's name.
     * Returns ['Name' => string, 'KingdomId' => int]; Name is '' and KingdomId is
     * echoed back unchanged when the row does not exist.
     */
    public function getCourtReportScope($kingdom_id, $park_id)
    {
        $kingdom_id = (int)$kingdom_id;
        $park_id    = (int)$park_id;
        $name       = '';

        if ($park_id > 0) {
            $this->db->Clear();
            $r = $this->db->DataSet(
                'SELECT name, kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $park_id . ' LIMIT 1'
            );
            if ($r && $r->Next()) {
                $name = $r->name;
                if (!$kingdom_id) {
                    $kingdom_id = (int)$r->kingdom_id;
                }
            }
        } else {
            $this->db->Clear();
            $r = $this->db->DataSet(
                'SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $kingdom_id . ' LIMIT 1'
            );
            if ($r && $r->Next()) {
                $name = $r->name;
            }
        }

        return ['Name' => $name, 'KingdomId' => $kingdom_id];
    }

    /**
     * COMPLETE courts in [$from_date, $until_date] (inclusive on court_date) that
     * have at least one award with status='given'.
     *   Kingdom report ($kingdom_id set, $park_id = 0): courts in that kingdom.
     *   Park report ($park_id set): courts owned by the park OR any court holding a
     *     given award whose recipient's home park is $park_id.
     *
     * c.status = 'complete' is required (ork_court.status enum is
     * draft|published|complete). This report is served without a login, and a line
     * on a DRAFT or PUBLISHED court can already read 'given' — reconcileGrantForRecommendation
     * flips one whenever an officer grants that recommendation from the Recs
     * Manager with "Grant & Leave on Court". Without this filter, a draft court
     * planned for a future date published its honors — and its date — publicly
     * before the ceremony was held.
     *
     * A court line whose linked ork_awards row has been REVOKED is excluded, using
     * the same predicate ledgerAlreadyHasHonor applies. Revoking is the routine
     * correction for an honor granted in error; without this the login-free report
     * kept presenting it as a real honor indefinitely, contradicting the
     * recipient's own profile.
     */
    public function getCourtReportList($kingdom_id, $park_id, $from_date, $until_date)
    {
        $from  = $this->validDate($from_date)  ?? date('Y-m-d', strtotime('-6 months'));
        $until = $this->validDate($until_date) ?? date('Y-m-d');
        $kingdom_id = (int)$kingdom_id;
        $park_id    = (int)$park_id;

        if ($park_id > 0) {
            // Park scope: GivenCount counts the given awards on each court that are
            // relevant to this park (park-owned courts → all; kingdom courts → only
            // park-home recipients). The detail page shows the full court, so its
            // award count can legitimately exceed a kingdom court's list GivenCount.
            $scopeJoin  = ' LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = ca.mundane_id';
            $scopeWhere = '(c.park_id = ' . $park_id . ' OR m.park_id = ' . $park_id . ')';
        } else {
            $scopeJoin  = '';
            $scopeWhere = 'c.kingdom_id = ' . $kingdom_id;
        }

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT c.court_id, c.name, c.court_date, c.park_id, c.kingdom_id,
                    e.name AS event_name, p.name AS park_name,
                    COUNT(DISTINCT ca.court_award_id) AS given_count
             FROM ' . DB_PREFIX . 'court c
             JOIN ' . DB_PREFIX . 'court_award ca
                    ON ca.court_id = c.court_id AND ca.status = \'given\'
                   AND NOT EXISTS (
                       SELECT 1 FROM ' . DB_PREFIX . 'awards oa
                        WHERE oa.awards_id = ca.award_id AND oa.revoked = 1
                   )' . $scopeJoin . '
             LEFT JOIN ' . DB_PREFIX . 'event_calendardetail cd
                    ON cd.event_calendardetail_id = c.event_calendardetail_id
             LEFT JOIN ' . DB_PREFIX . 'event e ON e.event_id = cd.event_id
             LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = c.park_id
             WHERE c.court_date BETWEEN \'' . $from . '\' AND \'' . $until . '\'
               AND c.status = \'complete\'
               AND ' . $scopeWhere . '
             GROUP BY c.court_id
             ORDER BY c.court_date DESC, c.court_id DESC'
        );

        $list = [];
        if ($rs) {
            while ($rs->Next()) {
                $list[] = [
                    'CourtId'    => (int)$rs->court_id,
                    'Name'       => $rs->name,
                    'CourtDate'  => $rs->court_date,
                    'ParkId'     => (int)$rs->park_id,
                    'KingdomId'  => (int)$rs->kingdom_id,
                    'ParkName'   => $rs->park_name,
                    'EventName'  => $rs->event_name,
                    'GivenCount' => (int)$rs->given_count,
                ];
            }
        }
        return $list;
    }

    /**
     * One court's header plus its status='given' awards (public fields only) with
     * artisans batch-loaded. Returns null if the court does not exist OR has not
     * been finalized (c.status != 'complete') — the ceremony has not happened, so
     * there is nothing to publish; callers (controller.Reports::court) redirect on
     * null. Same reasoning as getCourtReportList, including the revoked-award
     * exclusion.
     *
     * Each row also carries the GIVER captured at stage time
     * (given_by_mundane_id + persona). A court record exists to attest who
     * received, what was conferred, and who conferred it; the scroll and regalia
     * makers were credited here while the giver — the one thing a herald checks
     * years later — was not even selected.
     */
    public function getCourtReportDetail($court_id)
    {
        $court_id = (int)$court_id;

        $this->db->Clear();
        $hr = $this->db->DataSet(
            'SELECT c.court_id, c.kingdom_id, c.park_id, c.name, c.court_date,
                    e.name AS event_name, p.name AS park_name, k.name AS kingdom_name
             FROM ' . DB_PREFIX . 'court c
             LEFT JOIN ' . DB_PREFIX . 'event_calendardetail cd
                    ON cd.event_calendardetail_id = c.event_calendardetail_id
             LEFT JOIN ' . DB_PREFIX . 'event e ON e.event_id = cd.event_id
             LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = c.park_id
             LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = c.kingdom_id
             WHERE c.court_id = ' . (int)$court_id . '
               AND c.status = \'complete\' LIMIT 1'
        );
        if (!$hr || !$hr->Next()) {
            return null;
        }

        $court = [
            'CourtId'     => (int)$hr->court_id,
            'KingdomId'   => (int)$hr->kingdom_id,
            'ParkId'      => (int)$hr->park_id,
            'Name'        => $hr->name,
            'CourtDate'   => $hr->court_date,
            'EventName'   => $hr->event_name,
            'ParkName'    => $hr->park_name,
            'KingdomName' => $hr->kingdom_name,
        ];

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ca.court_award_id, ca.mundane_id, ca.rank, ca.public_comment,
                    rec.reason AS rec_reason, IFNULL(rec.monarchy_only, 0) AS rec_monarchy_only,
                    ca.given_by_mundane_id,
                    m.persona, p.abbreviation AS park_abbrev,
                    IFNULL(ka.name, a.name) AS award_name,
                    ' . self::sqlEffectiveIsLadder() . ' AS is_ladder,
                    gb.persona AS given_by_persona,
                    sm.persona AS scroll_maker_persona, rm.persona AS regalia_maker_persona
             FROM ' . DB_PREFIX . 'court_award ca
             LEFT JOIN ' . DB_PREFIX . 'mundane m  ON m.mundane_id       = ca.mundane_id
             LEFT JOIN ' . DB_PREFIX . 'park p     ON p.park_id          = m.park_id
             LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ca.kingdomaward_id
             LEFT JOIN ' . DB_PREFIX . 'award a    ON a.award_id         = ka.award_id
             LEFT JOIN ' . DB_PREFIX . 'mundane gb ON gb.mundane_id      = ca.given_by_mundane_id
             LEFT JOIN ' . DB_PREFIX . 'mundane sm ON sm.mundane_id      = ca.scroll_maker_id
             LEFT JOIN ' . DB_PREFIX . 'mundane rm ON rm.mundane_id      = ca.regalia_maker_id
             LEFT JOIN ' . DB_PREFIX . 'recommendations rec ON rec.recommendations_id = ca.recommendations_id
             WHERE ca.court_id = ' . (int)$court_id . ' AND ca.status = \'given\'
               AND NOT EXISTS (
                   SELECT 1 FROM ' . DB_PREFIX . 'awards oa
                    WHERE oa.awards_id = ca.award_id AND oa.revoked = 1
               )
             ORDER BY ca.sort_order, ca.court_award_id'
        );

        $awards = [];
        if ($rs) {
            while ($rs->Next()) {
                $awards[(int)$rs->court_award_id] = [
                    'CourtAwardId'        => (int)$rs->court_award_id,
                    'MundaneId'           => (int)$rs->mundane_id,
                    'Persona'             => $rs->persona,
                    'ParkAbbrev'          => $rs->park_abbrev ?? '',
                    'AwardName'           => $rs->award_name,
                    'IsLadder'            => (bool)(int)$rs->is_ladder,
                    'Rank'                => (int)$rs->rank,
                    // Login-free page: through the citation gate at read time, so rows
                    // finalized before the gate existed are covered too.
                    'PublicComment'       => self::publishable_citation((string)($rs->public_comment ?? ''), (string)($rs->rec_reason ?? ''), (int)$rs->rec_monarchy_only !== 0),
                    'GivenByMundaneId'    => $rs->given_by_mundane_id ? (int)$rs->given_by_mundane_id : 0,
                    'GivenByPersona'      => $rs->given_by_persona ?? '',
                    'ScrollMakerPersona'  => $rs->scroll_maker_persona ?? '',
                    'RegaliaMakerPersona' => $rs->regalia_maker_persona ?? '',
                    'Artisans'            => [],
                ];
            }
        }

        if (!empty($awards)) {
            $ids = implode(',', array_keys($awards));
            $this->db->Clear();
            $ars = $this->db->DataSet(
                'SELECT caa.court_award_id, caa.mundane_id, caa.contribution, m.persona
                 FROM ' . DB_PREFIX . 'court_award_artisan caa
                 LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = caa.mundane_id
                 WHERE caa.court_award_id IN (' . $ids . ')
                 ORDER BY caa.court_award_artisan_id'
            );
            if ($ars) {
                while ($ars->Next()) {
                    $cid = (int)$ars->court_award_id;
                    if (isset($awards[$cid])) {
                        $awards[$cid]['Artisans'][] = [
                            'MundaneId'    => (int)$ars->mundane_id,
                            'Persona'      => $ars->persona,
                            'Contribution' => $ars->contribution,
                        ];
                    }
                }
            }
        }

        return ['Court' => $court, 'Awards' => array_values($awards)];
    }

    /**
     * Published courts in this scope with nothing recorded yet — the silence
     * failure mode of the print-and-catch-up workflow (spec 0.5).
     *
     * Includes undated courts: an undated court is the exact case that stamps
     * every award with the catch-up day, so it must never be invisible here.
     */
    public function getUnrecordedCourts($kingdom_id, $park_id = 0)
    {
        $kingdom_id = (int)$kingdom_id;
        $park_id    = (int)$park_id;
        if (!valid_id($kingdom_id)) {
            return [];
        }

        // Mirror getCourtList's scoping exactly. Filtering kingdom context on
        // kingdom_id alone leaked every park's courts onto the kingdom list —
        // a banner about courts not on the page, and a notification fired at
        // every park recorder in the kingdom whenever one kingdom officer
        // opened the planner.
        $scope = $park_id > 0
            ? 'c.park_id = ' . $park_id
            : 'c.kingdom_id = ' . $kingdom_id . ' AND c.park_id = 0';

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT c.court_id, c.name, c.court_date, c.park_id, c.recorder_mundane_id,
                    CASE WHEN c.court_date IS NULL OR c.court_date = \'0000-00-00\'
                         THEN 0 ELSE DATEDIFF(CURDATE(), c.court_date) END AS days_since
               FROM ' . DB_PREFIX . 'court c
              WHERE c.status = \'published\'
                AND ' . $scope . '
                AND (c.court_date IS NULL OR c.court_date = \'0000-00-00\' OR c.court_date < CURDATE())
                AND NOT EXISTS (
                    SELECT 1 FROM ' . DB_PREFIX . 'court_award ca
                     WHERE ca.court_id = c.court_id
                       AND ca.status IN (\'staged\', \'given\')
                )
              ORDER BY c.court_date IS NULL DESC, c.court_date ASC'
        );

        $out = [];
        if ($rs) {
            while ($rs->Next()) {
                $out[] = [
                    'CourtId'   => (int)$rs->court_id,
                    'Name'      => $rs->name,
                    'CourtDate' => $rs->court_date,
                    'ParkId'    => (int)$rs->park_id,
                    'DaysSince' => (int)$rs->days_since,
                    'RecorderMundaneId' => (int)$rs->recorder_mundane_id,
                ];
            }
        }

        return $out;
    }

    /**
     * Courts in this scope that were STARTED and then stalled: grants marked live
     * but never finalized.
     *
     * getUnrecordedCourts covers only the all-or-nothing case (its NOT EXISTS
     * disqualifies a court the moment one row is staged), which misses the
     * likeliest real failure — twelve of twenty awards marked Given and Complete
     * Court never pressed. Those rows sit 'staged' forever: they never reach
     * ork_awards and never appear on the public report, and nothing tells anyone.
     *
     * Deliberately a SEPARATE method rather than a broadening of
     * getUnrecordedCourts, whose contract ("nothing recorded at all") is asserted
     * by CourtThread0Test and is what the court-list banner is worded for.
     *
     * Draft courts count here: a court can be run off a draft agenda, and its
     * staged rows are just as invisible. A grace period keeps the sweep off a
     * court that is being recorded right now.
     */
    public function getStalledCourts($kingdom_id, $park_id = 0, $grace_days = 3)
    {
        $kingdom_id = (int)$kingdom_id;
        $park_id    = (int)$park_id;
        if (!valid_id($kingdom_id)) {
            return [];
        }

        // Mirror getCourtList's / getUnrecordedCourts' scoping exactly.
        $scope = $park_id > 0
            ? 'c.park_id = ' . $park_id
            : 'c.kingdom_id = ' . $kingdom_id . ' AND c.park_id = 0';

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT c.court_id, c.name, c.court_date, c.park_id, c.status,
                    c.recorder_mundane_id,
                    (SELECT COUNT(*) FROM ' . DB_PREFIX . 'court_award sca
                      WHERE sca.court_id = c.court_id AND sca.status = \'staged\') AS staged_count,
                    CASE WHEN c.court_date IS NULL OR c.court_date = \'0000-00-00\'
                         THEN 0 ELSE DATEDIFF(CURDATE(), c.court_date) END AS days_since
               FROM ' . DB_PREFIX . 'court c
              WHERE c.status IN (\'published\', \'draft\')
                AND ' . $scope . '
                AND (c.court_date IS NULL OR c.court_date = \'0000-00-00\'
                     OR c.court_date <= DATE_SUB(CURDATE(), INTERVAL ' . (int)$grace_days . ' DAY))
                AND EXISTS (
                    SELECT 1 FROM ' . DB_PREFIX . 'court_award ca
                     WHERE ca.court_id = c.court_id
                       AND ca.status = \'staged\'
                )
              ORDER BY c.court_date IS NULL DESC, c.court_date ASC'
        );

        $out = [];
        if ($rs) {
            while ($rs->Next()) {
                $out[] = [
                    'CourtId'           => (int)$rs->court_id,
                    'Name'              => $rs->name,
                    'CourtDate'         => $rs->court_date,
                    'ParkId'            => (int)$rs->park_id,
                    'Status'            => $rs->status,
                    'StagedCount'       => (int)$rs->staged_count,
                    'DaysSince'         => (int)$rs->days_since,
                    'RecorderMundaneId' => (int)$rs->recorder_mundane_id,
                ];
            }
        }

        return $out;
    }

    /**
     * Officers seated in this scope who can manage its courts — the fallback
     * audience when a court has no recorder. Mirrors canManage's officer branch;
     * kingdom/park EDITORS are not enumerable from here (that lives in the
     * authorization ORM), and the seats below are the ones Corpora makes
     * responsible for recording anyway.
     */
    private function getScopeManagerIds($kingdom_id, $park_id = 0)
    {
        $kingdom_id = (int)$kingdom_id;
        $park_id    = (int)$park_id;
        $scope      = $park_id > 0
            ? '(o.park_id = ' . $park_id . ' OR o.park_id = 0)'
            : 'o.park_id = 0';

        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT DISTINCT o.mundane_id
               FROM ' . DB_PREFIX . 'officer o
              WHERE o.kingdom_id = ' . $kingdom_id . '
                AND ' . $scope . '
                AND o.role IN (\'Monarch\', \'Regent\', \'Prime Minister\')
                AND o.mundane_id > 0'
        );

        $ids = [];
        if ($rs) {
            while ($rs->Next()) {
                $ids[] = (int)$rs->mundane_id;
            }
        }
        return $ids;
    }

    /**
     * One notification per court needing attention, addressed to its recorder.
     * Non-blocking: a notification failure never affects court state.
     *
     * At most one notification per court per recipient per day — a reload of the
     * court list must not spam the recorder with a duplicate every time it loads.
     *
     * Two distinct situations, worded differently because the officer's next
     * action differs: a court with NOTHING recorded needs the whole packet typed
     * up, while a court with staged grants needs one button pressed to commit
     * honors the recipients do not yet hold.
     *
     * $unrecorded lets the caller hand over a list it has already fetched;
     * controller.Court::list needs it for the page banner and used to pay for the
     * identical correlated-subquery scan twice per request.
     *
     * A court with no recorder resolved is no longer skipped in silence — a
     * kingdom with a vacant Prime Minister seat was told nothing at all. It falls
     * back to every officer who can manage the scope.
     */
    public function notifyUnrecordedCourts($kingdom_id, $park_id = 0, $unrecorded = null)
    {
        $courts = is_array($unrecorded) ? $unrecorded : $this->getUnrecordedCourts($kingdom_id, $park_id);
        $sent   = 0;
        $fallback = null;

        foreach ($courts as $c) {
            $sent += $this->notifyCourtNeedsRecording(
                $kingdom_id,
                $park_id,
                $c,
                'Court "' . $c['Name'] . '" has not been recorded yet.',
                $fallback
            );
        }

        // Started-but-never-finalized courts: the awards are marked but still are
        // not on anyone's record. Disjoint from the list above by construction —
        // getUnrecordedCourts requires that no row is staged.
        foreach ($this->getStalledCourts($kingdom_id, $park_id) as $c) {
            $n = (int)$c['StagedCount'];
            $sent += $this->notifyCourtNeedsRecording(
                $kingdom_id,
                $park_id,
                $c,
                'Court "' . $c['Name'] . '" has ' . $n . ' grant' . ($n === 1 ? '' : 's')
                    . ' marked but never finalized — they are not on the recipients\' records yet.',
                $fallback
            );
        }

        return $sent;
    }

    /**
     * Send one court-needs-recording notification, to the court's recorder or —
     * when the seat is empty — to every officer who can manage the scope.
     * $fallback caches the fallback roster across a sweep. Returns the number sent.
     */
    private function notifyCourtNeedsRecording($kingdom_id, $park_id, array $court, $message, &$fallback)
    {
        $recorder = (int)($court['RecorderMundaneId'] ?? 0);
        if ($recorder > 0) {
            $recipients = [$recorder];
        } else {
            if ($fallback === null) {
                $fallback = $this->getScopeManagerIds($kingdom_id, $park_id);
            }
            $recipients = $fallback;
        }
        if (!$recipients) {
            return 0;
        }

        // This app has no clean URLs, and the notification bell emits the
        // stored link verbatim into href — a bare 'Court/detail/2' resolves
        // to /orkui/Court/detail/2 and 404s. Store the routed absolute URL.
        // Guarded exactly as class.Notification.php:126 does, for the
        // non-web contexts that never define UIR.
        $link = (defined('UIR') ? UIR : '') . 'Court/detail/' . (int)$court['CourtId'];
        $sent = 0;

        foreach ($recipients as $uid) {
            $uid = (int)$uid;
            if ($uid <= 0) {
                continue;
            }

            $this->db->Clear();
            $existing = $this->db->DataSet(
                'SELECT 1 FROM ' . DB_PREFIX . 'notification
                  WHERE mundane_id = ' . $uid . '
                    AND type = \'court_awaiting_record\'
                    AND link = \'' . $this->esc($link) . '\'
                    AND DATE(created_at) = CURDATE()
                  LIMIT 1'
            );
            if ($existing && $existing->Next()) {
                continue;
            }

            try {
                // Add() returns 0 for a Legend, who is skipped, so only count real sends.
                $sent += (int)Ork3::$Lib->notification->Add($uid, 'court_awaiting_record', $message, $link);
            } catch (\Throwable $e) {
                // Non-blocking by design.
            }
        }

        return $sent;
    }

    /**
     * Presence roster cache (S5). GhettoCache's lifetime API is inverted: the TTL
     * is captured on the matching get(), which arms the following cache() write,
     * so the two are always used as a pair.
     */
    public function presenceGet($call, $key, $ttl)
    {
        return Ork3::$Lib->ghettocache->get($call, $key, $ttl);
    }

    public function presencePut($call, $key, $value)
    {
        return Ork3::$Lib->ghettocache->cache($call, $key, $value);
    }
}
