<?php

class ArtsSciences extends Ork3
{
    // F16: per-request cache of read_guild_ladder_history results, keyed by (mundane-id set, award-id
    // set). F14: per-request cache of build_entry_results bundles, keyed by competition_id.
    // Both live for a single request only; any write path clears the results cache before returning.
    private $ladder_history_memo = [];
    private $results_memo = [];

    public function __construct()
    {
        parent::__construct();
        $this->Competition  = new yapo($this->db, DB_PREFIX . 'as_competition');
        $this->Taxonomy     = new yapo($this->db, DB_PREFIX . 'as_taxonomy');
        $this->Criterion    = new yapo($this->db, DB_PREFIX . 'as_criterion');
        $this->Participant  = new yapo($this->db, DB_PREFIX . 'as_participant');
        $this->Judge        = new yapo($this->db, DB_PREFIX . 'as_judge');
        $this->Entry        = new yapo($this->db, DB_PREFIX . 'as_entry');
        $this->Score        = new yapo($this->db, DB_PREFIX . 'as_score');
        $this->Award        = new yapo($this->db, DB_PREFIX . 'as_award');
        $this->PresetTax    = new yapo($this->db, DB_PREFIX . 'as_preset_taxonomy');
        $this->PresetAward  = new yapo($this->db, DB_PREFIX . 'as_preset_award');
    }

    // ------------------------------------------------------------------
    // Auth
    // ------------------------------------------------------------------

    /**
     * Combine a competition_date (Y-m-d) plus three time-of-day strings (H:i)
     * into the four normalized DATETIME fields used by the schema.
     * Inputs (all optional, falsy = null):
     *   $req['CompetitionDate']  Y-m-d
     *   $req['EntriesDueAt']     Y-m-d H:i  OR  H:i (combined with CompetitionDate)
     *   $req['JudgingStartsAt']  same
     *   $req['JudgingEndsAt']    same
     * $existing is the row's current values (used so partial updates keep what's already set).
     */
    private function build_competition_datetimes($req, $existing = [])
    {
        $out = [
            'competition_date'  => $existing['competition_date']  ?? null,
            'entries_due_at'    => $existing['entries_due_at']    ?? null,
            'judging_starts_at' => $existing['judging_starts_at'] ?? null,
            'judging_ends_at'   => $existing['judging_ends_at']   ?? null,
        ];
        if (array_key_exists('CompetitionDate', $req)) {
            $d = trim((string)$req['CompetitionDate']);
            $out['competition_date'] = $d !== '' ? substr($d, 0, 10) : null;
        }
        $date_for_combining = $out['competition_date'];
        $time_only = [];
        foreach ([
            'EntriesDueAt'    => 'entries_due_at',
            'JudgingStartsAt' => 'judging_starts_at',
            'JudgingEndsAt'   => 'judging_ends_at',
        ] as $reqKey => $col) {
            if (!array_key_exists($reqKey, $req)) {
                continue;
            }
            $val = trim((string)$req[$reqKey]);
            if ($val === '') {
                $out[$col] = null;
                continue;
            }
            // Already a full DATETIME?
            if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $val)) {
                $out[$col] = str_replace('T', ' ', substr($val, 0, 16)) . ':00';
                continue;
            }
            // Just H:i — combine with the competition date.
            if (preg_match('/^(\d{1,2}):(\d{2})/', $val, $m) && $date_for_combining) {
                $out[$col] = sprintf('%s %02d:%02d:00', $date_for_combining, (int)$m[1], (int)$m[2]);
                $time_only[$col] = true;
                continue;
            }
            $out[$col] = null;
        }
        // The form collects one date and three clock times, so a window that crosses midnight
        // arrives with every time on the same day. Judging that "ends" at or before it starts ends
        // the next day; a deadline more than half a day after judging starts belongs to the evening
        // before (judging at 12:15 AM, entries due 11:45 PM).
        $start = $out['judging_starts_at'];
        if ($start) {
            if (isset($time_only['judging_ends_at']) && strtotime($out['judging_ends_at']) <= strtotime($start)) {
                $out['judging_ends_at'] = date('Y-m-d H:i:s', strtotime($out['judging_ends_at'] . ' +1 day'));
            }
            if (isset($time_only['entries_due_at']) && strtotime($out['entries_due_at']) - strtotime($start) > 12 * 3600) {
                $out['entries_due_at'] = date('Y-m-d H:i:s', strtotime($out['entries_due_at'] . ' -1 day'));
            }
        }
        return $out;
    }

    // A clock time without a competition date has nowhere to be stored. Say so instead of dropping it.
    private function times_need_a_date($req, $dates)
    {
        if (!empty($dates['competition_date'])) {
            return false;
        }
        foreach (['EntriesDueAt', 'JudgingStartsAt', 'JudgingEndsAt'] as $k) {
            if (preg_match('/^\d{1,2}:\d{2}/', trim((string)($req[$k] ?? '')))) {
                return true;
            }
        }
        return false;
    }

    // Competition times are the clock at the event site, and the ORK stores no time zone for a
    // kingdom, park or event. Comparing them with the server's clock locked judges out early or late
    // everywhere outside US Central. So the clock only refuses what is outside the window in EVERY
    // time zone (UTC+14 is the first to reach a wall-clock time, UTC-12 the last). Within that, the
    // competition's status, which an officer sets, decides.
    private function not_yet_anywhere($wall_time)
    {
        return $wall_time && time() < strtotime(substr((string)$wall_time, 0, 19) . ' +14:00');
    }

    private function past_everywhere($wall_time)
    {
        return $wall_time && time() > strtotime(substr((string)$wall_time, 0, 19) . ' -12:00');
    }

    private function check_auth($Token, $CompetitionId = null)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($Token);
        if (!valid_id($mundane_id)) {
            return false;
        }
        if (!valid_id($CompetitionId)) {
            return false;
        }
        $this->Competition->clear();
        $this->Competition->competition_id = (int)$CompetitionId;
        if (!$this->Competition->find()) {
            return false;
        }
        if (valid_id($this->Competition->kingdom_id)) {
            return Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $this->Competition->kingdom_id, AUTH_EDIT);
        }
        if (valid_id($this->Competition->park_id)) {
            return Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $this->Competition->park_id, AUTH_EDIT);
        }
        return false;
    }

    private function is_judge($mundane_id, $competition_id)
    {
        if (!valid_id($mundane_id) || !valid_id($competition_id)) {
            return false;
        }
        $cid = (int)$competition_id;
        $mid = (int)$mundane_id;
        $this->db->Clear();
        $row = $this->db->query("SELECT judge_id FROM " . DB_PREFIX . "as_judge WHERE competition_id = $cid AND mundane_id = $mid LIMIT 1");
        return ($row && $row->size() > 0);
    }

    // Resolve a caller's relationship to a competition in one place:
    //   mundane_id : the authenticated caller (0 = anonymous / not logged in)
    //   is_admin   : holds AUTH_EDIT over the competition's kingdom
    //   is_judge   : is a seated judge on this competition
    //   privileged : admin OR judge (may see sensitive detail)
    private function viewer_context($Token, $competition_id)
    {
        $mid = (int) Ork3::$Lib->authorization->IsAuthorized($Token);
        $kid = $this->competition_kingdom_id($competition_id);
        $is_admin = ($mid > 0 && valid_id($kid) && Ork3::$Lib->authorization->HasAuthority($mid, AUTH_KINGDOM, $kid, AUTH_EDIT));
        $is_judge = ($mid > 0 && $this->is_judge($mid, $competition_id));
        return ['mundane_id' => $mid, 'kingdom_id' => (int)$kid, 'is_admin' => $is_admin, 'is_judge' => $is_judge, 'privileged' => ($is_admin || $is_judge)];
    }

    // F2: the SINGLE read-authorization authority for A&S. A caller may read a competition's data
    // iff they are an admin over its kingdom (mirrors controller::csv HasAuthority(AUTH_KINGDOM,
    // kingdom_id, AUTH_EDIT)) OR a seated judge on it. Ordinary members may additionally read a
    // competition only once its results are published (status 'closed') — draft/open/judging
    // internals stay officer/judge-only (matches the controller's publish-when-closed policy).
    private function can_view_competition(array $ctx, array $competition): bool
    {
        $mid = (int)($ctx['mundane_id'] ?? 0);
        if ($mid <= 0) {
            return false;
        }
        if (!empty($ctx['is_admin']) || !empty($ctx['is_judge'])) {
            return true;
        }
        // Defensive fallback: re-verify kingdom authority from the passed competition row (identical
        // to the check viewer_context already folded into is_admin).
        $kid = (int)($competition['KingdomId'] ?? 0);
        if ($kid > 0 && Ork3::$Lib->authorization->HasAuthority($mid, AUTH_KINGDOM, $kid, AUTH_EDIT)) {
            return true;
        }
        return strtolower((string)($competition['Status'] ?? '')) === 'closed';
    }

    // The name, dates and status of a competition are listed for every member once it leaves draft
    // (ListCompetitions), so its page may show them too. Everything else stays behind
    // can_view_competition / authorize_read.
    private function can_view_basics(array $ctx, array $competition): bool
    {
        return $this->can_view_competition($ctx, $competition)
            || ((int)($ctx['mundane_id'] ?? 0) > 0 && strtolower((string)($competition['Status'] ?? '')) !== 'draft');
    }

    // Officer check for the A&S pages: may this caller manage A&S competitions in this kingdom?
    public function CanManageKingdom($request)
    {
        return Success($this->check_kingdom_auth($request['Token'] ?? '', (int)($request['KingdomId'] ?? 0)) > 0);
    }

    // F2: resolve viewer_context + the competition's kingdom/status in one place, then apply the
    // can_view_competition gate. Populates $ctx by reference for callers that need the roles.
    // Returns true when the caller may read this competition, false otherwise.
    private function authorize_read($token, $competition_id, &$ctx = null)
    {
        $ctx = $this->viewer_context($token, $competition_id);
        if ($ctx['mundane_id'] <= 0) {
            return false;
        }
        $this->db->Clear();
        $rs = $this->db->query("SELECT kingdom_id, status FROM " . DB_PREFIX . "as_competition WHERE competition_id = " . (int)$competition_id . " LIMIT 1");
        $competition = ['KingdomId' => 0, 'Status' => ''];
        if ($rs && $rs->next()) {
            $competition = ['KingdomId' => (int)$rs->kingdom_id, 'Status' => (string)$rs->status];
        }
        return $this->can_view_competition($ctx, $competition);
    }

    // Fields, criteria and awards: for any member once the competition leaves draft.
    private function authorize_rules($token, $competition_id)
    {
        if ($this->authorize_read($token, $competition_id, $ctx)) {
            return true;
        }
        $this->db->Clear();
        $rs = $this->db->query("SELECT status FROM " . DB_PREFIX . "as_competition WHERE competition_id = " . (int)$competition_id . " LIMIT 1");
        return $rs && $rs->next() && $this->can_view_basics($ctx, ['Status' => (string)$rs->status]);
    }

    // Is this competition running blind (anonymous) judging?
    private function competition_is_anonymous($competition_id)
    {
        $cid = (int)$competition_id;
        $this->db->Clear();
        $rs = $this->db->query("SELECT anonymous_judging FROM " . DB_PREFIX . "as_competition WHERE competition_id = $cid LIMIT 1");
        if ($rs && $rs->next()) {
            return ((int)$rs->anonymous_judging === 1);
        }
        return false;
    }

    // Are the entrants' names kept from everyone but officers? They are in an anonymous competition,
    // unless its officers chose to show them once the results are out (reveal_names) and it is closed.
    // Judges stay anonymous either way, so what is about judges asks competition_is_anonymous.
    private function entrant_names_hidden($competition_id)
    {
        $this->db->Clear();
        $rs = $this->db->query("SELECT anonymous_judging, reveal_names, status FROM " . DB_PREFIX . "as_competition WHERE competition_id = " . (int)$competition_id . " LIMIT 1");
        return $rs && $rs->next() && $this->names_hidden_in((int)$rs->anonymous_judging, (int)$rs->reveal_names, (string)$rs->status);
    }

    private function names_hidden_in($anonymous_judging, $reveal_names, $status)
    {
        return $anonymous_judging && !($reveal_names && strtolower($status) === 'closed');
    }

    // The judge_id seated for a given mundane_id on a competition (0 if none).
    private function judge_id_for_mundane($mundane_id, $competition_id)
    {
        $mid = (int)$mundane_id;
        $cid = (int)$competition_id;
        if (!valid_id($mid) || !valid_id($cid)) {
            return 0;
        }
        $this->db->Clear();
        $rs = $this->db->query("SELECT judge_id FROM " . DB_PREFIX . "as_judge WHERE competition_id = $cid AND mundane_id = $mid LIMIT 1");
        return ($rs && $rs->next()) ? (int)$rs->judge_id : 0;
    }

    // F6: the CALLER'S OWN seated judge_id (resolved via their mundane_id), NEVER redacted even
    // under anonymous judging — so the page can identify a judge's own row/scores. 0 if the caller
    // is not authenticated or not seated as a judge on this competition.
    public function self_judge_id($token, $competition_id)
    {
        $mid = (int) Ork3::$Lib->authorization->IsAuthorized($token);
        if ($mid <= 0) {
            return 0;
        }
        return $this->judge_id_for_mundane($mid, (int)$competition_id);
    }

    // Walk up the taxonomy tree from a node to its depth-0 field root (0 if not found).
    private function field_root_taxonomy_id($taxonomy_id)
    {
        $tid = (int)$taxonomy_id;
        $guard = 0;
        while (valid_id($tid) && $guard++ < 10) {
            $this->db->Clear();
            $rs = $this->db->query("SELECT parent_id FROM " . DB_PREFIX . "as_taxonomy WHERE taxonomy_id = $tid LIMIT 1");
            if (!$rs || !$rs->next()) {
                return 0;
            }
            $pid = $rs->parent_id ? (int)$rs->parent_id : 0;
            if (!valid_id($pid)) {
                return $tid;
            }
            $tid = $pid;
        }
        return $tid > 0 ? (int)$tid : 0;
    }

    // F13: load a competition's taxonomy id -> parent_id map in one query so field-root resolution
    // (field_root_from_map) can walk the tree in memory instead of one SELECT per level. parent_id
    // is normalized to 0 for roots. Returns [ taxonomy_id => parent_id_or_0 ].
    private function taxonomy_parent_map($competition_id)
    {
        $cid = (int)$competition_id;
        $map = [];
        $this->db->Clear();
        $rs = $this->db->query("SELECT taxonomy_id, parent_id FROM " . DB_PREFIX . "as_taxonomy WHERE competition_id = $cid");
        while ($rs && $rs->next()) {
            $map[(int)$rs->taxonomy_id] = $rs->parent_id ? (int)$rs->parent_id : 0;
        }
        return $map;
    }

    // F13: in-memory equivalent of field_root_taxonomy_id — walk up $map to the depth-0 field root.
    // Byte-identical outcomes: a node absent from the map returns 0 (matches the DB not-found case),
    // a node whose parent is 0/absent is itself the root.
    private function field_root_from_map($taxonomy_id, $map)
    {
        $tid   = (int)$taxonomy_id;
        $guard = 0;
        while ($tid > 0 && $guard++ < 20) {
            if (!isset($map[$tid])) {
                return 0;
            }
            $pid = (int)$map[$tid];
            if ($pid <= 0) {
                return $tid;
            }
            $tid = $pid;
        }
        return $tid > 0 ? $tid : 0;
    }

    // ------------------------------------------------------------------
    // Competition
    // ------------------------------------------------------------------

    // F22: the ENUM domains for the status and aggregation_method columns. A shared const so
    // CreateCompetition and UpdateCompetition validate against the same list before writing —
    // an out-of-domain value would otherwise be silently coerced/rejected by the ENUM column.
    public const VALID_STATUSES = ['draft', 'open', 'judging', 'closed'];
    public const VALID_AGGREGATION_METHODS = ['average', 'sum', 'median', 'drop_high', 'drop_low', 'drop_both'];
    // What a competition may be set to. The others are kept for competitions that already use them:
    // a sum rewards whichever entry more judges reached (and equals the average when all reached it),
    // and dropping one end only pushes the entries with more judges up or down against the rest.
    public const OFFERED_AGGREGATION_METHODS = ['average', 'median', 'drop_both'];
    // #40: entrant results-sharing modes (ork_as_competition.share_with_entrants ENUM). Validated
    // against this domain on Create/Update so an out-of-domain value never reaches the ENUM column.
    public const VALID_SHARE_MODES = ['none', 'feedback', 'scores', 'scores_feedback'];
    // #39: entry lifecycle statuses (ork_as_entry.status ENUM). 'withdrawn'/'disqualified' are
    // EXCLUDED from aggregation/leaderboard/grid/award computation (kept in raw entry lists).
    public const VALID_ENTRY_STATUSES = ['registered', 'checked_in', 'withdrawn', 'disqualified'];
    // #39: entry statuses removed from results computation (but still listed in GetEntries).
    public const EXCLUDED_ENTRY_STATUSES = ['withdrawn', 'disqualified'];

    // #20: build an optional trailing " LIMIT n OFFSET m" clause from request Limit/Offset (both
    // optional integers). Returns '' when no Limit is supplied so existing unpaginated callers are
    // unchanged. Values are cast to int, so the interpolation is injection-safe.
    private function build_limit_clause($request)
    {
        if (!isset($request['Limit']) || $request['Limit'] === '' || $request['Limit'] === null) {
            return '';
        }
        $limit  = max(0, (int)$request['Limit']);
        $offset = isset($request['Offset']) ? max(0, (int)$request['Offset']) : 0;
        return " LIMIT $limit OFFSET $offset";
    }

    // #31: shared scoring-config validator for create + update. Returns an InvalidParameter response
    // for a scale no judge could use as shown, or null when it is fine. Scores are snapped to the
    // steps and stored to two decimals, so the maximum and the default have to be reachable.
    private function validate_scoring_config($min, $max, $default, $increment)
    {
        foreach ([$min, $max, $default, $increment] as $n) {
            if (!is_numeric($n)) {
                return InvalidParameter('The scoring settings must be numbers.');
            }
        }
        $on_step = function ($from, $to, $step) {
            $steps = ((float)$to - (float)$from) / (float)$step;
            return abs($steps - round($steps)) < 1e-6;
        };
        if ((float)$min >= (float)$max) {
            return InvalidParameter('The minimum score must be less than the maximum.');
        }
        if ((float)$increment < 0.01 || !$on_step(0, $increment, 0.01)) {
            return InvalidParameter('The score increment must be 0.01 or more, with at most two decimals.');
        }
        if ((float)$default < (float)$min || (float)$default > (float)$max) {
            return InvalidParameter('The default score must be between the minimum and the maximum.');
        }
        foreach (['maximum' => $max, 'default' => $default] as $what => $score) {
            if (!$on_step($min, $score, $increment)) {
                return InvalidParameter('Counting up from ' . (float)$min . ' in steps of ' . (float)$increment . " never reaches the $what score of " . (float)$score . '. Change the increment or the ' . $what . '.');
            }
        }
        return null;
    }

    // How many judges must finish an entry before it can be suggested for an award.
    private function valid_min_judges($n)
    {
        return is_numeric($n) && (int)$n == $n && $n >= 1 && $n <= 20;
    }

    private function has_scores($competition_id)
    {
        $this->db->Clear();
        $rs = $this->db->query("SELECT s.score_id FROM " . DB_PREFIX . "as_score s INNER JOIN " . DB_PREFIX . "as_entry e ON e.entry_id = s.entry_id WHERE e.competition_id = " . (int)$competition_id . " LIMIT 1");
        return $rs && $rs->next();
    }

    public function CreateCompetition($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if (!valid_id($mundane_id)) {
            return NoAuthorization();
        }
        $kingdom_id = (int)($request['KingdomId'] ?? 0);
        if (!valid_id($kingdom_id)) {
            return InvalidParameter('KingdomId required');
        }
        if (!Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $kingdom_id, AUTH_EDIT)) {
            return NoAuthorization();
        }

        // F22: validate the ENUM-column inputs against their domains before any write.
        $agg    = $request['AggregationMethod'] ?? 'average';
        $status = $request['Status'] ?? 'draft';
        $share  = $request['ShareWithEntrants'] ?? 'none';
        if (!in_array($agg, self::OFFERED_AGGREGATION_METHODS, true)) {
            return InvalidParameter('Choose how the judges’ scores are combined.');
        }
        if (!in_array($status, self::VALID_STATUSES, true) || $status === 'closed') {
            return InvalidParameter('Invalid Status');
        }
        if (!$this->valid_min_judges($request['MinJudges'] ?? 1)) {
            return InvalidParameter('The judges each entry needs must be a whole number from 1 to 20.');
        }
        // #40: validate the entrant-sharing mode against its ENUM domain before any write.
        if (!in_array($share, self::VALID_SHARE_MODES, true)) {
            return InvalidParameter('Invalid ShareWithEntrants');
        }

        if ($long = $this->name_too_long($request['Name'] ?? '', 255)) {
            return InvalidParameter($long);
        }
        $this->Competition->clear();
        $this->Competition->kingdom_id        = $kingdom_id;
        $this->Competition->park_id           = valid_id($request['ParkId'] ?? null) ? (int)$request['ParkId'] : null;
        $this->Competition->event_id          = valid_id($request['EventId'] ?? null) ? (int)$request['EventId'] : null;
        $this->Competition->name              = trim($request['Name'] ?? 'Untitled Competition');
        $this->Competition->description       = $request['Description'] ?? '';
        $dt = $this->build_competition_datetimes($request);
        if ($this->times_need_a_date($request, $dt)) {
            return InvalidParameter('Set a competition date before setting times.');
        }
        $this->Competition->competition_date  = $dt['competition_date'];
        $this->Competition->entries_due_at    = $dt['entries_due_at'];
        $this->Competition->judging_starts_at = $dt['judging_starts_at'];
        $this->Competition->judging_ends_at   = $dt['judging_ends_at'];
        $this->Competition->start_date_time   = $dt['judging_starts_at'] ?? ($request['StartDateTime'] ?? null);
        $this->Competition->end_date_time     = $dt['judging_ends_at']   ?? ($request['EndDateTime']   ?? null);
        $this->Competition->judging_deadline  = $dt['entries_due_at']    ?? ($request['JudgingDeadline'] ?? null);
        $this->Competition->scoring_min       = $request['ScoringMin'] ?? 0;
        $this->Competition->scoring_max       = $request['ScoringMax'] ?? 5;
        $this->Competition->scoring_default   = $request['ScoringDefault'] ?? 3;
        $this->Competition->scoring_increment = $request['ScoringIncrement'] ?? 0.5;
        // #31: reject an inconsistent scoring config before any write.
        if ($err = $this->validate_scoring_config(
            $this->Competition->scoring_min,
            $this->Competition->scoring_max,
            $this->Competition->scoring_default,
            $this->Competition->scoring_increment
        )) {
            return $err;
        }
        $this->Competition->aggregation_method = $agg;
        $this->Competition->min_judges        = (int)($request['MinJudges'] ?? 1);
        $this->Competition->anonymous_judging = !empty($request['AnonymousJudging']) ? 1 : 0;
        $this->Competition->self_entry        = !empty($request['SelfEntry'] ?? 1) ? 1 : 0;
        $this->Competition->reveal_names      = !empty($request['RevealNames']) ? 1 : 0;
        $this->Competition->status            = $status;
        $this->Competition->share_with_entrants = $share; // #40

        // F13: the competition insert and its default taxonomy/criteria/award seed must be
        // atomic — a half-seeded competition (e.g. missing system fields) is unusable. Abort
        // rather than proceed non-transactionally if a transaction can't be started (F10).
        if (!$this->db->Begin()) {
            return ProcessingError('Could not start a transaction to create competition');
        }
        try {
            $this->Competition->save();
            $competition_id = (int)$this->Competition->competition_id;
            if (!valid_id($competition_id)) {
                throw new \RuntimeException('competition insert produced no id');
            }
            // seed_default throws if any seed step fails to produce an id.
            $this->seed_default_taxonomy_and_criteria($competition_id);
            $this->db->Commit();
        } catch (\Throwable $e) {
            $this->db->Rollback();
            return ProcessingError('Failed to create competition');
        }
        return Success($competition_id);
    }

    public function UpdateCompetition($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }

        $this->Competition->clear();
        $this->Competition->competition_id = $competition_id;
        if (!$this->Competition->find()) {
            return InvalidParameter('Competition not found');
        }
        // #11: remember the status BEFORE this update so we can detect a transition into 'closed'
        // (which freezes an immutable results snapshot) after the save.
        $prev_status = strtolower((string)$this->Competition->status);
        $this->invalidate_results_cache($competition_id); // F14

        if ($long = $this->name_too_long($request['Name'] ?? '', 255)) {
            return InvalidParameter($long);
        }
        // F22: validate the ENUM-column inputs against their domains before any write.
        if (array_key_exists('AggregationMethod', $request)
            && !in_array($request['AggregationMethod'], self::VALID_AGGREGATION_METHODS, true)) {
            return InvalidParameter('Invalid AggregationMethod');
        }
        if (array_key_exists('Status', $request)
            && !in_array($request['Status'], self::VALID_STATUSES, true)) {
            return InvalidParameter('Invalid Status');
        }
        // #40: validate the entrant-sharing mode against its ENUM domain before any write.
        if (array_key_exists('ShareWithEntrants', $request)
            && !in_array($request['ShareWithEntrants'], self::VALID_SHARE_MODES, true)) {
            return InvalidParameter('Invalid ShareWithEntrants');
        }
        if (array_key_exists('MinJudges', $request) && !$this->valid_min_judges($request['MinJudges'])) {
            return InvalidParameter('The judges each entry needs must be a whole number from 1 to 20.');
        }
        // Which scoring settings this request really changes. An unchanged one is never questioned, so
        // a competition set up under older rules can still be saved and closed.
        $before  = $this->competition_row();
        $changes = [];
        foreach (['ScoringMin', 'ScoringMax', 'ScoringDefault', 'ScoringIncrement', 'AggregationMethod', 'MinJudges'] as $k) {
            if (array_key_exists($k, $request) && (is_numeric($request[$k]) ? abs((float)$request[$k] - (float)$before[$k]) > 1e-9 : (string)$request[$k] !== (string)$before[$k])) {
                $changes[$k] = true;
            }
        }
        if (isset($changes['AggregationMethod']) && !in_array($request['AggregationMethod'], self::OFFERED_AGGREGATION_METHODS, true)) {
            return InvalidParameter('That way of combining scores is no longer offered. Choose the average, the median, or the average without the highest and lowest.');
        }
        if ((isset($changes['ScoringMin']) || isset($changes['ScoringMax'])) && $this->has_scores($competition_id)) {
            return InvalidParameter('Judges have already entered scores, so the lowest and highest score can no longer change.');
        }
        // Publishing: nothing goes out until a person has confirmed the winners of every award.
        if ($prev_status !== 'closed' && ($request['Status'] ?? '') === 'closed') {
            if (isset($changes['AggregationMethod']) || isset($changes['MinJudges'])) {
                return InvalidParameter('Save the scoring settings first, then check the winners again before you publish.');
            }
            $left = 0;
            foreach ($this->compute_results_live($competition_id)['Awards'] ?? [] as $aw) {
                $left += $aw['Decision']['Status'] === 'confirmed' ? 0 : 1;
            }
            if ($left) {
                return InvalidParameter('Confirm the winners on the Results tab first: ' . $left . ($left === 1 ? ' award' : ' awards') . ' left.');
            }
            // Working out the results reloaded the record; start again from a clean one.
            $this->Competition->clear();
            $this->Competition->competition_id = $competition_id;
            if (!$this->Competition->find()) {
                return InvalidParameter('Competition not found');
            }
        }

        $updatable = [
            'MinJudges'         => 'min_judges',
            'Name'              => 'name',
            'Description'       => 'description',
            'ScoringMin'        => 'scoring_min',
            'ScoringMax'        => 'scoring_max',
            'ScoringDefault'    => 'scoring_default',
            'ScoringIncrement'  => 'scoring_increment',
            'AggregationMethod' => 'aggregation_method',
            'Status'            => 'status',
            'ShareWithEntrants' => 'share_with_entrants', // #40
        ];
        foreach ($updatable as $req => $col) {
            if (array_key_exists($req, $request)) {
                $this->Competition->$col = $request[$req];
            }
        }
        // #31: validate the effective (merged request + existing) scoring config before any write.
        if (array_intersect_key($changes, ['ScoringMin' => 1, 'ScoringMax' => 1, 'ScoringDefault' => 1, 'ScoringIncrement' => 1])
            && $err = $this->validate_scoring_config(
                $this->Competition->scoring_min,
                $this->Competition->scoring_max,
                $this->Competition->scoring_default,
                $this->Competition->scoring_increment
            )) {
            return $err;
        }
        // F9/F27: yapo silently drops null from UPDATE, so a cleared DATETIME/ParkId/EventId never
        // persists via the active record. Track columns that should become NULL and clear them with
        // an explicit raw UPDATE after save() (''-is-invalid for DATETIME under strict sql_mode).
        $datetime_nulls = [];
        // F27: ParkId/EventId can be cleared to NULL (a falsy value unlinks the park/event). Set a
        // real id via the active record; otherwise flag the column for the raw-NULL pass below.
        foreach (['ParkId' => 'park_id', 'EventId' => 'event_id'] as $req => $col) {
            if (array_key_exists($req, $request)) {
                if (valid_id($request[$req])) {
                    $this->Competition->$col = (int)$request[$req];
                } else {
                    $datetime_nulls[$col] = true;
                }
            }
        }
        // Date/time fields: when any of CompetitionDate, EntriesDueBy, JudgingStartsAt,
        // JudgingEndsAt are provided, recompute all four DATETIME fields together.
        if (array_key_exists('CompetitionDate', $request) ||
            array_key_exists('EntriesDueAt', $request) ||
            array_key_exists('JudgingStartsAt', $request) ||
            array_key_exists('JudgingEndsAt', $request)) {
            $existing = [
                'competition_date'  => $this->Competition->competition_date,
                'entries_due_at'    => $this->Competition->entries_due_at,
                'judging_starts_at' => $this->Competition->judging_starts_at,
                'judging_ends_at'   => $this->Competition->judging_ends_at,
            ];
            $dt = $this->build_competition_datetimes($request, $existing);
            if ($this->times_need_a_date($request, $dt)) {
                return InvalidParameter('Set a competition date before setting times.');
            }
            $recomputed = [
                'competition_date'  => $dt['competition_date'],
                'entries_due_at'    => $dt['entries_due_at'],
                'judging_starts_at' => $dt['judging_starts_at'],
                'judging_ends_at'   => $dt['judging_ends_at'],
                'start_date_time'   => $dt['judging_starts_at'],
                'end_date_time'     => $dt['judging_ends_at'],
                'judging_deadline'  => $dt['entries_due_at'],
            ];
            foreach ($recomputed as $col => $val) {
                if ($val === null) {
                    $datetime_nulls[$col] = true;
                } else {
                    $this->Competition->$col = $val;
                }
            }
        }
        // Legacy DATETIME field passthroughs (only honored if the new-field path didn't run).
        foreach (['StartDateTime' => 'start_date_time', 'EndDateTime' => 'end_date_time', 'JudgingDeadline' => 'judging_deadline'] as $req => $col) {
            if (array_key_exists($req, $request) && !array_key_exists('CompetitionDate', $request)) {
                $val = trim((string)$request[$req]);
                if ($val === '') {
                    $datetime_nulls[$col] = true;
                } else {
                    $this->Competition->$col = $request[$req];
                }
            }
        }
        foreach (['AnonymousJudging' => 'anonymous_judging', 'SelfEntry' => 'self_entry', 'RevealNames' => 'reveal_names'] as $req => $col) {
            if (array_key_exists($req, $request)) {
                $this->Competition->$col = !empty($request[$req]) ? 1 : 0;
            }
        }
        $this->Competition->save();
        $this->invalidate_results_cache($competition_id); // the check before publishing filled it again
        // F9: persist the intended NULLs (yapo dropped them). Column names come from a fixed
        // whitelist above, so this interpolation is safe.
        if (!empty($datetime_nulls)) {
            $sets = implode(', ', array_map(function ($c) {
                return "$c = NULL";
            }, array_keys($datetime_nulls)));
            $this->db->Clear();
            $this->db->query("UPDATE " . DB_PREFIX . "as_competition SET $sets WHERE competition_id = " . (int)$competition_id);
        }

        // #11: when the competition transitions INTO 'closed', freeze an immutable results snapshot
        // so later score/entry/award edits can never rewrite a published result. Also (re)write it
        // if we are closed but no snapshot exists yet (e.g. a prior close's snapshot write failed and
        // this is a retry, or a reopen->reclose). The snapshot write is transactional (write_close
        // _snapshot). A failure there leaves the competition closed but unfrozen; ComputeResults then
        // safely falls back to a live recompute, and the next close attempt re-freezes.
        $curr_status = strtolower((string)$this->Competition->status);
        if ($curr_status === 'closed' && ($prev_status !== 'closed' || !$this->snapshot_exists($competition_id))) {
            $closed_by = (int) Ork3::$Lib->authorization->IsAuthorized($request['Token']);
            $detail    = $this->compute_results_live($competition_id);
            if (is_array($detail)) {
                // The frozen bundle records the closed state even though it was computed from the
                // (unchanged) live scores/entries just before/at close.
                if (isset($detail['Competition']) && is_array($detail['Competition'])) {
                    $detail['Competition']['Status'] = 'closed';
                }
                // Freeze the written feedback too, so what entrants read cannot change after the
                // close. ComputeResults never returns this key.
                $detail['EntryFeedback'] = $this->feedback_by_entry($competition_id);
                // What was suggested stays with each decision; the working lists do not.
                foreach (array_keys($detail['Awards']) as $i) {
                    unset($detail['Awards'][$i]['Candidates'], $detail['Awards'][$i]['Suggested']);
                }
                $this->write_close_snapshot($competition_id, $closed_by, $detail);
            }
        }
        if ($curr_status === 'closed' && $prev_status !== 'closed') {
            $this->notify_results_released($competition_id);
        }
        return Success($competition_id);
    }

    // Tell everyone with an entry in the results that they are out. Entries typed in by an officer
    // without a linked player have nobody to tell.
    private function notify_results_released($competition_id)
    {
        $cid = (int)$competition_id;
        $this->db->Clear();
        $rs = $this->db->query("
			SELECT DISTINCT p.mundane_id, c.name, c.share_with_entrants
			FROM " . DB_PREFIX . "as_entry e
			INNER JOIN " . DB_PREFIX . "as_participant p ON p.participant_id = e.participant_id AND p.competition_id = e.competition_id
			INNER JOIN " . DB_PREFIX . "as_competition c ON c.competition_id = e.competition_id
			WHERE e.competition_id = $cid AND p.mundane_id > 0
			  AND e.status NOT IN ('" . implode("', '", self::EXCLUDED_ENTRY_STATUSES) . "')
		");
        $entrants = [];
        $name = '';
        $share = 'none';
        while ($rs && $rs->next()) {
            $entrants[] = (int)$rs->mundane_id;
            $name  = (string)$rs->name;
            $share = (string)($rs->share_with_entrants ?: 'none');
        }
        if ($entrants) {
            Ork3::$Lib->notification->notifyCompetitionResults($cid, $name, $share, $entrants);
        }
    }

    // #11: true when an immutable results snapshot already exists for this competition.
    private function snapshot_exists($competition_id)
    {
        $this->db->Clear();
        $rs = $this->db->query(
            "SELECT snapshot_id FROM " . DB_PREFIX . "as_result_snapshot WHERE competition_id = :cid LIMIT 1",
            [':cid' => (int)$competition_id]
        );
        return ($rs && $rs->next());
    }

    // #11: write the immutable results snapshot for a just-closed competition, transactionally
    // (YapoMysql Begin/Commit/Rollback). Replaces any prior snapshot + winners for the competition
    // (a reopen->reclose re-freezes), stores the full computed bundle as JSON, and flattens the
    // per-award winners into ork_as_winner for reports/award grants. $detail is the full
    // ComputeResults Detail computed under an admin (closing-officer) context. Returns true on
    // commit, false on failure (caller leaves the competition closed but unfrozen).
    private function write_close_snapshot($competition_id, $closed_by, $detail)
    {
        $cid = (int)$competition_id;
        if (!valid_id($cid) || !is_array($detail)) {
            return false;
        }
        $agg = (string)($detail['Competition']['AggregationMethod'] ?? 'average');
        if (!in_array($agg, self::VALID_AGGREGATION_METHODS, true)) {
            $agg = 'average';
        }
        // entry_id -> artisan mundane_id, so flattened winners carry the participant's mundane.
        $entry_mundane = [];
        foreach (($detail['Entries'] ?? []) as $e) {
            $eid = (int)($e['EntryId'] ?? 0);
            if ($eid > 0) {
                $entry_mundane[$eid] = (int)($e['MundaneId'] ?? 0);
            }
        }
        $participant_mundane = array_column($detail['Participants'] ?? [], 'MundaneId', 'ParticipantId');
        $payload = json_encode($detail);

        if (!$this->db->Begin()) {
            return false;
        }
        try {
            $this->db->Clear();
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_winner WHERE competition_id = :cid", [':cid' => $cid]);
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_result_snapshot WHERE competition_id = :cid", [':cid' => $cid]);

            $snap = new yapo($this->db, DB_PREFIX . 'as_result_snapshot');
            $snap->clear();
            $snap->competition_id     = $cid;
            $snap->payload_json       = $payload;
            $snap->aggregation_method = $agg;
            if ((int)$closed_by > 0) {
                $snap->closed_by = (int)$closed_by;
            }
            $snap->closed_at = date('Y-m-d H:i:s');
            $this->db->Clear();
            $snap->save();
            if (!valid_id($snap->snapshot_id ?? null)) {
                throw new \RuntimeException('failed to write results snapshot');
            }

            $win = new yapo($this->db, DB_PREFIX . 'as_winner');
            foreach (($detail['Awards'] ?? []) as $ar) {
                $award    = $ar['Award'] ?? [];
                $award_id = (int)($award['AwardId'] ?? 0);
                $warn     = json_encode($ar['Warnings'] ?? []);
                $place    = 0;
                foreach (($ar['Winners'] ?? []) as $w) {
                    $place = (int)($w['Place'] ?? $place + 1);
                    $eid  = (int)($w['EntryId'] ?? 0);
                    $pid  = (int)($w['ParticipantId'] ?? 0);
                    $mund = ($eid > 0 && isset($entry_mundane[$eid])) ? (int)$entry_mundane[$eid] : (int)($participant_mundane[$pid] ?? 0);
                    $win->clear();
                    $win->competition_id = $cid;
                    if ($award_id > 0) {
                        $win->award_id = $award_id;
                    }
                    if ($eid > 0) {
                        $win->entry_id = $eid;
                    }
                    if ($pid > 0) {
                        $win->participant_id = $pid;
                    }
                    if ($mund > 0) {
                        $win->mundane_id = $mund;
                    }
                    if (isset($w['Aggregate']) && $w['Aggregate'] !== null) {
                        $win->aggregate = (float)$w['Aggregate'];
                    }
                    $win->rank        = $place;
                    $win->place_label = $this->ordinal_label($place);
                    $win->warnings    = $warn;
                    $this->db->Clear();
                    $win->save();
                }
            }
            $this->db->Commit();
        } catch (\Throwable $e) {
            $this->db->Rollback();
            return false;
        }
        return true;
    }

    // #11: human-facing placement label for a 1-based rank ("1st", "2nd", "3rd", "4th"...).
    private function ordinal_label($n)
    {
        $n = (int)$n;
        if ($n <= 0) {
            return '';
        }
        $mod100 = $n % 100;
        if ($mod100 >= 11 && $mod100 <= 13) {
            return $n . 'th';
        }
        switch ($n % 10) {
            case 1:  return $n . 'st';
            case 2:  return $n . 'nd';
            case 3:  return $n . 'rd';
            default: return $n . 'th';
        }
    }

    public function DeleteCompetition($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }
        $cid = (int)$competition_id;
        $this->invalidate_results_cache($competition_id); // F14
        // F10: refuse to proceed non-transactionally — a partial cascade delete would corrupt data.
        if (!$this->db->Begin()) {
            return ProcessingError('Could not start a transaction to delete competition');
        }
        try {
            $this->db->Clear();
            $this->db->query("DELETE s FROM " . DB_PREFIX . "as_score s INNER JOIN " . DB_PREFIX . "as_entry e ON s.entry_id = e.entry_id WHERE e.competition_id = $cid");
            $this->db->query("DELETE er FROM " . DB_PREFIX . "as_entry_recommendation er INNER JOIN " . DB_PREFIX . "as_entry e ON e.entry_id = er.entry_id WHERE e.competition_id = $cid");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_entry WHERE competition_id = $cid");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_judge WHERE competition_id = $cid");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_participant WHERE competition_id = $cid");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_taxonomy WHERE competition_id = $cid");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_criterion WHERE competition_id = $cid");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_award WHERE competition_id = $cid");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_award_decision WHERE competition_id = $cid");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_division WHERE competition_id = $cid");
            // #11: drop the frozen results snapshot + flattened winners alongside the competition.
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_winner WHERE competition_id = $cid");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_result_snapshot WHERE competition_id = $cid");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_competition WHERE competition_id = $cid");
            $this->db->Commit();
        } catch (\Throwable $e) {
            $this->db->Rollback();
            return ProcessingError('Failed to delete competition');
        }
        return Success();
    }

    public function GetCompetition($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!valid_id($competition_id)) {
            return InvalidParameter('CompetitionId required');
        }
        // F2: read-authorization is the lib's responsibility — resolve the caller's roles up front.
        $ctx = $this->viewer_context($request['Token'] ?? '', $competition_id);
        if ($ctx['mundane_id'] <= 0) {
            return NoAuthorization();
        }
        $this->Competition->clear();
        $this->Competition->competition_id = $competition_id;
        if (!$this->Competition->find()) {
            return InvalidParameter('Competition not found');
        }
        // Drafts are officer/judge only; the basics of any other competition are public to members.
        if (!$this->can_view_basics($ctx, ['KingdomId' => (int)$this->Competition->kingdom_id, 'Status' => (string)$this->Competition->status])) {
            return NoAuthorization();
        }
        return Success($this->competition_row());
    }

    // The currently loaded Competition record as an API array.
    private function competition_row()
    {
        return [
            'CompetitionId'     => (int)$this->Competition->competition_id,
            'KingdomId'         => (int)$this->Competition->kingdom_id,
            'ParkId'            => $this->Competition->park_id ? (int)$this->Competition->park_id : null,
            'EventId'           => $this->Competition->event_id ? (int)$this->Competition->event_id : null,
            'Name'              => $this->Competition->name,
            'Description'       => $this->Competition->description,
            'CompetitionDate'   => $this->Competition->competition_date,
            'EntriesDueAt'      => $this->Competition->entries_due_at,
            'JudgingStartsAt'   => $this->Competition->judging_starts_at,
            'JudgingEndsAt'     => $this->Competition->judging_ends_at,
            'StartDateTime'     => $this->Competition->start_date_time,
            'EndDateTime'       => $this->Competition->end_date_time,
            'JudgingDeadline'   => $this->Competition->judging_deadline,
            'ScoringMin'        => (float)$this->Competition->scoring_min,
            'ScoringMax'        => (float)$this->Competition->scoring_max,
            'ScoringDefault'    => (float)$this->Competition->scoring_default,
            'ScoringIncrement'  => (float)$this->Competition->scoring_increment,
            'AggregationMethod' => $this->Competition->aggregation_method,
            'MinJudges'         => max(1, (int)$this->Competition->min_judges),
            'AnonymousJudging'  => (int)$this->Competition->anonymous_judging,
            'SelfEntry'         => (int)$this->Competition->self_entry,
            'RevealNames'       => (int)$this->Competition->reveal_names,
            'Status'            => $this->Competition->status,
            'ShareWithEntrants' => $this->Competition->share_with_entrants ?: 'none', // #40
        ];
    }

    public function ListCompetitions($request)
    {
        $mundane_id = (int) Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        if ($mundane_id <= 0) {
            return NoAuthorization();
        }
        $kingdom_id = (int)($request['KingdomId'] ?? 0);
        if (!valid_id($kingdom_id)) {
            return InvalidParameter('KingdomId required');
        }
        // F2: only kingdom officers may see draft (unpublished) competitions; members see the rest.
        $is_officer = Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $kingdom_id, AUTH_EDIT);
        $this->db->Clear();
        // F48: correlated per-row subqueries scoped to c.competition_id (was two derived tables
        // that grouped EVERY competition's participants/entries). Correlated form lets the
        // idx_as_part_comp / idx_as_entry_comp (competition_id) indexes drive each count.
        $rs = $this->db->query("
			SELECT c.*,
			       (SELECT COUNT(*) FROM " . DB_PREFIX . "as_participant p WHERE p.competition_id = c.competition_id) AS participant_count,
			       (SELECT COUNT(*) FROM " . DB_PREFIX . "as_entry       e WHERE e.competition_id = c.competition_id) AS entry_count
			FROM " . DB_PREFIX . "as_competition c
			WHERE c.kingdom_id = $kingdom_id
			ORDER BY COALESCE(c.competition_date, DATE(c.start_date_time), DATE(c.created_at)) DESC, c.competition_id DESC
		");
        $out = [];
        while ($rs && $rs->next()) {
            if (!$is_officer && (string)$rs->status === 'draft') {
                continue;
            }
            $out[] = [
                'CompetitionId'    => (int)$rs->competition_id,
                'Name'             => $rs->name,
                'Description'      => $rs->description,
                'Status'           => $rs->status,
                'CompetitionDate'  => $rs->competition_date,
                'StartDateTime'    => $rs->start_date_time,
                'EndDateTime'      => $rs->end_date_time,
                'EventId'          => $rs->event_id ? (int)$rs->event_id : null,
                'ParticipantCount' => (int)$rs->participant_count,
                'EntryCount'       => (int)$rs->entry_count,
            ];
        }
        return Success($out);
    }

    // System-standard A&S fields. Locked in for every competition; can be deactivated
    // but not deleted or renamed. Each maps to its kingdom-ladder award_id (and Master).
    public const SYSTEM_FIELDS = [
        ['name' => 'Owl',    'ladder' => 24, 'master' => 4, 'desc' => 'Construction sciences (weapons, armor, leatherwork, furniture).'],
        ['name' => 'Dragon', 'ladder' => 25, 'master' => 5, 'desc' => 'Fine arts and performance (cooking, brewing, bardic, visual art).'],
        ['name' => 'Smith',  'ladder' => 22, 'master' => 2, 'desc' => 'Service and event-running (battlegames, workshops, quests).'],
        ['name' => 'Garber', 'ladder' => 26, 'master' => 6, 'desc' => 'Functional textile and garb (court garb, field garb, accessories).'],
    ];

    // Ladder limits (ladder award_id => highest rank) a novice award starts with. Officers change them.
    public const NOVICE_CAPS = [24 => 5, 25 => 5, 26 => 5];

    private function seed_default_taxonomy_and_criteria($competition_id)
    {
        $cid = (int)$competition_id;
        $this->ensure_system_fields($cid);

        $criteria = [
            ['name' => 'Authenticity',   'desc' => 'Period-correctness or genre fidelity.'],
            ['name' => 'Craftsmanship',  'desc' => 'Quality of construction and execution.'],
            ['name' => 'Complexity',     'desc' => 'Difficulty and ambition of the work.'],
            ['name' => 'Documentation',  'desc' => 'Quality of accompanying research/documentation.'],
        ];
        $sort = 0;
        foreach ($criteria as $c) {
            $this->Criterion->clear();
            $this->Criterion->competition_id = $cid;
            $this->Criterion->name           = $c['name'];
            $this->Criterion->description    = $c['desc'];
            $this->Criterion->weight         = 1.0;
            $this->Criterion->sort_order     = $sort++;
            $this->Criterion->save();
            // F13: a failed seed insert must abort the enclosing CreateCompetition transaction.
            if (!valid_id($this->Criterion->criterion_id ?? null)) {
                throw new \RuntimeException('failed to seed default criterion');
            }
        }

        // Default awards: Best in Show, Best Novice Entry, Best Documentation, plus a per-field
        // Champion (best_in_field) for each locked system field (F25).
        $this->Award->clear();
        $this->Award->competition_id = $cid;
        $this->Award->name = 'Best in Show';
        $this->Award->award_type = 'best_in_show';
        $this->Award->sort_order = 0;
        $this->Award->save();
        if (!valid_id($this->Award->award_id ?? null)) {
            throw new \RuntimeException('failed to seed default award');
        }

        $this->Award->clear();
        $this->Award->competition_id = $cid;
        $this->Award->name = 'Best Novice Entry';
        $this->Award->award_type = 'best_novice';
        $this->Award->rules = json_encode($this->legacy_preset_to_rules(['AwardType' => 'best_novice']));
        $this->Award->sort_order = 1;
        $this->Award->save();
        if (!valid_id($this->Award->award_id ?? null)) {
            throw new \RuntimeException('failed to seed default award');
        }

        $this->Award->clear();
        $this->Award->competition_id = $cid;
        $this->Award->name = 'Best Documentation';
        $this->Award->award_type = 'best_documentation';
        $this->Award->sort_order = 2;
        $this->Award->save();
        if (!valid_id($this->Award->award_id ?? null)) {
            throw new \RuntimeException('failed to seed default award');
        }

        // F25: one best_in_field champion per active system field. ensure_system_fields() created
        // the fields above (same transaction), so read them back to pin each champion to its
        // taxonomy id. Field-scoped types are intentionally per-competition (presets skip them).
        $this->db->Clear();
        $fr = $this->db->query("SELECT taxonomy_id, name FROM " . DB_PREFIX . "as_taxonomy WHERE competition_id = $cid AND (is_system = 1 OR ladder_award_id IS NOT NULL) AND active = 1 ORDER BY sort_order, taxonomy_id");
        $system_fields = [];
        while ($fr && $fr->next()) {
            $system_fields[] = ['taxonomy_id' => (int)$fr->taxonomy_id, 'name' => (string)$fr->name];
        }
        $award_sort = 3;
        foreach ($system_fields as $sf) {
            $this->Award->clear();
            $this->Award->competition_id    = $cid;
            $this->Award->name              = 'Champion of ' . $sf['name'];
            $this->Award->award_type        = 'best_in_field';
            $this->Award->field_taxonomy_id = $sf['taxonomy_id'];
            $this->Award->sort_order        = $award_sort++;
            $this->Award->save();
            if (!valid_id($this->Award->award_id ?? null)) {
                throw new \RuntimeException('failed to seed field champion award');
            }
        }
    }

    // ------------------------------------------------------------------
    // Taxonomy (Field/Category/Subcategory tree)
    // ------------------------------------------------------------------

    public function SaveTaxonomy($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }
        if ($long = $this->name_too_long($request['Name'] ?? '')) {
            return InvalidParameter($long);
        }

        $this->invalidate_results_cache($competition_id); // F14
        $this->Taxonomy->clear();
        $is_system = false;
        if (valid_id($request['TaxonomyId'] ?? null)) {
            $this->Taxonomy->taxonomy_id = (int)$request['TaxonomyId'];
            if (!$this->Taxonomy->find()) {
                return InvalidParameter('Taxonomy not found');
            }
            if ((int)$this->Taxonomy->competition_id !== $competition_id) {
                return NoAuthorization();
            }
            // is_system=1 is the canonical lock signal (ladder_award_id fallback for old rows).
            $is_system = (!empty($this->Taxonomy->is_system) || !empty($this->Taxonomy->ladder_award_id));
        } else {
            $this->Taxonomy->competition_id = $competition_id;
        }
        // System fields (ladder-linked) cannot be re-parented or renamed; only description + active are editable.
        $clear_parent = false;
        if (!$is_system) {
            $is_new = !valid_id($request['TaxonomyId'] ?? null);
            // An edit that does not mention the parent leaves the node where it is.
            if ($is_new || array_key_exists('ParentId', $request)) {
                $parent_id = valid_id($request['ParentId'] ?? null) ? (int)$request['ParentId'] : 0;
                if ($parent_id > 0) {
                    if (!$is_new && ($parent_id === (int)$request['TaxonomyId']
                        || in_array($parent_id, $this->collect_taxonomy_descendants((int)$request['TaxonomyId']), true))) {
                        return InvalidParameter('A field cannot be moved inside itself.');
                    }
                    // F7: the parent must exist within this same competition (no cross-competition reparent).
                    $this->db->Clear();
                    $rvp = $this->db->query("SELECT taxonomy_id FROM " . DB_PREFIX . "as_taxonomy WHERE taxonomy_id = " . $parent_id . " AND competition_id = $competition_id LIMIT 1");
                    if (!$rvp || !$rvp->next()) {
                        return InvalidParameter('Parent field does not belong to this competition.');
                    }
                    $this->Taxonomy->parent_id = $parent_id;
                } else {
                    // A new root needs nothing: the column defaults to NULL. yapo drops null on UPDATE,
                    // so an existing node is moved to the root by the raw UPDATE after save().
                    $clear_parent = !$is_new;
                }
                $this->Taxonomy->depth = $this->compute_taxonomy_depth($parent_id, $competition_id);
            }
            $this->Taxonomy->name = trim($request['Name'] ?? '') ?: 'Untitled';
        }
        $this->Taxonomy->description = $request['Description'] ?? '';
        if (isset($request['SortOrder']) && !$is_system) {
            $this->Taxonomy->sort_order = (int)$request['SortOrder'];
        }
        if (array_key_exists('Active', $request)) {
            $this->Taxonomy->active = !empty($request['Active']) ? 1 : 0;
        }
        // F21: clear stale PDO bindings left by the parent-validation query above before save(),
        // matching the SaveEntry guard — otherwise the INSERT can silently fail.
        $this->db->Clear();
        $this->Taxonomy->save();
        if (!valid_id($this->Taxonomy->taxonomy_id ?? null)) {
            return ProcessingError('Failed to save field.');
        }
        $taxonomy_id = (int)$this->Taxonomy->taxonomy_id;
        if ($clear_parent) {
            $this->db->Clear();
            $this->db->query("UPDATE " . DB_PREFIX . "as_taxonomy SET parent_id = NULL WHERE taxonomy_id = $taxonomy_id AND competition_id = $competition_id");
        }
        return Success($taxonomy_id);
    }

    // Idempotent: insert any system field rows missing for this competition, by ladder_award_id.
    private function ensure_system_fields($competition_id)
    {
        $cid = (int)$competition_id;
        if (!valid_id($cid)) {
            return;
        }
        $this->db->Clear();
        // F12: dedupe by the system-field signal regardless of depth, so a system row that was
        // somehow re-parented to depth>0 can't trigger a duplicate insert. is_system=1 is the
        // canonical lock signal; ladder_award_id IS NOT NULL is the defensive fallback.
        $rs = $this->db->query("SELECT ladder_award_id FROM " . DB_PREFIX . "as_taxonomy WHERE competition_id = $cid AND (is_system = 1 OR ladder_award_id IS NOT NULL)");
        $present = [];
        while ($rs && $rs->next()) {
            if ($rs->ladder_award_id) {
                $present[(int)$rs->ladder_award_id] = true;
            }
        }
        foreach (self::SYSTEM_FIELDS as $idx => $f) {
            if (isset($present[$f['ladder']])) {
                continue;
            }
            $this->Taxonomy->clear();
            $this->Taxonomy->competition_id  = $cid;
            $this->Taxonomy->parent_id       = null;
            $this->Taxonomy->name            = $f['name'];
            $this->Taxonomy->description     = $f['desc'];
            $this->Taxonomy->depth           = 0;
            $this->Taxonomy->sort_order      = $idx;
            $this->Taxonomy->active          = 1;
            $this->Taxonomy->ladder_award_id = $f['ladder'];
            $this->Taxonomy->master_award_id = $f['master'];
            $this->Taxonomy->is_system       = 1;
            $this->db->Clear();
            $this->Taxonomy->save();
            if (!valid_id($this->Taxonomy->taxonomy_id ?? null)) {
                // F24: idempotent against UNIQUE(competition_id, ladder_award_id) — a concurrent
                // create or migration re-run may have inserted this system row already, tripping the
                // dup-key constraint (yapo swallows the error into no-id). Treat an existing row as
                // 'already present' rather than aborting the enclosing transaction (F13); only a
                // genuinely-absent row is a real failure.
                $this->db->Clear();
                $ex = $this->db->query("SELECT taxonomy_id FROM " . DB_PREFIX . "as_taxonomy WHERE competition_id = $cid AND ladder_award_id = " . (int)$f['ladder'] . " LIMIT 1");
                if ($ex && $ex->next()) {
                    continue;
                }
                throw new \RuntimeException('failed to seed system field');
            }
        }
    }

    private function compute_taxonomy_depth($parent_id, $competition_id)
    {
        if (!valid_id($parent_id)) {
            return 0;
        }
        $pid = (int)$parent_id;
        $cid = (int)$competition_id;
        // F7: scope the parent lookup to the competition so a parent from another competition
        // can never seed a depth (the SaveTaxonomy caller already rejects an absent parent).
        $this->db->Clear();
        $rs = $this->db->query("SELECT depth FROM " . DB_PREFIX . "as_taxonomy WHERE taxonomy_id = $pid AND competition_id = $cid LIMIT 1");
        if ($rs && $rs->next()) {
            return min(2, ((int)$rs->depth) + 1);
        }
        return 0;
    }

    public function DeleteTaxonomy($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $taxonomy_id    = (int)($request['TaxonomyId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }
        if (!valid_id($taxonomy_id)) {
            return InvalidParameter('TaxonomyId required');
        }
        $this->invalidate_results_cache($competition_id); // F14

        // F26: the taxonomy must exist AND belong to this competition. Without this branch a bad or
        // foreign id fell through, ran an unscoped descendant walk, and returned Success having
        // deleted nothing — masking the error. Resolve the row once, then apply the system-field lock.
        $this->db->Clear();
        $rs = $this->db->query("SELECT is_system, ladder_award_id FROM " . DB_PREFIX . "as_taxonomy WHERE taxonomy_id = $taxonomy_id AND competition_id = $competition_id LIMIT 1");
        if (!$rs || !$rs->next()) {
            return InvalidParameter('Taxonomy not found');
        }
        // System fields (is_system=1 / ladder-linked) can only be deactivated, never deleted.
        if (!empty($rs->is_system) || !empty($rs->ladder_award_id)) {
            return InvalidParameter('System fields cannot be deleted; deactivate instead.');
        }

        // Walk descendants and delete bottom-up, then clear all dangling references.
        $ids = $this->collect_taxonomy_descendants($taxonomy_id);
        $ids[] = $taxonomy_id;
        $id_list = implode(',', array_map('intval', $ids));
        if ($needed = $this->needed_by_awards($competition_id, 'taxonomy', $ids, count($ids) > 1 ? 'this or something inside it' : 'this')) {
            return InvalidParameter($needed);
        }

        // F10/F11: entry-detach + award/judge reference cleanup + delete must be atomic, else a
        // partial failure leaves awards/judges pointing at fields that no longer exist.
        if (!$this->db->Begin()) {
            return ProcessingError('Could not start a transaction to delete field');
        }
        try {
            $this->db->Clear();
            // F60: detached entries use taxonomy_id = NULL (the unassigned sentinel), not 0.
            $this->db->query("UPDATE " . DB_PREFIX . "as_entry SET taxonomy_id = NULL WHERE taxonomy_id IN ($id_list) AND competition_id = $competition_id");
            // F15: NULL any award pinned to a deleted field, and prune the ids from judge assignments.
            $this->db->query("UPDATE " . DB_PREFIX . "as_award SET field_taxonomy_id = NULL WHERE field_taxonomy_id IN ($id_list) AND competition_id = $competition_id");
            $this->prune_taxonomy_from_judges($competition_id, $ids);
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_taxonomy WHERE taxonomy_id IN ($id_list) AND competition_id = $competition_id");
            $this->db->Commit();
        } catch (\Throwable $e) {
            $this->db->Rollback();
            return ProcessingError('Failed to delete field');
        }
        return Success();
    }

    private function collect_taxonomy_descendants($parent_id)
    {
        $out = [];
        $frontier = [(int)$parent_id];
        while (!empty($frontier)) {
            $list = implode(',', array_map('intval', $frontier));
            $this->db->Clear();
            $rs = $this->db->query("SELECT taxonomy_id FROM " . DB_PREFIX . "as_taxonomy WHERE parent_id IN ($list)");
            $frontier = [];
            while ($rs && $rs->next()) {
                $out[] = (int)$rs->taxonomy_id;
                $frontier[] = (int)$rs->taxonomy_id;
            }
        }
        return $out;
    }

    // F15: remove a set of (deleted) taxonomy ids from every judge's field assignment on a
    // competition, keeping the legacy scalar field_taxonomy_id in sync with the pruned JSON list.
    // Caller is responsible for the surrounding transaction.
    private function prune_taxonomy_from_judges($competition_id, $deleted_ids)
    {
        $cid = (int)$competition_id;
        $del = [];
        foreach ((array)$deleted_ids as $d) {
            $di = (int)$d;
            if ($di > 0) {
                $del[$di] = true;
            }
        }
        if (empty($del) || !valid_id($cid)) {
            return;
        }
        // Collect the rewrites first, then apply — don't issue UPDATEs while walking the DataSet.
        $this->db->Clear();
        $rs = $this->db->query("SELECT judge_id, field_taxonomy_id, field_taxonomy_ids FROM " . DB_PREFIX . "as_judge WHERE competition_id = $cid");
        $pending = [];
        while ($rs && $rs->next()) {
            $jid = (int)$rs->judge_id;
            $ids = $rs->field_taxonomy_ids ? json_decode((string)$rs->field_taxonomy_ids, true) : [];
            if (!is_array($ids) || empty($ids)) {
                $ids = $rs->field_taxonomy_id ? [(int)$rs->field_taxonomy_id] : [];
            }
            $ids  = array_values(array_filter(array_map('intval', $ids)));
            $kept = array_values(array_filter($ids, function ($v) use ($del) {
                return !isset($del[$v]);
            }));
            if ($kept !== $ids) {
                $pending[$jid] = $kept;
            }
        }
        foreach ($pending as $jid => $kept) {
            // #65: parameterized instead of addslashes()-interpolated. A null scalar binds as SQL
            // NULL (clears the legacy field_taxonomy_id when no fields remain).
            $this->db->Clear();
            $this->db->query(
                "UPDATE " . DB_PREFIX . "as_judge SET field_taxonomy_ids = :ids, field_taxonomy_id = :scalar "
                . "WHERE judge_id = :jid AND competition_id = :cid",
                [
                    ':ids'    => json_encode($kept ? $kept : []),
                    ':scalar' => $kept ? (int)$kept[0] : null,
                    ':jid'    => (int)$jid,
                    ':cid'    => $cid,
                ]
            );
        }
    }

    public function ReorderTaxonomy($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }
        $tree = $request['Tree'] ?? null;
        if (!is_array($tree)) {
            return InvalidParameter('Tree array required');
        }
        $this->invalidate_results_cache($competition_id); // F14

        // Flatten the client tree into (taxonomy_id, parent_id, depth, sort_order) tuples,
        // then apply all moves in a single batched UPDATE (was one round-trip per node).
        $rows = [];
        $this->apply_tree_reorder($tree, null, 0, $competition_id, $rows);
        if (empty($rows)) {
            return Success();
        }

        // F7: every taxonomy id and every referenced parent id must belong to this competition
        // before we build the UPDATE — a foreign id would otherwise be silently re-parented.
        $referenced = [];
        foreach ($rows as $r) {
            $referenced[(int)$r['tid']] = true;
            if (!is_null($r['pid'])) {
                $referenced[(int)$r['pid']] = true;
            }
        }
        if (!empty($referenced)) {
            $ref_csv = implode(',', array_map('intval', array_keys($referenced)));
            $this->db->Clear();
            $chk = $this->db->query("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "as_taxonomy WHERE taxonomy_id IN ($ref_csv) AND competition_id = " . (int)$competition_id);
            $found = ($chk && $chk->next()) ? (int)$chk->cnt : 0;
            if ($found !== count($referenced)) {
                return InvalidParameter('Reorder references a field outside this competition.');
            }
        }

        // F12: locked system fields (is_system=1 / ladder-linked) must stay at the tree root —
        // a client reorder must never re-parent or re-depth them. Pin them to parent_id=NULL,
        // depth=0 regardless of what the tree says (sort_order may still follow the client order).
        $system_ids = [];
        $tid_csv = implode(',', array_map(function ($r) {
            return (int)$r['tid'];
        }, $rows));
        if ($tid_csv !== '') {
            $this->db->Clear();
            $sr = $this->db->query("SELECT taxonomy_id FROM " . DB_PREFIX . "as_taxonomy WHERE taxonomy_id IN ($tid_csv) AND competition_id = " . (int)$competition_id . " AND (is_system = 1 OR ladder_award_id IS NOT NULL)");
            while ($sr && $sr->next()) {
                $system_ids[(int)$sr->taxonomy_id] = true;
            }
        }

        $ids        = [];
        $parent_case = '';
        $depth_case  = '';
        $sort_case   = '';
        foreach ($rows as $r) {
            $tid = (int)$r['tid'];
            if (isset($system_ids[$tid])) {
                $pid = 'NULL';
                $d   = 0;
            } else {
                $pid = is_null($r['pid']) ? 'NULL' : (int)$r['pid'];
                $d   = (int)$r['depth'];
            }
            $s   = (int)$r['sort'];
            $ids[] = $tid;
            $parent_case .= " WHEN $tid THEN $pid";
            $depth_case  .= " WHEN $tid THEN $d";
            $sort_case   .= " WHEN $tid THEN $s";
        }
        $id_list = implode(',', $ids);
        $this->db->Clear();
        $this->db->query(
            "UPDATE " . DB_PREFIX . "as_taxonomy SET "
            . "parent_id = CASE taxonomy_id$parent_case END, "
            . "depth = CASE taxonomy_id$depth_case END, "
            . "sort_order = CASE taxonomy_id$sort_case END "
            . "WHERE taxonomy_id IN ($id_list) AND competition_id = " . (int)$competition_id
        );
        return Success();
    }

    private function apply_tree_reorder($nodes, $parent_id, $depth, $competition_id, &$rows)
    {
        $sort = 0;
        foreach ($nodes as $node) {
            $tid = (int)($node['TaxonomyId'] ?? 0);
            if (!valid_id($tid)) {
                continue;
            }
            $rows[] = [
                'tid'   => $tid,
                'pid'   => is_null($parent_id) ? null : (int)$parent_id,
                'depth' => min(2, $depth),
                'sort'  => $sort,
            ];
            $sort++;
            // #34: 3-level model (depth 0/1/2). Stop descending once children would land at
            // depth 3 — don't just clamp the stored depth, actually prune the deeper subtree.
            if ($depth < 2 && !empty($node['Children']) && is_array($node['Children'])) {
                $this->apply_tree_reorder($node['Children'], $tid, $depth + 1, $competition_id, $rows);
            }
        }
    }

    public function GetTaxonomy($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!valid_id($competition_id)) {
            return InvalidParameter('CompetitionId required');
        }
        // How it is judged is no secret: entrants plan their work around it.
        if (!$this->authorize_rules($request['Token'] ?? '', $competition_id)) {
            return NoAuthorization();
        }
        return Success($this->taxonomy_rows($competition_id));
    }

    private function taxonomy_rows($competition_id)
    {
        $competition_id = (int)$competition_id;
        $this->db->Clear();
        $rs = $this->db->query("SELECT * FROM " . DB_PREFIX . "as_taxonomy WHERE competition_id = $competition_id ORDER BY depth, sort_order, taxonomy_id");
        $flat = [];
        while ($rs && $rs->next()) {
            $flat[] = [
                'TaxonomyId'    => (int)$rs->taxonomy_id,
                'ParentId'      => $rs->parent_id ? (int)$rs->parent_id : null,
                'Name'          => $rs->name,
                'Description'   => $rs->description,
                'Depth'         => (int)$rs->depth,
                'SortOrder'     => (int)$rs->sort_order,
                'Active'        => (int)($rs->active ?? 1),
                'LadderAwardId' => $rs->ladder_award_id ? (int)$rs->ladder_award_id : null,
                'MasterAwardId' => $rs->master_award_id ? (int)$rs->master_award_id : null,
                'IsSystem'      => (!empty($rs->is_system) || $rs->ladder_award_id) ? 1 : 0,
            ];
        }
        return $flat;
    }

    // ------------------------------------------------------------------
    // Criteria
    // ------------------------------------------------------------------

    public function SaveCriterion($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }
        if ($long = $this->name_too_long($request['Name'] ?? '')) {
            return InvalidParameter($long);
        }
        $weight = $request['Weight'] ?? 1;
        if (!is_numeric($weight) || $weight < 0 || $weight > 100) {
            return InvalidParameter('The weight must be a number from 0 to 100. A weight of 0 is scored but does not count.');
        }
        if (round((float)$weight, 2) == 0) {
            $others = 0;
            foreach ($this->criteria_rows($competition_id) as $c) {
                $others += $c['CriterionId'] === (int)($request['CriterionId'] ?? 0) ? 0 : $c['Weight'];
            }
            if ($others <= 0) {
                return InvalidParameter('At least one criterion must have a weight above 0.');
            }
        }
        $this->invalidate_results_cache($competition_id); // F14
        $this->Criterion->clear();
        if (valid_id($request['CriterionId'] ?? null)) {
            $this->Criterion->criterion_id = (int)$request['CriterionId'];
            if (!$this->Criterion->find()) {
                return InvalidParameter();
            }
            if ((int)$this->Criterion->competition_id !== $competition_id) {
                return NoAuthorization();
            }
        } else {
            $this->Criterion->competition_id = $competition_id;
        }
        $this->Criterion->name        = trim($request['Name'] ?? 'Criterion');
        $this->Criterion->description = $request['Description'] ?? '';
        $this->Criterion->weight      = round((float)$weight, 2);
        // An edit that sends no order keeps the one it has.
        if (isset($request['SortOrder'])) {
            $this->Criterion->sort_order = (int)$request['SortOrder'];
        } elseif (!valid_id($request['CriterionId'] ?? null)) {
            $this->Criterion->sort_order = $this->next_sort_order('as_criterion', $competition_id);
        }
        $this->db->Clear();
        $this->Criterion->save();
        return Success((int)$this->Criterion->criterion_id);
    }

    // A name longer than its column is cut or, in strict mode, not saved at all, and save() reports neither.
    private function name_too_long($name, $max = 120)
    {
        return mb_strlen(trim((string)$name)) > $max ? "That name is too long. Use at most $max characters." : '';
    }

    // Names of the awards whose rules need one of these: ids of fields and categories ('taxonomy'), a
    // criterion ('criterion') or a division ('division'). Without it they would quietly match no one.
    private function awards_using($competition_id, $kind, $ids)
    {
        $keys  = ['taxonomy' => ['field_taxonomy_id', 'category_taxonomy_id', 'taxonomy_id'], 'criterion' => ['criterion_id'], 'division' => ['division_id']][$kind];
        $ids   = array_map('intval', (array)$ids);
        $other = $kind === 'criterion' ? array_values(array_filter($this->criteria_rows($competition_id), function ($c) use ($ids) {
            return !in_array($c['CriterionId'], $ids, true);
        })) : [];
        $out = [];
        foreach ($this->award_rows($competition_id) as $a) {
            $rules   = $this->extract_rules($a);
            $ranking = $rules['ranking'] ?? [];
            $nodes   = array_merge($rules['eligibility'] ?? [], $rules['tiebreakers'] ?? []);
            if (($ranking['mode'] ?? '') === 'criterion_only') {
                $nodes[] = $ranking;
            }
            // Its own weights still work without one criterion, unless that was the only one counting.
            if (($ranking['mode'] ?? '') === 'weighted') {
                $counting = array_keys(array_filter($ranking['weights'] ?? [], function ($w) {
                    return (float)$w > 0;
                }));
                if (count($counting) === 1) {
                    $nodes[] = ['criterion_id' => $counting[0]];
                }
            }
            foreach ($nodes as $node) {
                foreach ($keys as $key) {
                    $id = $node[$key] ?? 0;
                    if ($id === 'documentation') { // whichever criterion is called that
                        $id = $this->resolve_criterion_id($id, $other) ? 0 : $this->resolve_criterion_id($id, $this->criteria_rows($competition_id));
                    }
                    if ((int)$id > 0 && in_array((int)$id, $ids, true)) {
                        $out[$a['AwardId']] = $a['Name'];
                    }
                }
            }
        }
        return array_values($out);
    }

    // Why these cannot go while awards need them, or ''.
    private function needed_by_awards($competition_id, $kind, $ids, $what)
    {
        $awards = $ids ? $this->awards_using($competition_id, $kind, $ids) : [];
        return $awards ? (count($awards) === 1 ? 'The award ' : 'The awards ') . implode(', ', $awards) . (count($awards) === 1 ? ' uses ' : ' use ') . $what
            . '. Change or delete ' . (count($awards) === 1 ? 'that award' : 'those awards') . ' first.' : '';
    }

    // The fields and categories officers added: everything a taxonomy preset replaces.
    private function replaceable_taxonomy_ids($competition_id)
    {
        return array_column(array_filter($this->taxonomy_rows($competition_id), function ($t) {
            return !$t['IsSystem'] && !$t['LadderAwardId'];
        }), 'TaxonomyId');
    }

    // Position after the last row of one of the competition's ordered lists.
    private function next_sort_order($table, $competition_id)
    {
        $this->db->Clear();
        $rs = $this->db->query("SELECT COALESCE(MAX(sort_order), -1) + 1 AS next FROM " . DB_PREFIX . $table . " WHERE competition_id = " . (int)$competition_id);
        return ($rs && $rs->next()) ? (int)$rs->next : 0;
    }

    public function DeleteCriterion($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $criterion_id   = (int)($request['CriterionId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }
        if ($needed = $this->needed_by_awards($competition_id, 'criterion', $criterion_id, 'this criterion')) {
            return InvalidParameter($needed);
        }
        $this->invalidate_results_cache($competition_id); // F14
        // F10/F11: scores + criterion delete must be atomic (else orphaned scores linger).
        if (!$this->db->Begin()) {
            return ProcessingError('Could not start a transaction to delete criterion');
        }
        try {
            $this->db->Clear();
            $this->db->query("DELETE s FROM " . DB_PREFIX . "as_score s INNER JOIN " . DB_PREFIX . "as_criterion c ON c.criterion_id = s.criterion_id WHERE s.criterion_id = $criterion_id AND c.competition_id = $competition_id");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_criterion WHERE criterion_id = $criterion_id AND competition_id = $competition_id");
            $this->db->Commit();
        } catch (\Throwable $e) {
            $this->db->Rollback();
            return ProcessingError('Failed to delete criterion');
        }
        return Success();
    }

    public function GetCriteria($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        // How it is judged is no secret: entrants plan their work around it.
        if (!$this->authorize_rules($request['Token'] ?? '', $competition_id)) {
            return NoAuthorization();
        }
        return Success($this->criteria_rows($competition_id));
    }

    private function criteria_rows($competition_id)
    {
        $competition_id = (int)$competition_id;
        $this->db->Clear();
        $rs = $this->db->query("SELECT * FROM " . DB_PREFIX . "as_criterion WHERE competition_id = $competition_id ORDER BY sort_order, criterion_id");
        $out = [];
        while ($rs && $rs->next()) {
            $out[] = [
                'CriterionId' => (int)$rs->criterion_id,
                'Name'        => $rs->name,
                'Description' => $rs->description,
                'Weight'      => (float)$rs->weight,
                'SortOrder'   => (int)$rs->sort_order,
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Divisions: the tiers of a competition (Novice, Dragonmaster, ...). A division can ask that an
    // artisan holds no more than a given rank on some of the ladders.
    // ------------------------------------------------------------------

    public function GetDivisions($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!$this->authorize_rules($request['Token'] ?? '', $competition_id)) {
            return NoAuthorization();
        }
        return Success($this->division_rows($competition_id));
    }

    private function division_rows($competition_id)
    {
        $this->db->Clear();
        $rs  = $this->db->query("SELECT * FROM " . DB_PREFIX . "as_division WHERE competition_id = " . (int)$competition_id . " ORDER BY sort_order, division_id");
        $out = [];
        while ($rs && $rs->next()) {
            $out[] = [
                'DivisionId'  => (int)$rs->division_id,
                'Name'        => (string)$rs->name,
                'Description' => (string)$rs->description,
                'Caps'        => json_decode((string)$rs->caps, true) ?: [],
            ];
        }
        return $out;
    }

    // Officers and the seated judges set up the divisions, until the results are out. A judge with an
    // entry of their own does not: they would be drawing the line they are measured against.
    private function may_edit_divisions($token, $competition_id)
    {
        $ctx = $this->viewer_context($token, $competition_id);
        return $ctx['is_admin'] || ($ctx['is_judge'] && !$this->entrant_fields((int)$ctx['mundane_id'], $competition_id, [])['entries']);
    }

    private function competition_is_closed($competition_id)
    {
        $this->db->Clear();
        $rs = $this->db->query("SELECT status FROM " . DB_PREFIX . "as_competition WHERE competition_id = " . (int)$competition_id);
        return $rs && $rs->next() && (string)$rs->status === 'closed';
    }

    // Ladder limits as they are stored (ladder award_id => rank, blanks left out), or a message.
    private function clean_caps($caps)
    {
        $caps = is_array($caps) ? $caps : json_decode((string)$caps, true);
        $out  = [];
        foreach (is_array($caps) ? $caps : [] as $ladder => $max) {
            if ($max === '' || $max === null) {
                continue;
            }
            if (!in_array((int)$ladder, array_column(self::SYSTEM_FIELDS, 'ladder'), true) || !is_numeric($max) || $max != (int)$max || $max < 0 || $max > 10) {
                return 'Ladder limits are whole numbers from 0 to 10. Leave a ladder blank for no limit.';
            }
            $out[(int)$ladder] = (int)$max;
        }
        ksort($out);
        return $out;
    }

    // Which limits an artisan is past, in words ("Dragon 7, limit 5"), or ''. $held is ladder award_id
    // => rank, as compute_ladder_counts_for_participants gives it: a Master is one above the top rank.
    private function over_caps($held, $caps)
    {
        $over = [];
        foreach (self::SYSTEM_FIELDS as $f) {
            $has = (int)($held[$f['ladder']] ?? 0);
            if (is_numeric($caps[$f['ladder']] ?? null) && $has > (int)$caps[$f['ladder']]) {
                $over[] = ($has > 10 ? 'Master ' . $f['name'] : $f['name'] . ' ' . $has) . ', limit ' . (int)$caps[$f['ladder']];
            }
        }
        return implode('; ', $over);
    }

    // {DivisionId?, Name, Description, Caps, AddAward?} -> {DivisionId, Award}. AddAward gives a new
    // division an award of its own; awards are for officers, so it is ignored for a judge.
    public function SaveDivision($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $division_id    = (int)($request['DivisionId'] ?? 0);
        if (!$this->may_edit_divisions($request['Token'] ?? '', $competition_id)) {
            return NoAuthorization();
        }
        if ($this->competition_is_closed($competition_id)) {
            return InvalidParameter('The results are published. Reopen judging to change the divisions.');
        }
        $name = trim((string)($request['Name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            return InvalidParameter('Give the division a name of at most 80 characters.');
        }
        $caps = $this->clean_caps($request['Caps'] ?? []);
        if (is_string($caps)) {
            return InvalidParameter($caps);
        }
        $have = array_column($this->division_rows($competition_id), 'Name', 'DivisionId');
        if ($division_id > 0 && !isset($have[$division_id])) {
            return InvalidParameter('This division no longer exists. Reload the page.');
        }
        foreach ($have as $id => $taken) {
            if ($id !== $division_id && mb_strtolower($taken) === mb_strtolower($name)) {
                return InvalidParameter('There is already a division called ' . $taken . '.');
            }
        }
        $this->invalidate_results_cache($competition_id);
        $sort = $this->next_sort_order('as_division', $competition_id);
        $bind = [':name' => $name, ':descr' => mb_substr(trim((string)($request['Description'] ?? '')), 0, 500), ':caps' => json_encode((object)$caps)];
        $this->db->Clear();
        if ($division_id > 0) {
            $this->db->query("UPDATE " . DB_PREFIX . "as_division SET name = :name, description = :descr, caps = :caps WHERE division_id = $division_id AND competition_id = $competition_id", $bind);
        } else {
            $this->db->query("INSERT INTO " . DB_PREFIX . "as_division (competition_id, name, description, caps, sort_order) VALUES ($competition_id, :name, :descr, :caps, $sort)", $bind);
        }
        $saved = array_column($this->division_rows($competition_id), null, 'Name')[$name] ?? null;
        if (!$saved || $saved['Caps'] != $caps) {
            return ProcessingError('The division was not saved. Try again.');
        }
        $award = '';
        if ($division_id === 0 && !empty($request['AddAward']) && $this->check_auth($request['Token'], $competition_id)) {
            $award = "Best $name Entry";
            $rules = ['preset' => 'custom', 'eligibility' => [['kind' => 'division', 'division_id' => $saved['DivisionId']]], 'ranking' => ['mode' => 'single_best'], 'tiebreakers' => [], 'winners' => ['mode' => 'single']];
            $there = null;
            foreach ($this->award_rows($competition_id) as $a) {
                // The starting novice award used to be called Best Novice.
                if (mb_strtolower($a['Name']) === mb_strtolower($award) || ($a['AwardType'] === 'best_novice' && mb_strtolower($a['Name']) === mb_strtolower("Best $name"))) {
                    $there = $a;
                }
            }
            if (!$there) {
                $made  = $this->SaveAward(['Token' => $request['Token'], 'CompetitionId' => $competition_id, 'Name' => $award, 'AwardType' => 'custom', 'Rules' => $rules]);
                $award = $made['Status'] == 0 ? $award : '';
            } elseif ($there['AwardType'] === 'best_novice') {
                // The novice award every competition starts with: it is for this division now.
                $award = $there['Name'];
                $this->db->Clear();
                $this->db->query("UPDATE " . DB_PREFIX . "as_award SET award_type = 'custom', rules = :rules WHERE award_id = " . (int)$there['AwardId'], [':rules' => json_encode($rules)]);
            } else {
                $award = '';
            }
        }
        return Success(['DivisionId' => $saved['DivisionId'], 'Award' => $award]);
    }

    // Its entries stay in the competition without a division, and the review lists them.
    public function DeleteDivision($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $division_id    = (int)($request['DivisionId'] ?? 0);
        if (!$this->may_edit_divisions($request['Token'] ?? '', $competition_id)) {
            return NoAuthorization();
        }
        if ($this->competition_is_closed($competition_id)) {
            return InvalidParameter('The results are published. Reopen judging to change the divisions.');
        }
        if ($needed = $this->needed_by_awards($competition_id, 'division', $division_id, 'this division')) {
            return InvalidParameter($needed);
        }
        $this->invalidate_results_cache($competition_id);
        $this->db->Clear();
        $this->db->query("UPDATE " . DB_PREFIX . "as_entry SET division_id = NULL WHERE division_id = $division_id AND competition_id = $competition_id");
        $this->db->query("DELETE FROM " . DB_PREFIX . "as_division WHERE division_id = $division_id AND competition_id = $competition_id");
        return Success();
    }

    // ------------------------------------------------------------------
    // Participants
    // ------------------------------------------------------------------

    public function SaveParticipant($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }
        if ($long = $this->name_too_long($request['Persona'] ?? '')) {
            return InvalidParameter($long);
        }

        $this->invalidate_results_cache($competition_id); // F14
        $this->Participant->clear();
        if (valid_id($request['ParticipantId'] ?? null)) {
            $this->Participant->participant_id = (int)$request['ParticipantId'];
            if (!$this->Participant->find()) {
                return InvalidParameter();
            }
            if ((int)$this->Participant->competition_id !== $competition_id) {
                return NoAuthorization();
            }
        } else {
            $this->Participant->competition_id = $competition_id;
        }
        // F9: yapo drops null from UPDATE, so clearing a linked mundane/park would never persist.
        // House rule: assign '' (not null) to clear a nullable INT column via the active record.
        $mid = valid_id($request['MundaneId'] ?? null) ? (int)$request['MundaneId'] : 0;
        $this->Participant->mundane_id = $mid > 0 ? $mid : '';
        $this->Participant->persona    = trim($request['Persona'] ?? '');
        // ParkId: explicit override > linked Mundane's home park > cleared.
        if (valid_id($request['ParkId'] ?? null)) {
            $this->Participant->park_id = (int)$request['ParkId'];
        } elseif ($mid > 0) {
            $this->db->Clear();
            $rsm = $this->db->query("SELECT park_id FROM " . DB_PREFIX . "mundane WHERE mundane_id = $mid LIMIT 1");
            $this->Participant->park_id = ($rsm && $rsm->next() && valid_id($rsm->park_id)) ? (int)$rsm->park_id : '';
        } else {
            $this->Participant->park_id = '';
        }
        // Notes are only changed by a caller that sends them.
        if (array_key_exists('Notes', $request)) {
            $this->Participant->notes = (string)$request['Notes'];
        }
        // F21: clear stale PDO bindings left by the home-park lookup above before save(), matching
        // the SaveEntry guard — otherwise the INSERT can silently fail.
        $this->db->Clear();
        $this->Participant->save();
        return Success((int)$this->Participant->participant_id);
    }

    public function DeleteParticipant($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $participant_id = (int)($request['ParticipantId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }
        $this->invalidate_results_cache($competition_id); // F14
        // F10/F11: scores + entries + participant must be removed atomically.
        if (!$this->db->Begin()) {
            return ProcessingError('Could not start a transaction to delete participant');
        }
        try {
            $this->db->Clear();
            $this->db->query("DELETE s FROM " . DB_PREFIX . "as_score s INNER JOIN " . DB_PREFIX . "as_entry e ON s.entry_id = e.entry_id WHERE e.participant_id = $participant_id AND e.competition_id = $competition_id");
            $this->db->query("DELETE er FROM " . DB_PREFIX . "as_entry_recommendation er INNER JOIN " . DB_PREFIX . "as_entry e ON e.entry_id = er.entry_id WHERE e.participant_id = $participant_id AND e.competition_id = $competition_id");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_entry WHERE participant_id = $participant_id AND competition_id = $competition_id");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_participant WHERE participant_id = $participant_id AND competition_id = $competition_id");
            $this->db->Commit();
        } catch (\Throwable $e) {
            $this->db->Rollback();
            return ProcessingError('Failed to delete participant');
        }
        return Success();
    }

    public function GetParticipants($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        // F2: gate cross-kingdom reads via the lib's single read-authorization authority.
        if (!$this->authorize_read($request['Token'] ?? '', $competition_id, $ctx)) {
            return NoAuthorization();
        }
        // F5: apply the SAME blind redaction GetEntries uses — any non-admin viewer under anonymous
        // judging sees the roster de-identified (Persona -> 'Artisan #{id}', no MundaneId/park, no
        // guild-ladder columns) so the participant list can't be cross-referenced to unmask entries.
        $hide_identity = ($this->entrant_names_hidden($competition_id) && !$ctx['is_admin']);
        // Notes are private management data: officers only.
        return Success($this->participant_rows($competition_id, $hide_identity, $ctx['is_admin']));
    }

    // Hidden names are not in name order either: that would hint at who is who.
    private function participant_rows($competition_id, $hide_identity, $with_notes)
    {
        $competition_id = (int)$competition_id;
        $this->db->Clear();
        $rs = $this->db->query("
			SELECT p.*, m.persona AS mundane_persona, k.name AS park_name
			FROM " . DB_PREFIX . "as_participant p
			LEFT JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = p.mundane_id
			LEFT JOIN " . DB_PREFIX . "park    k ON k.park_id    = p.park_id
			WHERE p.competition_id = $competition_id
			ORDER BY " . ($hide_identity ? '' : "COALESCE(NULLIF(p.persona,''), m.persona), ") . "p.participant_id
		");
        $out = [];
        $mids = [];
        while ($rs && $rs->next()) {
            $display_persona = trim((string)$rs->persona) !== '' ? $rs->persona : ($rs->mundane_persona ?? '(unnamed)');
            $mid = $rs->mundane_id ? (int)$rs->mundane_id : null;
            if ($hide_identity) {
                // Notes (private management data) are never surfaced under blind redaction.
                $out[] = [
                    'ParticipantId' => (int)$rs->participant_id,
                    'MundaneId'     => null,
                    'Persona'       => 'Artisan #' . (int)$rs->participant_id,
                    'ParkId'        => null,
                    'ParkName'      => null,
                    'Guilds'        => ['O' => '', 'G' => '', 'D' => '', 'S' => ''],
                ];
                continue;
            }
            if ($mid) {
                $mids[$mid] = true;
            }
            $row = [
                'ParticipantId' => (int)$rs->participant_id,
                'MundaneId'     => $mid,
                'Persona'       => $display_persona,
                'ParkId'        => $rs->park_id ? (int)$rs->park_id : null,
                'ParkName'      => $rs->park_name,
                'Guilds'        => ['O' => '', 'G' => '', 'D' => '', 'S' => ''],
            ];
            if ($with_notes) {
                $row['Notes'] = $rs->notes;
            }
            $out[] = $row;
        }
        // Guild-ladder columns are suppressed under blind redaction (no mundane ids collected).
        if (!$hide_identity) {
            $this->annotate_guild_ladders($out, array_keys($mids), $this->ladder_cutoff($competition_id));
        }
        return $out;
    }

    // Resolve the four A&S guild ladders (Owl/Dragon/Smith/Garber) to their canonical award ids,
    // Master-peerage companion award ids, and max rank. F53: derived from Award::GetLadderMasterMap()
    // by ladder name; the hardcoded SYSTEM_FIELDS ids (22/24/25/26 & 2/4/5/6) survive only as a
    // documented fallback for a schema whose map is missing an entry.
    // Returns: [ ladder_award_id => ['letter'=>'O|G|D|S', 'ladder_id'=>int, 'master_ids'=>[int], 'max_rank'=>int] ]
    private function guild_ladder_specs()
    {
        $letter_for_name = ['Owl' => 'O', 'Garber' => 'G', 'Dragon' => 'D', 'Smith' => 'S'];
        $by_name = [];
        foreach (Award::GetLadderMasterMap() as $lid => $info) {
            $by_name[(string)$info['LadderName']] = ['ladder_id' => (int)$lid] + $info;
        }
        $specs = [];
        foreach (self::SYSTEM_FIELDS as $f) {
            $letter = $letter_for_name[$f['name']] ?? null;
            if ($letter === null) {
                continue;
            }
            $ladder_name = 'Order of the ' . $f['name'];
            if (isset($by_name[$ladder_name])) {
                $info       = $by_name[$ladder_name];
                $ladder_id  = (int)$info['ladder_id'];
                $master_ids = array_values(array_map('intval', (array)$info['MasterAwardIds']));
                $max_rank   = (int)$info['MaxRank'];
            } else {
                // Documented fallback: the hardcoded SYSTEM_FIELDS literals.
                $ladder_id  = (int)$f['ladder'];
                $master_ids = [(int)$f['master']];
                $max_rank   = 10;
            }
            $specs[$ladder_id] = [
                'letter'     => $letter,
                'ladder_id'  => $ladder_id,
                'master_ids' => $master_ids,
                'max_rank'   => $max_rank,
            ];
        }
        return $specs;
    }

    // F22/F49/F53: a single canonical pass over the cohort's ladder/master award history, shared by
    // both ladder readers (annotate_guild_ladders and compute_ladder_counts_for_participants) so we
    // don't run two overlapping queries. Uses the canonical ork_kingdomaward (ka.award_id) join path.
    // Returns: [ mundane_id => [ ladder_award_id => ['rank'=>int (max held), 'master'=>bool] ] ].
    // $before (Y-m-d or '') leaves out awards given on or after that day.
    private function read_guild_ladder_history($mundane_ids, $specs, $before)
    {
        $out = [];
        if (empty($mundane_ids) || empty($specs)) {
            return $out;
        }
        $ladder_ids       = [];  // ladder award_id => true
        $master_to_ladder = [];  // master award_id => ladder award_id
        foreach ($specs as $lid => $spec) {
            $ladder_ids[(int)$lid] = true;
            foreach ($spec['master_ids'] as $maid) {
                $master_to_ladder[(int)$maid] = (int)$lid;
            }
        }
        $all_award_ids = array_unique(array_merge(array_keys($ladder_ids), array_keys($master_to_ladder)));
        if (empty($all_award_ids)) {
            return $out;
        }
        $award_csv = implode(',', array_map('intval', $all_award_ids));
        $mids_csv  = implode(',', array_map('intval', $mundane_ids));

        // F16: memoize per request. build_entry_results resolves the SAME cohort's ladder history
        // twice — GetParticipants -> annotate_guild_ladders, then compute_ladder_counts_for_participants
        // -> here — running the identical JOIN each time. Caching by the exact (mundane-id set,
        // award-id set) collapses it to one query with a byte-identical result. Keyed on sorted sets
        // so call-order/dedup differences can never produce a false cache hit.
        $mids_sorted   = array_map('intval', $mundane_ids);
        sort($mids_sorted);
        $awards_sorted = array_map('intval', $all_award_ids);
        sort($awards_sorted);
        $memo_key = implode(',', $mids_sorted) . '|' . implode(',', $awards_sorted) . '|' . $before;
        if (isset($this->ladder_history_memo[$memo_key])) {
            return $this->ladder_history_memo[$memo_key];
        }

        $this->db->Clear();
        $rs = $this->db->query("
			SELECT a.mundane_id AS mundane_id, ka.award_id AS award_id, MAX(a.`rank`) AS max_rank
			FROM " . DB_PREFIX . "awards a
			INNER JOIN " . DB_PREFIX . "kingdomaward ka ON ka.kingdomaward_id = a.kingdomaward_id
			WHERE a.mundane_id IN ($mids_csv)
			  AND ka.award_id IN ($award_csv)
			  AND a.revoked = 0
			  AND ('$before' = '' OR a.date IS NULL OR a.date < '$before')
			GROUP BY a.mundane_id, ka.award_id
		");
        while ($rs && $rs->next()) {
            $mid  = (int)$rs->mundane_id;
            $aid  = (int)$rs->award_id;
            $rank = (int)$rs->max_rank;
            if (isset($ladder_ids[$aid])) {
                $lid = $aid;
                $is_master = false;
            } elseif (isset($master_to_ladder[$aid])) {
                $lid = $master_to_ladder[$aid];
                $is_master = true;
            } else {
                continue;
            }
            if (!isset($out[$mid][$lid])) {
                $out[$mid][$lid] = ['rank' => 0, 'master' => false];
            }
            if ($is_master) {
                $out[$mid][$lid]['master'] = true;
            } else {
                $out[$mid][$lid]['rank'] = max($out[$mid][$lid]['rank'], $rank);
            }
        }
        $this->ladder_history_memo[$memo_key] = $out;
        return $out;
    }

    // The day a competition starts ('' without a date). Ladder ranks count as they stood before it, so
    // an order handed out at the event does not move somebody out of the division they entered.
    private function ladder_cutoff($competition_id)
    {
        $this->db->Clear();
        $rs = $this->db->query("SELECT competition_date FROM " . DB_PREFIX . "as_competition WHERE competition_id = " . (int)$competition_id);
        $day = ($rs && $rs->next()) ? substr((string)$rs->competition_date, 0, 10) : '';
        return preg_match('/^[1-9]\d{3}-\d\d-\d\d$/', $day) ? $day : '';
    }

    // Add per-guild ladder values to each participant in $out (keyed by their MundaneId).
    // For each of the four Amtgard A&S guilds, value is 'M' if the player holds the Master
    // title, otherwise the highest non-revoked rank held on that guild's Order ladder award
    // (as a string), or '' if the player has nothing on that ladder.
    private function annotate_guild_ladders(&$participants, $mundane_ids, $before)
    {
        if (empty($mundane_ids) || empty($participants)) {
            return;
        }
        $specs   = $this->guild_ladder_specs();
        $history = $this->read_guild_ladder_history($mundane_ids, $specs, $before);
        if (empty($history)) {
            return;
        }
        $letter_by_ladder = [];  // ladder award_id => letter
        foreach ($specs as $lid => $spec) {
            $letter_by_ladder[(int)$lid] = $spec['letter'];
        }
        foreach ($participants as &$pp) {
            $mid = (int)($pp['MundaneId'] ?? 0);
            if (!$mid || !isset($history[$mid])) {
                continue;
            }
            foreach ($history[$mid] as $lid => $h) {
                $letter = $letter_by_ladder[(int)$lid] ?? null;
                if ($letter === null) {
                    continue;
                }
                if (!empty($h['master'])) {
                    $pp['Guilds'][$letter] = 'M';
                } elseif ((int)$h['rank'] > 0) {
                    $pp['Guilds'][$letter] = (string)(int)$h['rank'];
                }
            }
        }
        unset($pp);
    }

    // ------------------------------------------------------------------
    // Judges
    // ------------------------------------------------------------------

    public function SaveJudge($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }
        if ($long = $this->name_too_long($request['Persona'] ?? '')) {
            return InvalidParameter($long);
        }
        $this->invalidate_results_cache($competition_id); // F14
        $this->Judge->clear();
        if (valid_id($request['JudgeId'] ?? null)) {
            $this->Judge->judge_id = (int)$request['JudgeId'];
            if (!$this->Judge->find()) {
                return InvalidParameter();
            }
            if ((int)$this->Judge->competition_id !== $competition_id) {
                return NoAuthorization();
            }
        } else {
            $this->Judge->competition_id = $competition_id;
        }
        // '' clears the link: yapo drops a null from an UPDATE, which left the old player seated.
        if (valid_id($request['MundaneId'] ?? null)) {
            $this->Judge->mundane_id = (int)$request['MundaneId'];
        } elseif (valid_id($request['JudgeId'] ?? null)) {
            $this->Judge->mundane_id = '';
        }
        $this->Judge->persona           = trim($request['Persona'] ?? '');

        // Multi-field assignment. Accept either FieldTaxonomyIds (array or JSON string)
        // or legacy FieldTaxonomyId scalar. field_taxonomy_id stays in sync with the first id.
        $ids = [];
        if (array_key_exists('FieldTaxonomyIds', $request)) {
            $raw = $request['FieldTaxonomyIds'];
            if (is_array($raw)) {
                $ids = $raw;
            } elseif (is_string($raw) && strlen($raw)) {
                $decoded = json_decode($raw, true);
                $ids = is_array($decoded) ? $decoded : explode(',', $raw);
            }
        } elseif (array_key_exists('FieldTaxonomyId', $request)) {
            $ids = [$request['FieldTaxonomyId']];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($v) {
            return $v > 0;
        })));
        // F25: every supplied field id must belong to THIS competition — a foreign/stale id would
        // silently break the judge's field restriction (and eligibility gating downstream).
        if (!empty($ids)) {
            $ids_csv = implode(',', $ids);
            $this->db->Clear();
            $chk = $this->db->query("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "as_taxonomy WHERE taxonomy_id IN ($ids_csv) AND competition_id = $competition_id");
            $found = ($chk && $chk->next()) ? (int)$chk->cnt : 0;
            if ($found !== count($ids)) {
                return InvalidParameter('A judge field does not belong to this competition.');
            }
        }
        // F9: keep scalar + JSON in sync, and clear with '' / '[]' (not null, which yapo drops on
        // UPDATE) so removing a judge's field assignments actually persists.
        $this->Judge->field_taxonomy_ids = $ids ? json_encode($ids) : '[]';
        $this->Judge->field_taxonomy_id  = $ids ? $ids[0] : '';
        $this->Judge->save();
        return Success((int)$this->Judge->judge_id);
    }

    public function DeleteJudge($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $judge_id       = (int)($request['JudgeId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }
        $this->invalidate_results_cache($competition_id); // F14
        // F10/F11: a judge's scores + the judge row must be removed atomically.
        if (!$this->db->Begin()) {
            return ProcessingError('Could not start a transaction to delete judge');
        }
        try {
            $this->db->Clear();
            $this->db->query("DELETE s FROM " . DB_PREFIX . "as_score s INNER JOIN " . DB_PREFIX . "as_judge j ON j.judge_id = s.judge_id WHERE s.judge_id = $judge_id AND j.competition_id = $competition_id");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_judge WHERE judge_id = $judge_id AND competition_id = $competition_id");
            $this->db->Commit();
        } catch (\Throwable $e) {
            $this->db->Rollback();
            return ProcessingError('Failed to delete judge');
        }
        return Success();
    }

    public function GetJudges($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        // F2: gate cross-kingdom reads via the lib's single read-authorization authority.
        if (!$this->authorize_read($request['Token'] ?? '', $competition_id, $ctx)) {
            return NoAuthorization();
        }
        // Under blind judging, non-admins must not learn who the judges are.
        $hide_identity = ($this->competition_is_anonymous($competition_id) && !$ctx['is_admin']);
        // F6: the caller's OWN judge row stays un-redacted even under blind judging so a judge can
        // still identify themselves; every OTHER judge is masked.
        $own_judge_id = ($ctx['mundane_id'] > 0) ? $this->judge_id_for_mundane($ctx['mundane_id'], $competition_id) : 0;
        $this->db->Clear();
        $rs = $this->db->query("
			SELECT j.*, m.persona AS mundane_persona
			FROM " . DB_PREFIX . "as_judge j
			LEFT JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = j.mundane_id
			WHERE j.competition_id = $competition_id
			ORDER BY COALESCE(NULLIF(j.persona,''), m.persona)
		");
        $rows = [];
        while ($rs && $rs->next()) {
            $rows[] = [
                'judge_id'           => (int)$rs->judge_id,
                'mundane_id'         => $rs->mundane_id ? (int)$rs->mundane_id : null,
                'persona'            => $rs->persona,
                'mundane_persona'    => $rs->mundane_persona ?? null,
                'field_taxonomy_id'  => $rs->field_taxonomy_id ? (int)$rs->field_taxonomy_id : null,
                'field_taxonomy_ids' => $rs->field_taxonomy_ids,
            ];
        }

        // Resolve field names in one query.
        $all_ids = [];
        foreach ($rows as $r) {
            $ids = $r['field_taxonomy_ids'] ? json_decode($r['field_taxonomy_ids'], true) : [];
            if (is_array($ids)) {
                foreach ($ids as $id) {
                    $all_ids[(int)$id] = true;
                }
            }
            if ($r['field_taxonomy_id'] && empty($ids)) {
                $all_ids[(int)$r['field_taxonomy_id']] = true;
            }
        }
        $names_by_id = [];
        if (!empty($all_ids)) {
            $ids_csv = implode(',', array_map('intval', array_keys($all_ids)));
            $this->db->Clear();
            $tr = $this->db->query("SELECT taxonomy_id, name FROM " . DB_PREFIX . "as_taxonomy WHERE taxonomy_id IN ($ids_csv)");
            while ($tr && $tr->next()) {
                $names_by_id[(int)$tr->taxonomy_id] = $tr->name;
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $display_persona = trim((string)$r['persona']) !== '' ? $r['persona'] : ($r['mundane_persona'] ?? '(unnamed)');
            $ids = $r['field_taxonomy_ids'] ? json_decode($r['field_taxonomy_ids'], true) : [];
            if (!is_array($ids) || empty($ids)) {
                $ids = $r['field_taxonomy_id'] ? [(int)$r['field_taxonomy_id']] : [];
            }
            $ids = array_values(array_filter(array_map('intval', $ids)));
            $names = array_values(array_filter(array_map(function ($id) use ($names_by_id) {
                return $names_by_id[$id] ?? null;
            }, $ids)));
            // F6: never redact the viewer's own row.
            $redact = $hide_identity && !($own_judge_id > 0 && (int)$r['judge_id'] === (int)$own_judge_id);
            $out[] = [
                // Entrants read their scores as "Judge 1", "Judge 2" in judge_id order, so the ids of
                // other judges would put names to them.
                'JudgeId'          => ($ctx['is_admin'] || (int)$r['judge_id'] === (int)$own_judge_id) ? $r['judge_id'] : null,
                'MundaneId'        => $redact ? null : $r['mundane_id'],
                'Persona'          => $redact ? 'Judge (name hidden)' : $display_persona,
                'FieldTaxonomyId'  => $r['field_taxonomy_id'],
                'FieldTaxonomyIds' => $ids,
                'FieldName'        => $names ? implode(', ', $names) : null,
                'FieldNames'       => $names,
            ];
        }
        if ($hide_identity) {
            // They came in name order, and in id order they would line up with "Judge 1", "Judge 2" on an
            // entrant's results. By field tells neither.
            usort($out, function ($a, $b) {
                return [$a['JudgeId'] === null, $a['FieldName'] ?? '', $a['Persona']] <=> [$b['JudgeId'] === null, $b['FieldName'] ?? '', $b['Persona']];
            });
        }
        return Success($out);
    }

    // ------------------------------------------------------------------
    // Entries
    // ------------------------------------------------------------------

    public function SaveEntry($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }
        return $this->write_entry($competition_id, $request);
    }

    // The write behind SaveEntry and SaveMyEntry. Callers have already decided who may do it.
    private function write_entry($competition_id, $request)
    {
        $this->invalidate_results_cache($competition_id); // F14
        $this->Entry->clear();
        if (valid_id($request['EntryId'] ?? null)) {
            $this->Entry->entry_id = (int)$request['EntryId'];
            if (!$this->Entry->find()) {
                return InvalidParameter();
            }
            if ((int)$this->Entry->competition_id !== $competition_id) {
                return NoAuthorization();
            }
        } else {
            $this->Entry->competition_id = $competition_id;
        }
        $is_new = !valid_id($request['EntryId'] ?? null);

        // #39: optional entry lifecycle status, validated against the ENUM domain. Left unset on a
        // new entry defaults to 'registered' at the column. 'withdrawn'/'disqualified' entries are
        // excluded from results computation downstream (build_entry_results) but stay in listings.
        $entry_status = null;
        if (array_key_exists('Status', $request)) {
            $st = (string)$request['Status'];
            if (!in_array($st, self::VALID_ENTRY_STATUSES, true)) {
                return InvalidParameter('Invalid Status');
            }
            $entry_status = $st;
        }

        // F8 — lifecycle: no entry writes once a competition is closed, and no NEW entries once the
        // entry window has passed (status advanced beyond draft/open, or entries_due_at elapsed).
        // check_auth already confirmed AUTH_EDIT, so an officer may correct records with an explicit
        // Override flag.
        if (empty($request['Override'])) {
            $this->db->Clear();
            $rls = $this->db->query("SELECT status, entries_due_at FROM " . DB_PREFIX . "as_competition WHERE competition_id = $competition_id LIMIT 1");
            $lstatus = '';
            $edue    = null;
            if ($rls && $rls->next()) {
                $lstatus = (string)$rls->status;
                $edue    = $rls->entries_due_at ?: null;
            }
            if ($lstatus === 'closed') {
                return InvalidParameter('This competition is closed; entries can no longer be changed.');
            }
            if ($is_new) {
                $past_window = !in_array($lstatus, ['draft', 'open'], true);
                $past_due    = $this->past_everywhere($edue);
                if ($past_window || $past_due) {
                    return InvalidParameter('Entry submission is closed for this competition.');
                }
            }
        }

        // F6: the participant must belong to this competition (no cross-competition entry).
        $participant_id = (int)($request['ParticipantId'] ?? 0);
        if (!valid_id($participant_id)) {
            return InvalidParameter('Pick a participant.');
        }
        $this->db->Clear();
        $rvp = $this->db->query("SELECT participant_id FROM " . DB_PREFIX . "as_participant WHERE participant_id = $participant_id AND competition_id = $competition_id LIMIT 1");
        if (!$rvp || !$rvp->next()) {
            return InvalidParameter('Participant does not belong to this competition.');
        }
        $this->Entry->participant_id = $participant_id;

        // F6/F60: a supplied TaxonomyId must belong to this competition; unassigned = NULL.
        $taxonomy_id = (int)($request['TaxonomyId'] ?? 0);
        $detach_taxonomy = false;
        if (valid_id($taxonomy_id)) {
            $this->db->Clear();
            $rvt = $this->db->query("SELECT taxonomy_id FROM " . DB_PREFIX . "as_taxonomy WHERE taxonomy_id = $taxonomy_id AND competition_id = $competition_id LIMIT 1");
            if (!$rvt || !$rvt->next()) {
                return InvalidParameter('Taxonomy does not belong to this competition.');
            }
            $this->Entry->taxonomy_id = $taxonomy_id;
        } else {
            // yapo drops null (so INSERT falls to the column's NULL default); for an existing
            // entry we clear it explicitly after save().
            $this->Entry->taxonomy_id = null;
            $detach_taxonomy = true;
        }

        // A caller that does not mention the division leaves it as it is.
        $division_id = (int)($request['DivisionId'] ?? 0);
        if ($division_id > 0 && !in_array($division_id, array_column($this->division_rows($competition_id), 'DivisionId'), true)) {
            return InvalidParameter('This division no longer exists. Reload the page.');
        }

        $this->Entry->title          = trim($request['Title'] ?? 'Untitled Entry');
        $this->Entry->description    = $request['Description'] ?? '';
        $this->Entry->documentation  = $request['Documentation'] ?? '';
        if ($entry_status !== null) {
            $this->Entry->status = $entry_status; // #39
        }

        // F23: entry_number uses a single clear-path sentinel — NULL, never '' — to match the new
        // UNIQUE(competition_id, entry_number) constraint (the migration normalizes '' -> NULL, and
        // multiple NULLs never collide, so unnumbered entries stay legal while '' would dup-collide).
        $entry_number_in = isset($request['EntryNumber']) ? trim((string)$request['EntryNumber']) : '';
        $auto_number  = false;
        $clear_number = false;
        // yapo swallows the duplicate-key error, so a taken number used to report success and save
        // nothing. Check it first and say which entry has it.
        if (mb_strlen($entry_number_in) > 40) {
            return InvalidParameter('Entry numbers can be at most 40 characters.');
        }
        if ($entry_number_in !== '') {
            $this->db->Clear();
            $taken = $this->db->query(
                "SELECT title FROM " . DB_PREFIX . "as_entry WHERE competition_id = :cid AND entry_number = :num AND entry_id <> :eid LIMIT 1",
                [':cid' => $competition_id, ':num' => $entry_number_in, ':eid' => $is_new ? 0 : (int)$request['EntryId']]
            );
            if ($taken && $taken->next()) {
                return InvalidParameter('Entry number ' . $entry_number_in . ' is already used by "' . $taken->title . '".');
            }
        }
        if (!$is_new) {
            if ($entry_number_in !== '') {
                $this->Entry->entry_number = $entry_number_in;
            } else {
                // Editing to blank — clear to NULL. yapo drops null on UPDATE, so raw-clear after save().
                $this->Entry->entry_number = null;
                $clear_number = true;
            }
        } elseif ($entry_number_in !== '') {
            // New entry, admin supplied a number explicitly.
            $this->Entry->entry_number = $entry_number_in;
        } else {
            // New entry, no number supplied — assign next sequential number (MAX+1).
            $this->db->Clear();
            $rs_next = $this->db->query("SELECT COALESCE(MAX(CAST(NULLIF(entry_number,'') AS UNSIGNED)),0)+1 AS next FROM " . DB_PREFIX . "as_entry WHERE competition_id = $competition_id");
            $next = ($rs_next && $rs_next->next()) ? (int)$rs_next->next : 1;
            if ($next < 1) {
                $next = 1;
            }
            $this->Entry->entry_number = (string)$next;
            $auto_number = true;
        }

        // Clear stale PDO bindings before save() (has previously caused silent INSERT failures).
        $this->db->Clear();
        // yapo->save() returns an undefined variable, so we can't use its return value.
        // After save() the row is reloaded into the active record; confirm entry_id populated.
        $this->Entry->save();
        // F23: an auto-assigned entry_number can collide with a concurrent insert under the new
        // UNIQUE(competition_id, entry_number) constraint. yapo swallows the dup-key error and then
        // reloads by GetLastInsertId(), which returns a STALE prior id on a failed insert (so a bare
        // valid_id(entry_id) check can't see the collision). Confirm the reloaded row is actually the
        // one we just tried to write — same competition AND same entry_number — and, if not, retry
        // ONCE with a freshly-read MAX+1 that now reflects the winning row.
        if ($is_new && $auto_number) {
            $insert_ok = valid_id($this->Entry->entry_id ?? null)
                && (int)$this->Entry->competition_id === $competition_id
                && (string)$this->Entry->entry_number === (string)$next;
            if (!$insert_ok) {
                $this->db->Clear();
                $rs_next = $this->db->query("SELECT COALESCE(MAX(CAST(NULLIF(entry_number,'') AS UNSIGNED)),0)+1 AS next FROM " . DB_PREFIX . "as_entry WHERE competition_id = $competition_id");
                $next = ($rs_next && $rs_next->next()) ? (int)$rs_next->next : 1;
                if ($next < 1) {
                    $next = 1;
                }
                $this->Entry->clear();
                $this->Entry->competition_id = $competition_id;
                $this->Entry->participant_id = $participant_id;
                if (valid_id($taxonomy_id)) {
                    $this->Entry->taxonomy_id = $taxonomy_id;
                }
                $this->Entry->title         = trim($request['Title'] ?? 'Untitled Entry');
                $this->Entry->description   = $request['Description'] ?? '';
                $this->Entry->documentation = $request['Documentation'] ?? '';
                if ($entry_status !== null) {
                    $this->Entry->status = $entry_status; // #39
                }
                $this->Entry->entry_number  = (string)$next;
                $this->db->Clear();
                $this->Entry->save();
            }
        }
        // A failed insert reloads whatever row was inserted last, so check that this is our entry.
        $expected_number = $auto_number ? (string)$next : $entry_number_in;
        if (!valid_id($this->Entry->entry_id ?? null)
            || (int)$this->Entry->competition_id !== $competition_id
            || ($expected_number !== '' && strcasecmp((string)$this->Entry->entry_number, $expected_number) !== 0)) {
            return ProcessingError('Failed to save entry.');
        }
        if (array_key_exists('DivisionId', $request)) {
            $this->db->Clear();
            $this->db->query("UPDATE " . DB_PREFIX . "as_entry SET division_id = " . ($division_id > 0 ? $division_id : 'NULL') . " WHERE entry_id = " . (int)$this->Entry->entry_id . " AND competition_id = $competition_id");
        }
        if ($detach_taxonomy) {
            // F60: yapo can't write NULL on UPDATE — clear the detach sentinel explicitly.
            $this->db->Clear();
            $this->db->query("UPDATE " . DB_PREFIX . "as_entry SET taxonomy_id = NULL WHERE entry_id = " . (int)$this->Entry->entry_id . " AND competition_id = $competition_id");
        }
        if ($clear_number) {
            // F23: yapo dropped the NULL on UPDATE — clear the entry_number sentinel explicitly.
            $this->db->Clear();
            $this->db->query("UPDATE " . DB_PREFIX . "as_entry SET entry_number = NULL WHERE entry_id = " . (int)$this->Entry->entry_id . " AND competition_id = $competition_id");
        }
        return Success((int)$this->Entry->entry_id);
    }

    public function DeleteEntry($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $entry_id       = (int)($request['EntryId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }
        $this->invalidate_results_cache($competition_id); // F14
        // F10/F11: an entry's scores + the entry row must be removed atomically.
        if (!$this->db->Begin()) {
            return ProcessingError('Could not start a transaction to delete entry');
        }
        try {
            $this->db->Clear();
            $this->db->query("DELETE s FROM " . DB_PREFIX . "as_score s INNER JOIN " . DB_PREFIX . "as_entry e ON e.entry_id = s.entry_id WHERE s.entry_id = $entry_id AND e.competition_id = $competition_id");
            $this->db->query("DELETE er FROM " . DB_PREFIX . "as_entry_recommendation er INNER JOIN " . DB_PREFIX . "as_entry e ON e.entry_id = er.entry_id WHERE e.entry_id = $entry_id AND e.competition_id = $competition_id");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_entry WHERE entry_id = $entry_id AND competition_id = $competition_id");
            $this->db->Commit();
        } catch (\Throwable $e) {
            $this->db->Rollback();
            return ProcessingError('Failed to delete entry');
        }
        return Success();
    }

    public function GetEntries($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        // F2: gate cross-kingdom reads via the lib's single read-authorization authority.
        if (!$this->authorize_read($request['Token'] ?? '', $competition_id, $ctx)) {
            return NoAuthorization();
        }
        // F5: blind judging hides the artisan from ANY non-admin viewer (not just seated judges),
        // so a member viewing published results can't unmask entries either.
        $hide_identity = ($this->entrant_names_hidden($competition_id) && !$ctx['is_admin']);
        $rows = $this->entry_rows($competition_id, $hide_identity, $this->build_limit_clause($request)); // #20: optional pagination
        if ($ctx['is_judge']) {
            // Tell a judge which entries they must sit out, by the same rule SaveScore applies, so the
            // judging screen does not offer them. It only reveals the judge's own fields.
            $parents = $this->taxonomy_parent_map($competition_id);
            $own     = $this->entrant_fields((int)$ctx['mundane_id'], $competition_id, $parents);
            foreach ($rows as &$row) {
                $root = $this->field_root_from_map($row['TaxonomyId'], $parents);
                $row['Recused'] = in_array($row['EntryId'], $own['entries'], true)
                    || (!$ctx['is_admin'] && $root > 0 && in_array($root, $own['fields'], true));
            }
            unset($row);
        }
        if (!$ctx['privileged']) {
            // An entrant writes these for the judges; members only learn whether there is documentation.
            foreach ($rows as &$row) {
                $row['Description']   = null;
                $row['Documentation'] = null;
            }
            unset($row);
        }
        return Success($rows);
    }

    // The entries this player has in a competition, and the root fields those entries are in.
    private function entrant_fields($mundane_id, $competition_id, $parents)
    {
        $out = ['entries' => [], 'fields' => []];
        $this->db->Clear();
        $rs = $this->db->query("
			SELECT e.entry_id, e.taxonomy_id
			FROM " . DB_PREFIX . "as_entry e
			INNER JOIN " . DB_PREFIX . "as_participant p ON p.participant_id = e.participant_id AND p.competition_id = e.competition_id
			WHERE e.competition_id = " . (int)$competition_id . " AND p.mundane_id = " . (int)$mundane_id);
        while ($rs && $rs->next()) {
            $out['entries'][] = (int)$rs->entry_id;
            $root = $this->field_root_from_map((int)$rs->taxonomy_id, $parents);
            if ($root) {
                $out['fields'][] = $root;
            }
        }
        return $out;
    }

    private function entry_rows($competition_id, $hide_identity, $limit_sql = '')
    {
        $competition_id = (int)$competition_id;
        $this->db->Clear();
        $rs = $this->db->query("
			SELECT e.*,
			       COALESCE(NULLIF(p.persona,''), m.persona) AS participant_persona,
			       p.mundane_id AS participant_mundane_id,
			       v.name AS division_name,
			       t.name AS taxonomy_name,
			       t.parent_id AS taxonomy_parent_id
			FROM " . DB_PREFIX . "as_entry e
			LEFT JOIN " . DB_PREFIX . "as_participant p ON p.participant_id = e.participant_id AND p.competition_id = e.competition_id
			LEFT JOIN " . DB_PREFIX . "mundane         m ON m.mundane_id     = p.mundane_id
			LEFT JOIN " . DB_PREFIX . "as_taxonomy     t ON t.taxonomy_id    = e.taxonomy_id    AND t.competition_id = e.competition_id
			LEFT JOIN " . DB_PREFIX . "as_division     v ON v.division_id    = e.division_id    AND v.competition_id = e.competition_id
			WHERE e.competition_id = $competition_id
			ORDER BY t.sort_order, e.entry_id
		" . $limit_sql);
        $out = [];
        while ($rs && $rs->next()) {
            $entry_number = $rs->entry_number;
            $display_persona = $hide_identity
                ? ('Entry #' . ($entry_number !== null && $entry_number !== '' ? $entry_number : (int)$rs->entry_id))
                : $rs->participant_persona;
            $out[] = [
                'EntryId'       => (int)$rs->entry_id,
                'ParticipantId' => (int)$rs->participant_id,
                'MundaneId'     => $hide_identity ? null : ($rs->participant_mundane_id ? (int)$rs->participant_mundane_id : null),
                'Persona'       => $display_persona,
                'DivisionId'    => $rs->division_name !== null ? (int)$rs->division_id : null,
                'DivisionName'  => $rs->division_name,
                'TaxonomyId'    => (int)$rs->taxonomy_id,
                'TaxonomyName'  => $rs->taxonomy_name,
                'Title'         => $rs->title,
                'Description'   => $rs->description,
                'Documentation' => $rs->documentation,
                'HasDocumentation' => trim((string)$rs->documentation) !== '',
                'EntryNumber'   => $rs->entry_number,
                'Status'        => $rs->status ?? 'registered', // #39
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Scores
    // ------------------------------------------------------------------

    public function SaveScore($request)
    {
        // A judge OR a competition admin may save a score.
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if (!valid_id($mundane_id)) {
            return NoAuthorization();
        }
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $entry_id       = (int)($request['EntryId'] ?? 0);
        $judge_id       = (int)($request['JudgeId'] ?? 0);
        $criterion_id   = (int)($request['CriterionId'] ?? 0);
        if (!valid_id($competition_id) || !valid_id($entry_id) || !valid_id($judge_id) || !valid_id($criterion_id)) {
            return InvalidParameter();
        }
        $this->invalidate_results_cache($competition_id); // F14

        // F13: collapse the competition/judge/entry/criterion ownership + lifecycle + scoring-config
        // lookups (previously ~7 sequential round-trips) into ONE JOIN. LEFT JOINs let each missing
        // relation surface as a NULL, so the SAME validation outcomes/messages are produced in the
        // SAME order. The participant join is unscoped-by-competition, mirroring entry_artisan_mundane_id.
        // Every needed field is read into a local immediately (the shared cursor is reused below).
        $this->db->Clear();
        $rv = $this->db->query("
			SELECT c.kingdom_id AS kingdom_id, c.status AS status,
			       c.judging_starts_at AS judging_starts_at, c.judging_ends_at AS judging_ends_at,
			       c.scoring_min AS scoring_min, c.scoring_max AS scoring_max, c.scoring_increment AS scoring_increment,
			       j.judge_id AS jj_id, j.mundane_id AS judge_mundane_id, j.field_taxonomy_ids AS judge_fields,
			       e.entry_id AS ee_id, e.status AS entry_status, e.taxonomy_id AS entry_taxonomy_id, p.mundane_id AS artisan_mundane_id,
			       cr.criterion_id AS cc_id
			FROM " . DB_PREFIX . "as_competition c
			LEFT JOIN " . DB_PREFIX . "as_judge       j  ON j.judge_id       = $judge_id     AND j.competition_id  = c.competition_id
			LEFT JOIN " . DB_PREFIX . "as_entry       e  ON e.entry_id       = $entry_id     AND e.competition_id  = c.competition_id
			LEFT JOIN " . DB_PREFIX . "as_participant p  ON p.participant_id  = e.participant_id
			LEFT JOIN " . DB_PREFIX . "as_criterion   cr ON cr.criterion_id  = $criterion_id AND cr.competition_id = c.competition_id
			WHERE c.competition_id = $competition_id
			LIMIT 1
		");
        if (!$rv || !$rv->next()) {
            // No competition row — competition_kingdom_id would have returned 0 → NoAuthorization.
            return NoAuthorization();
        }
        $kid              = (int)$rv->kingdom_id;
        $c_status         = (string)$rv->status;
        $c_jstart         = $rv->judging_starts_at ?: null;
        $c_jend           = $rv->judging_ends_at ?: null;
        $cfg_min          = (float)$rv->scoring_min;
        $cfg_max          = (float)$rv->scoring_max;
        $cfg_inc          = (float)$rv->scoring_increment;
        $has_judge        = !empty($rv->jj_id);
        $judge_mid        = $rv->judge_mundane_id ? (int)$rv->judge_mundane_id : 0;
        $judge_field_json = $rv->judge_fields;
        $has_entry        = !empty($rv->ee_id);
        $entry_status     = (string)$rv->entry_status;
        $entry_tax        = $rv->entry_taxonomy_id ? (int)$rv->entry_taxonomy_id : 0;
        $artisan_mid      = $rv->artisan_mundane_id ? (int)$rv->artisan_mundane_id : 0;
        $has_criterion    = !empty($rv->cc_id);

        if (!valid_id($kid)) {
            return NoAuthorization();
        }
        $is_admin = Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $kid, AUTH_EDIT);

        // F8 — lifecycle: scoring is only open while the competition is in 'judging' and, if a
        // judging window is set, within it. A kingdom admin may bypass with an explicit Override to
        // correct records; everyone else is rejected once judging is closed or not yet open.
        $override = $is_admin && !empty($request['Override']);
        if (!$override) {
            if ($c_status === 'closed') {
                return InvalidParameter('This competition is closed; scores can no longer be changed.');
            }
            if ($c_status !== 'judging') {
                return InvalidParameter('Judging is not open for this competition.');
            }
            if ($this->not_yet_anywhere($c_jstart)) {
                return InvalidParameter('Judging has not opened yet.');
            }
            if ($this->past_everywhere($c_jend)) {
                return InvalidParameter('The judging window has closed.');
            }
        }

        // Seated judge row (identity confirmation, recusal, and field restriction all use it).
        if (!$has_judge) {
            return InvalidParameter('Judge not found for this competition.');
        }
        if (!$is_admin && $judge_mid !== (int)$mundane_id) {
            // Confirm requester is the named judge.
            return NoAuthorization();
        }

        // F5 — cross-competition integrity: the entry and criterion (and, above, the judge) must all
        // belong to THIS competition. Without this a caller could splice a score across competitions.
        if (!$has_entry) {
            return InvalidParameter('Entry does not belong to this competition.');
        }
        if (!$has_criterion) {
            return InvalidParameter('Criterion does not belong to this competition.');
        }

        // Only an entry that is there can be judged. An officer correcting records may still do it.
        if (!$override && $entry_status !== 'checked_in') {
            return InvalidParameter(in_array($entry_status, self::EXCLUDED_ENTRY_STATUSES, true)
                ? "This entry is $entry_status, so it is not judged."
                : 'Check this entry in before scoring it.');
        }

        // F26 — recusal: a judge may not score their own entry.
        if (valid_id($judge_mid) && $judge_mid === $artisan_mid) {
            return InvalidParameter('A judge may not score their own entry.');
        }

        // F13: resolve the entry's root field via an in-memory walk over a once-loaded taxonomy map
        // (was a per-level query loop). Reused by F27 (field restriction) and F36 (field recusal),
        // so the map also serves the recusal loop below without a query per own-entry.
        $tax_parent_map = $this->taxonomy_parent_map($competition_id);
        $entry_root = $this->field_root_from_map($entry_tax, $tax_parent_map);

        // F27 — field restriction: a judge with explicit field assignments may only score
        // entries whose root field is among them. A judge with no assignments is at-large.
        $field_ids = $judge_field_json ? json_decode((string)$judge_field_json, true) : [];
        if (is_array($field_ids) && !empty($field_ids)) {
            $field_ids = array_values(array_filter(array_map('intval', $field_ids)));
            if (!empty($field_ids) && $entry_root && !in_array($entry_root, $field_ids, true)) {
                return InvalidParameter("This judge is not assigned to the entry's field.");
            }
        }

        // F36 — field-level recusal: a judge who is themselves an entrant in the SAME root field as
        // the entry being scored has a conflict of interest for that whole field, not just their own
        // entry. Block scoring other entries in it (admins may bypass to correct records).
        if (!$is_admin && valid_id($judge_mid) && $entry_root) {
            $conflict = in_array($entry_root, $this->entrant_fields($judge_mid, $competition_id, $tax_parent_map)['fields'], true);
            if ($conflict) {
                return InvalidParameter("A judge who competes in this field may not score other entries in it.");
            }
        }

        // F8 — clamp the incoming score into the competition's [min, max] band and snap it to the
        // configured increment. Reject values grossly outside the band (more than one step past an
        // edge) rather than silently clamping a clearly-bogus submission. F13: the config was read in
        // the single JOIN above, so no extra round-trip here.
        $smin = $cfg_min;
        $smax = $cfg_max;
        $sinc = $cfg_inc;
        if ($smax < $smin) {
            $t = $smin;
            $smin = $smax;
            $smax = $t;
        }
        if (!is_numeric($request['Score'] ?? null)) {
            return InvalidParameter('Enter a number for the score.');
        }
        $score_in = (float)$request['Score'];
        $tol = $sinc > 0 ? $sinc : 1.0;
        if ($score_in < $smin - $tol || $score_in > $smax + $tol) {
            return InvalidParameter('Score is out of the allowed range.');
        }
        $score = max($smin, min($smax, $score_in));
        if ($sinc > 0) {
            $score = $smin + round(($score - $smin) / $sinc) * $sinc;
            $score = max($smin, min($smax, $score));
        }

        // F14 — safe upsert against uniq_as_score(entry_id, judge_id, criterion_id). The old
        // find-then-save could swallow a concurrent duplicate and return Success(0); an
        // INSERT ... ON DUPLICATE KEY UPDATE plus a read-back guarantees a real score_id.
        // #65: parameterized upsert (was addslashes()-interpolated feedback).
        $this->db->Clear();
        $this->db->query(
            "INSERT INTO " . DB_PREFIX . "as_score (entry_id, judge_id, criterion_id, score, feedback) "
            . "VALUES (:eid, :jid, :cid, :score, :feedback) "
            . "ON DUPLICATE KEY UPDATE score = VALUES(score), feedback = VALUES(feedback)",
            [
                ':eid'      => $entry_id,
                ':jid'      => $judge_id,
                ':cid'      => $criterion_id,
                ':score'    => (float)$score,
                ':feedback' => (string)($request['Feedback'] ?? ''),
            ]
        );
        $this->db->Clear();
        $rsid = $this->db->query("SELECT score_id FROM " . DB_PREFIX . "as_score WHERE entry_id = $entry_id AND judge_id = $judge_id AND criterion_id = $criterion_id LIMIT 1");
        $score_id = ($rsid && $rsid->next()) ? (int)$rsid->score_id : 0;
        if (!valid_id($score_id)) {
            return ProcessingError('Failed to save score.');
        }
        return Success($score_id);
    }

    private function competition_kingdom_id($competition_id)
    {
        $cid = (int)$competition_id;
        $this->db->Clear();
        $rs = $this->db->query("SELECT kingdom_id FROM " . DB_PREFIX . "as_competition WHERE competition_id = $cid LIMIT 1");
        if ($rs && $rs->next()) {
            return (int)$rs->kingdom_id;
        }
        return 0;
    }

    // ------------------------------------------------------------------
    // Award recommendations from the judging form
    // ------------------------------------------------------------------

    // Authorize a judge-or-admin call. Returns the calling mundane_id on success, false otherwise.
    private function check_judge_or_admin($Token, $competition_id)
    {
        $mid = Ork3::$Lib->authorization->IsAuthorized($Token);
        if (!valid_id($mid)) {
            return false;
        }
        $kid = $this->competition_kingdom_id($competition_id);
        if ($kid && Ork3::$Lib->authorization->HasAuthority($mid, AUTH_KINGDOM, $kid, AUTH_EDIT)) {
            return $mid;
        }
        if ($this->is_judge($mid, $competition_id)) {
            return $mid;
        }
        return false;
    }

    // Resolve an entry's artisan mundane_id. Returns 0 if unlinked / invalid.
    private function entry_artisan_mundane_id($competition_id, $entry_id)
    {
        $cid = (int)$competition_id;
        $eid = (int)$entry_id;
        $this->db->Clear();
        $rs = $this->db->query("
			SELECT p.mundane_id
			FROM " . DB_PREFIX . "as_entry e
			LEFT JOIN " . DB_PREFIX . "as_participant p ON p.participant_id = e.participant_id
			WHERE e.entry_id = $eid AND e.competition_id = $cid
			LIMIT 1
		");
        if (!$rs || !$rs->next()) {
            return 0;
        }
        return $rs->mundane_id ? (int)$rs->mundane_id : 0;
    }

    // Returns everything the judging-form rec UI needs in a single round trip.
    public function GetRecContext($request)
    {
        $cid = (int)($request['CompetitionId'] ?? 0);
        $eid = (int)($request['EntryId'] ?? 0);
        if (!valid_id($cid) || !valid_id($eid)) {
            return InvalidParameter();
        }
        $mid = $this->check_judge_or_admin($request['Token'], $cid);
        if (!$mid) {
            return NoAuthorization();
        }

        $artisan = $this->entry_artisan_mundane_id($cid, $eid);
        // Under anonymous judging a judge learns only whether a recommendation is possible. The
        // player id, and the ranks they hold, would identify the artisan.
        $blind = $this->is_blind_for($mid, $cid);
        $out = [
            'HasArtisan'  => valid_id($artisan),
            'AwardRanks'  => new \stdClass(),
            'ExistingRec' => null,
        ];
        if (!$out['HasArtisan']) {
            return Success($out);
        }

        // Awards held (max rank per global award_id); ignore revoked.
        if (!$blind) {
            $this->db->Clear();
            $rs = $this->db->query("
				SELECT award_id, MAX(`rank`) AS max_rank
				FROM " . DB_PREFIX . "awards
				WHERE mundane_id = $artisan AND revoked = 0
				GROUP BY award_id
			");
            $ranks = [];
            while ($rs && $rs->next()) {
                $aid = (int)$rs->award_id;
                if ($aid > 0) {
                    $ranks[$aid] = (int)$rs->max_rank;
                }
            }
            $out['AwardRanks'] = $ranks ?: new \stdClass();
        }

        // The caller's open recommendation made FROM THIS ENTRY. One made elsewhere for the same
        // player is not shown: it hid the form, and under anonymous judging it named the artisan.
        $this->db->Clear();
        $rs = $this->db->query("
			SELECT r.recommendations_id, r.kingdomaward_id, r.award_id, r.`rank`, r.reason, r.date_recommended,
			       ka.name AS award_name
			FROM " . DB_PREFIX . "as_entry_recommendation er
			INNER JOIN " . DB_PREFIX . "recommendations r ON r.recommendations_id = er.recommendations_id
			LEFT JOIN " . DB_PREFIX . "kingdomaward ka ON ka.kingdomaward_id = r.kingdomaward_id
			WHERE er.entry_id = $eid
			  AND r.recommended_by_id = $mid
			  AND r.deleted_at IS NULL
			ORDER BY r.recommendations_id DESC
			LIMIT 1
		");
        if ($rs && $rs->next()) {
            $out['ExistingRec'] = [
                'RecommendationsId' => (int)$rs->recommendations_id,
                'KingdomAwardId'    => (int)$rs->kingdomaward_id,
                'AwardId'           => (int)$rs->award_id,
                'Rank'              => (int)$rs->rank,
                'Reason'            => $rs->reason,
                'AwardName'         => $rs->award_name,
                'DateRecommended'   => $rs->date_recommended,
            ];
        }

        return Success($out);
    }

    // Is this caller barred from learning who made an entry? (Anonymous judging, not an officer.)
    private function is_blind_for($mundane_id, $competition_id)
    {
        if (!$this->entrant_names_hidden($competition_id)) {
            return false;
        }
        $kid = $this->competition_kingdom_id($competition_id);
        return !($kid && Ork3::$Lib->authorization->HasAuthority((int)$mundane_id, AUTH_KINGDOM, $kid, AUTH_EDIT));
    }

    public function SaveRec($request)
    {
        $cid = (int)($request['CompetitionId'] ?? 0);
        $eid = (int)($request['EntryId'] ?? 0);
        if (!valid_id($cid) || !valid_id($eid)) {
            return InvalidParameter();
        }
        $mid = $this->check_judge_or_admin($request['Token'], $cid);
        if (!$mid) {
            return NoAuthorization();
        }
        $this->invalidate_results_cache($cid); // F14
        $artisan = $this->entry_artisan_mundane_id($cid, $eid);
        if (!valid_id($artisan)) {
            return InvalidParameter('Entry has no linked player.');
        }
        // F10 — recusal: when the caller acts as a seated judge (not a kingdom admin officer), they
        // may not recommend an award for their own entry. Mirrors the SaveScore own-entry recusal.
        $kid = $this->competition_kingdom_id($cid);
        $is_admin = $kid && Ork3::$Lib->authorization->HasAuthority($mid, AUTH_KINGDOM, $kid, AUTH_EDIT);
        if (!$is_admin && (int)$mid === (int)$artisan) {
            return InvalidParameter('A judge may not recommend an award for their own entry.');
        }
        $kingdomaward_id = (int)($request['KingdomAwardId'] ?? 0);
        $saved = Ork3::$Lib->player->AddAwardRecommendation([
            'Token'          => $request['Token'],
            'MundaneId'      => $artisan,
            'KingdomAwardId' => $kingdomaward_id,
            'Rank'           => (int)($request['Rank'] ?? 0),
            'Reason'         => $request['Reason'] ?? '',
        ]);
        if (!isset($saved['Status']) || $saved['Status'] != 0) {
            // The player library's messages name the player and what they hold.
            return $this->is_blind_for($mid, $cid)
                ? InvalidParameter('That recommendation was not accepted. The artisan may already hold this award or level, or you may have recommended it already. Try a different award or level.')
                : $saved;
        }
        // Remember which entry it came from, so the judging form shows it on that entry only.
        $this->db->Clear();
        $rs = $this->db->query(
            "SELECT recommendations_id FROM " . DB_PREFIX . "recommendations
             WHERE mundane_id = :artisan AND recommended_by_id = :by AND kingdomaward_id = :ka AND deleted_at IS NULL
             ORDER BY recommendations_id DESC LIMIT 1",
            [':artisan' => $artisan, ':by' => (int)$mid, ':ka' => $kingdomaward_id]
        );
        $rec_id = ($rs && $rs->next()) ? (int)$rs->recommendations_id : 0;
        if ($rec_id > 0) {
            $this->db->Clear();
            $this->db->query(
                "INSERT INTO " . DB_PREFIX . "as_entry_recommendation (recommendations_id, entry_id) VALUES (:rid, :eid)
                 ON DUPLICATE KEY UPDATE entry_id = VALUES(entry_id)",
                [':rid' => $rec_id, ':eid' => $eid]
            );
        }
        return $saved;
    }

    public function DeleteRec($request)
    {
        $cid = (int)($request['CompetitionId'] ?? 0);
        if (!valid_id($cid)) {
            return InvalidParameter();
        }
        $mid = $this->check_judge_or_admin($request['Token'], $cid);
        if (!$mid) {
            return NoAuthorization();
        }
        return Ork3::$Lib->player->DeleteAwardRecommendation([
            'Token'             => $request['Token'],
            'RecommendationsId' => $request['RecommendationsId'] ?? 0,
            'RequestedBy'       => $mid,
        ]);
    }

    public function GetScores($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $ctx = $this->viewer_context($request['Token'] ?? '', $competition_id);
        if (!$ctx['privileged']) {
            return NoAuthorization();
        }
        $entry_id       = (int)($request['EntryId'] ?? 0);
        $judge_id       = (int)($request['JudgeId'] ?? 0);
        $where = ["e.competition_id = $competition_id"];
        if ($entry_id) {
            $where[] = "s.entry_id = $entry_id";
        }
        // A non-admin judge may only see their own scores, regardless of any requested JudgeId.
        if (!$ctx['is_admin']) {
            $own_judge_id = $this->judge_id_for_mundane($ctx['mundane_id'], $competition_id);
            $judge_id = $own_judge_id;
        }
        if ($judge_id) {
            $where[] = "s.judge_id = $judge_id";
        }
        // Under blind judging a non-admin must not see which judge produced a score.
        $hide_judge = ($this->competition_is_anonymous($competition_id) && !$ctx['is_admin']);
        $wsql = implode(' AND ', $where);
        // #20: paginate only the broad (unscoped) query — a single-entry or single-judge fetch is
        // already narrow and must return its full set unchanged.
        $limit_sql = (!$entry_id && !$judge_id) ? $this->build_limit_clause($request) : '';
        $this->db->Clear();
        $rs = $this->db->query("
			SELECT s.*
			FROM " . DB_PREFIX . "as_score s
			INNER JOIN " . DB_PREFIX . "as_entry e ON e.entry_id = s.entry_id
			WHERE $wsql
		" . $limit_sql);
        $out = [];
        while ($rs && $rs->next()) {
            $out[] = [
                'ScoreId'     => (int)$rs->score_id,
                'EntryId'     => (int)$rs->entry_id,
                'JudgeId'     => $hide_judge ? null : (int)$rs->judge_id,
                'CriterionId' => (int)$rs->criterion_id,
                'Score'       => (float)$rs->score,
                'Feedback'    => $rs->feedback,
            ];
        }
        return Success($out);
    }

    // ------------------------------------------------------------------
    // #40: Entrant self-service results sharing.
    // An artisan can see their OWN entries across every competition, and — once a competition is
    // closed AND its share_with_entrants mode is not 'none' — the results for an entry they own.
    // Judge identity is ALWAYS blinded to 'Judge 1/2/...' here (never persona/mundane), regardless
    // of the competition's anonymous_judging flag, so entrant-facing results never unmask a judge.
    // ------------------------------------------------------------------

    // The caller's OWN A&S entries across all competitions. Shareable = the competition is closed
    // AND its share_with_entrants mode is not 'none' (i.e. GetMyEntryResults will honor a request
    // for this entry). SQL stays in the lib (F/architecture); the mundane filter is a bound param.
    public function GetMyEntries($token)
    {
        $mundane_id = (int) Ork3::$Lib->authorization->IsAuthorized($token);
        if (!valid_id($mundane_id)) {
            return NoAuthorization();
        }
        $this->db->Clear();
        $rs = $this->db->query(
            "SELECT e.entry_id, e.title, e.status, e.entry_number,
                    c.competition_id, c.name AS competition_name, c.competition_date,
                    c.status AS competition_status, c.share_with_entrants,
                    t.name AS taxonomy_name
             FROM " . DB_PREFIX . "as_entry e
             INNER JOIN " . DB_PREFIX . "as_participant p
                    ON p.participant_id = e.participant_id AND p.competition_id = e.competition_id
             INNER JOIN " . DB_PREFIX . "as_competition c ON c.competition_id = e.competition_id
             LEFT JOIN  " . DB_PREFIX . "as_taxonomy    t
                    ON t.taxonomy_id = e.taxonomy_id AND t.competition_id = e.competition_id
             WHERE p.mundane_id = :mid AND c.status <> 'draft'
             ORDER BY COALESCE(c.competition_date, DATE(c.start_date_time), DATE(c.created_at)) DESC, e.entry_id DESC",
            [':mid' => $mundane_id]
        );
        $out = [];
        while ($rs && $rs->next()) {
            $comp_status = strtolower((string)$rs->competition_status);
            $share       = strtolower((string)($rs->share_with_entrants ?: 'none'));
            $status      = $rs->status ?: 'registered';
            // Withdrawn and disqualified entries are left out of the results, so there is nothing to share.
            $shareable   = $comp_status === 'closed' && $share !== 'none' && !in_array($status, ['withdrawn', 'disqualified'], true);
            $out[] = [
                'EntryId'         => (int)$rs->entry_id,
                'EntryNumber'     => $rs->entry_number,
                'CompetitionId'   => (int)$rs->competition_id,
                'CompetitionName' => $rs->competition_name,
                'CompetitionDate' => $rs->competition_date,
                'CompetitionStatus' => $comp_status,
                'Status'          => $status,
                'Title'           => $rs->title,
                'TaxonomyName'    => $rs->taxonomy_name,
                'Shareable'       => $shareable,
                'Mode'            => $shareable ? $share : null,
            ];
        }
        return Success($out);
    }

    // How many entries one player may put into one competition themselves. Officers can add more.
    public const MAX_SELF_ENTRIES = 25;

    // Why this competition takes no entries from its entrants right now ('' = it does). $c is a
    // competition_row(). Entrants and officers read the same deadline rule: see past_everywhere.
    private function self_entry_closed_because($c)
    {
        if (empty($c['SelfEntry'])) {
            return 'Officers add the entries for this competition.';
        }
        if ($c['Status'] !== 'open' || $this->past_everywhere($c['EntriesDueAt'])) {
            return 'Entries are closed for this competition.';
        }
        return '';
    }

    // The signed-in caller and the competition they are looking at, or an error response.
    private function entrant_and_competition($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $ctx = $this->viewer_context($request['Token'] ?? '', $competition_id);
        if ($ctx['mundane_id'] <= 0) {
            return NoAuthorization();
        }
        $this->Competition->clear();
        $this->Competition->competition_id = $competition_id;
        if (!valid_id($competition_id) || !$this->Competition->find()) {
            return InvalidParameter('Competition not found');
        }
        $competition = $this->competition_row();
        if (!$this->can_view_basics($ctx, $competition)) {
            return NoAuthorization();
        }
        return ['mundane_id' => (int)$ctx['mundane_id'], 'competition' => $competition];
    }

    // One of the caller's own entries in this competition: ['status', 'number'], or null.
    private function own_entry($mundane_id, $competition_id, $entry_id)
    {
        $this->db->Clear();
        $rs = $this->db->query(
            "SELECT e.status, e.entry_number, e.participant_id, e.division_id FROM " . DB_PREFIX . "as_entry e
             INNER JOIN " . DB_PREFIX . "as_participant p ON p.participant_id = e.participant_id AND p.competition_id = e.competition_id
             WHERE e.entry_id = :eid AND e.competition_id = :cid AND p.mundane_id = :mid LIMIT 1",
            [':eid' => (int)$entry_id, ':cid' => (int)$competition_id, ':mid' => (int)$mundane_id]
        );
        if (!$rs || !$rs->next()) {
            return null;
        }
        return ['status' => $rs->status ?: 'registered', 'number' => (string)$rs->entry_number, 'participant_id' => (int)$rs->participant_id, 'division_id' => (int)$rs->division_id];
    }

    // The "My entries" section of a competition page: the caller's entries as they wrote them, what
    // they may still do with them, and, once the competition closes, how each one placed.
    public function GetMyCompetitionEntries($request)
    {
        $who = $this->entrant_and_competition($request);
        if (!isset($who['competition'])) {
            return $who;
        }
        $c   = $who['competition'];
        $cid = $c['CompetitionId'];
        $this->db->Clear();
        $rs = $this->db->query(
            "SELECT e.entry_id, e.entry_number, e.title, e.description, e.documentation, e.taxonomy_id, e.status, v.division_id, v.name AS division_name, t.name AS taxonomy_name
             FROM " . DB_PREFIX . "as_entry e
             INNER JOIN " . DB_PREFIX . "as_participant p ON p.participant_id = e.participant_id AND p.competition_id = e.competition_id
             LEFT JOIN  " . DB_PREFIX . "as_taxonomy t ON t.taxonomy_id = e.taxonomy_id AND t.competition_id = e.competition_id
             LEFT JOIN  " . DB_PREFIX . "as_division v ON v.division_id = e.division_id AND v.competition_id = e.competition_id
             WHERE e.competition_id = :cid AND p.mundane_id = :mid ORDER BY e.entry_id",
            [':cid' => $cid, ':mid' => $who['mundane_id']]
        );
        $entries = [];
        while ($rs && $rs->next()) {
            $entries[] = [
                'EntryId'       => (int)$rs->entry_id,
                'EntryNumber'   => $rs->entry_number,
                'Title'         => $rs->title,
                'Description'   => $rs->description,
                'Documentation' => $rs->documentation,
                'TaxonomyId'    => $rs->taxonomy_id ? (int)$rs->taxonomy_id : null,
                'TaxonomyName'  => $rs->taxonomy_name,
                'DivisionId'    => $rs->division_id ? (int)$rs->division_id : null,
                'DivisionName'  => $rs->division_name,
                'Status'        => $rs->status ?: 'registered',
            ];
        }
        $why_not   = $this->self_entry_closed_because($c);
        $divisions = $this->divisions_for($who['mundane_id'], $cid);
        $closed    = $c['Status'] === 'closed';
        $places  = ($closed && $entries) ? $this->places_from_detail($this->load_results_detail($cid)) : null;
        foreach ($entries as &$e) {
            $registered = $e['Status'] === 'registered';
            $out        = in_array($e['Status'], self::EXCLUDED_ENTRY_STATUSES, true);
            $e['CanEdit']     = $why_not === '' && $registered;
            $e['CanWithdraw'] = $c['SelfEntry'] && !$closed && $registered;
            $e['CanRestore']  = $why_not === '' && $e['Status'] === 'withdrawn';
            $e['Shareable']   = $closed && !$out && $c['ShareWithEntrants'] !== 'none';
            $e['Place']       = $places ? ($places[$e['EntryId']] ?? null) : null;
        }
        unset($e);
        // Nowhere to enter: say so before they fill in the form.
        if ($why_not === '' && $divisions && !in_array('', array_column($divisions, 'Over'), true)) {
            $why_not = 'You are past the ladder limits of every division. Ask the officers running the competition.';
        }
        return Success([
            'CanEnter'    => $why_not === '' && count($entries) < self::MAX_SELF_ENTRIES,
            'WhyNot'      => $why_not,
            'Divisions'   => $divisions,
            'Mode'        => $c['ShareWithEntrants'],
            'Entries'     => $entries,
        ]);
    }

    // The divisions, each with what puts this player past its limits (Over, '' when they may enter it).
    private function divisions_for($mundane_id, $competition_id)
    {
        $rows = $this->division_rows($competition_id);
        $held = $rows ? $this->compute_ladder_counts_for_participants([['MundaneId' => $mundane_id]], $this->ladder_cutoff($competition_id))[$mundane_id] ?? [] : [];
        return array_map(function ($d) use ($held) {
            return $d + ['Over' => $this->over_caps($held, $d['Caps'])];
        }, $rows);
    }

    // A member enters the competition, or changes an entry of their own that nobody has checked in.
    public function SaveMyEntry($request)
    {
        $who = $this->entrant_and_competition($request);
        if (!isset($who['competition'])) {
            return $who;
        }
        $mid = $who['mundane_id'];
        $cid = $who['competition']['CompetitionId'];
        $why_not = $this->self_entry_closed_because($who['competition']);
        if ($why_not !== '') {
            return InvalidParameter($why_not);
        }
        $title         = trim((string)($request['Title'] ?? ''));
        $description   = trim((string)($request['Description'] ?? ''));
        $documentation = trim((string)($request['Documentation'] ?? ''));
        if ($title === '') {
            return InvalidParameter('Give your entry a title.');
        }
        if (mb_strlen($title) > 255) {
            return InvalidParameter('Titles can be at most 255 characters.');
        }
        // Both columns hold 65,535 bytes; anything longer would be cut off without a word.
        if (strlen($description) > 65000 || strlen($documentation) > 65000) {
            return InvalidParameter('The description and the documentation can each be about 60,000 characters at most.');
        }
        $entry_id = (int)($request['EntryId'] ?? 0);
        $own = null;
        if (valid_id($entry_id)) {
            $own = $this->own_entry($mid, $cid, $entry_id);
            if (!$own) {
                return NoAuthorization();
            }
            if ($own['status'] !== 'registered') {
                return InvalidParameter($own['status'] === 'checked_in'
                    ? 'This entry is already checked in, so it can no longer be changed. Ask an officer if something is wrong.'
                    : "This entry is {$own['status']}, so it can not be changed.");
            }
        }
        $taxonomy_id = (int)($request['TaxonomyId'] ?? 0);
        $this->db->Clear();
        $rs = $this->db->query("SELECT taxonomy_id FROM " . DB_PREFIX . "as_taxonomy WHERE taxonomy_id = $taxonomy_id AND competition_id = $cid AND active = 1 LIMIT 1");
        if (!$rs || !$rs->next()) {
            return InvalidParameter('Pick a field for your entry.');
        }
        // An entry stays where an officer put it, even past a limit; moving it is held to the limits.
        $division_id = (int)($request['DivisionId'] ?? $own['division_id'] ?? 0);
        $divisions   = array_column($this->divisions_for($mid, $cid), null, 'DivisionId');
        if ($divisions && !isset($divisions[$division_id])) {
            return InvalidParameter('Pick a division for your entry.');
        }
        if ($divisions && $division_id !== ($own['division_id'] ?? 0) && $divisions[$division_id]['Over'] !== '') {
            return InvalidParameter('You are past the limit for ' . $divisions[$division_id]['Name'] . ' (' . $divisions[$division_id]['Over'] . '). Pick another division, or ask the officers.');
        }
        if (!$own) {
            $this->db->Clear();
            $rs = $this->db->query("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "as_entry e INNER JOIN " . DB_PREFIX . "as_participant p ON p.participant_id = e.participant_id WHERE e.competition_id = $cid AND p.mundane_id = $mid");
            if ($rs && $rs->next() && (int)$rs->n >= self::MAX_SELF_ENTRIES) {
                return InvalidParameter('You can enter ' . self::MAX_SELF_ENTRIES . ' pieces yourself. Ask an officer to add more.');
            }
        }
        $participant_id = $own ? $own['participant_id'] : $this->own_participant_id($mid, $cid);
        if (!valid_id($participant_id)) {
            return ProcessingError('Your entry could not be saved.');
        }
        return $this->write_entry($cid, [
            'EntryId'       => $own ? $entry_id : 0,
            'EntryNumber'   => $own ? $own['number'] : '',
            'ParticipantId' => $participant_id,
            'TaxonomyId'    => $taxonomy_id,
            'DivisionId'    => $divisions ? $division_id : 0,
            'Title'         => $title,
            'Description'   => $description,
            'Documentation' => $documentation,
        ]);
    }

    // The caller's roster row in a competition, added the first time they enter it.
    private function own_participant_id($mundane_id, $competition_id)
    {
        $mid  = (int)$mundane_id;
        $cid  = (int)$competition_id;
        $find = "SELECT participant_id FROM " . DB_PREFIX . "as_participant WHERE competition_id = $cid AND mundane_id = $mid ORDER BY participant_id LIMIT 1";
        $this->db->Clear();
        $rs = $this->db->query($find);
        if ($rs && $rs->next()) {
            return (int)$rs->participant_id;
        }
        $this->db->Clear();
        $this->db->query("INSERT INTO " . DB_PREFIX . "as_participant (competition_id, mundane_id, persona, park_id) SELECT $cid, mundane_id, persona, NULLIF(park_id, 0) FROM " . DB_PREFIX . "mundane WHERE mundane_id = $mid");
        $this->db->Clear();
        $rs = $this->db->query($find);
        return ($rs && $rs->next()) ? (int)$rs->participant_id : 0;
    }

    // An entrant withdraws an entry that nobody has checked in, or puts a withdrawn one back.
    public function WithdrawMyEntry($request)
    {
        $who = $this->entrant_and_competition($request);
        if (!isset($who['competition'])) {
            return $who;
        }
        $c        = $who['competition'];
        $entry_id = (int)($request['EntryId'] ?? 0);
        $own      = $this->own_entry($who['mundane_id'], $c['CompetitionId'], $entry_id);
        if (!$own) {
            return NoAuthorization();
        }
        $restore = !empty($request['Undo']);
        $why_not = $this->self_entry_closed_because($c);
        // Pulling out is possible until the results are fixed; coming back is a new entry.
        if ($restore ? $why_not !== '' : (!$c['SelfEntry'] || $c['Status'] === 'closed')) {
            return InvalidParameter($why_not);
        }
        return $this->move_entry($c['CompetitionId'], $entry_id, $restore ? 'withdrawn' : 'registered', $restore ? 'registered' : 'withdrawn');
    }

    // Change an entry's status only if it still is what the caller saw, so two people acting at once
    // can not undo each other. Being there already is a success.
    private function move_entry($competition_id, $entry_id, $from, $to)
    {
        $cid = (int)$competition_id;
        $eid = (int)$entry_id;
        $this->invalidate_results_cache($cid);
        $this->db->Clear();
        $this->db->query("UPDATE " . DB_PREFIX . "as_entry SET status = '$to' WHERE entry_id = $eid AND competition_id = $cid AND status = '$from'");
        $this->db->Clear();
        $rs  = $this->db->query("SELECT status FROM " . DB_PREFIX . "as_entry WHERE entry_id = $eid AND competition_id = $cid LIMIT 1");
        $now = ($rs && $rs->next()) ? (string)$rs->status : '';
        if ($now === $to) {
            return Success($eid);
        }
        if ($now === '') {
            return InvalidParameter('Entry does not belong to this competition.');
        }
        return InvalidParameter('This entry is ' . str_replace('_', ' ', $now) . ' now. Reload the page to see where it stands.');
    }

    // A judge or an officer notes that a piece has arrived. Only then can it be scored.
    public function CheckInEntry($request)
    {
        $cid = (int)($request['CompetitionId'] ?? 0);
        $eid = (int)($request['EntryId'] ?? 0);
        $ctx = $this->viewer_context($request['Token'] ?? '', $cid);
        if (!$ctx['privileged']) {
            return NoAuthorization();
        }
        $this->db->Clear();
        $rs = $this->db->query("SELECT status FROM " . DB_PREFIX . "as_competition WHERE competition_id = $cid LIMIT 1");
        if (!$rs || !$rs->next() || !in_array((string)$rs->status, ['open', 'judging'], true)) {
            return InvalidParameter('Entries are checked in while the competition is open or being judged.');
        }
        if (!$ctx['is_admin'] && $this->own_entry($ctx['mundane_id'], $cid, $eid)) {
            return InvalidParameter('Another judge or an officer has to check in your own entry.');
        }
        if (empty($request['Undo'])) {
            return $this->move_entry($cid, $eid, 'registered', 'checked_in');
        }
        $this->db->Clear();
        $rs = $this->db->query("SELECT s.score_id FROM " . DB_PREFIX . "as_score s WHERE s.entry_id = $eid LIMIT 1");
        if ($rs && $rs->next()) {
            return InvalidParameter('This entry already has scores, so it stays checked in.');
        }
        return $this->move_entry($cid, $eid, 'checked_in', 'registered');
    }

    // entry_id => [Rank, Of, Division, Awards] from a full results bundle, for the entries that were
    // scored. With divisions, an entry placed among the entries of its own.
    // An award for a set of pieces counts for each piece in the set.
    private function places_from_detail($detail)
    {
        if (!is_array($detail)) {
            return [];
        }
        $this->add_places($detail);
        $out  = [];
        $size = [];
        foreach ($detail['Entries'] as $e) {
            if ($e['Rank'] !== null) {
                $in = (int)($e['DivisionId'] ?? 0);
                $size[$in] = ($size[$in] ?? 0) + 1;
                $out[(int)$e['EntryId']] = ['Rank' => $in ? $e['DivisionRank'] : $e['Rank'], 'Of' => $in, 'Division' => $in ? $e['DivisionName'] : null, 'Awards' => []];
            }
        }
        foreach ($detail['Awards'] as $aw) {
            $several = count($aw['Winners']) > 1;
            foreach ($aw['Winners'] as $w) {
                $won = ['Name' => (string)($aw['Award']['Name'] ?? ''), 'Place' => $several ? (int)$w['Place'] : 1];
                $ids = !empty($w['TopEntries']) ? array_column($w['TopEntries'], 'EntryId') : [$w['EntryId'] ?? 0];
                foreach ($ids as $eid) {
                    if (isset($out[(int)$eid])) {
                        $out[(int)$eid]['Awards'][] = $won;
                    }
                }
            }
        }
        foreach ($out as &$o) {
            $o['Of'] = $o['Of'] ? $size[$o['Of']] : count($out);
        }
        unset($o);
        return $out;
    }

    // A player's results for the Awards tab of their profile: their scored entries in closed
    // competitions, newest first, with places and awards but never scores. The player switches this on
    // themselves (show_as_results), and the profile controller only asks when they have. An entry whose
    // entrant is still anonymous is left out for everyone else and marked NamesHidden for the player.
    public function GetPlayerResults($request)
    {
        $player = (int)($request['MundaneId'] ?? 0);
        if (!valid_id($player)) {
            return InvalidParameter('MundaneId required');
        }
        $viewer = (int) Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $this->db->Clear();
        $rs = $this->db->query("
			SELECT e.entry_id, e.title, t.name AS taxonomy_name, c.competition_id, c.name, c.competition_date, c.anonymous_judging, c.reveal_names, c.status
			FROM " . DB_PREFIX . "as_entry e
			INNER JOIN " . DB_PREFIX . "as_participant p ON p.participant_id = e.participant_id AND p.competition_id = e.competition_id
			INNER JOIN " . DB_PREFIX . "as_competition c ON c.competition_id = e.competition_id
			LEFT JOIN  " . DB_PREFIX . "as_taxonomy    t ON t.taxonomy_id = e.taxonomy_id AND t.competition_id = e.competition_id
			WHERE p.mundane_id = $player AND c.status = 'closed'
			  AND e.status NOT IN ('" . implode("', '", self::EXCLUDED_ENTRY_STATUSES) . "')
			ORDER BY COALESCE(c.competition_date, DATE(c.start_date_time), DATE(c.created_at)) DESC, c.competition_id DESC, e.entry_id
		");
        $rows = [];
        while ($rs && $rs->next()) {
            $hidden = $this->names_hidden_in((int)$rs->anonymous_judging, (int)$rs->reveal_names, (string)$rs->status);
            if ($hidden && $viewer !== $player) {
                continue;
            }
            $rows[] = [
                'EntryId'         => (int)$rs->entry_id,
                'Title'           => $rs->title,
                'TaxonomyName'    => $rs->taxonomy_name,
                'CompetitionId'   => (int)$rs->competition_id,
                'CompetitionName' => $rs->name,
                'CompetitionDate' => $rs->competition_date,
                'NamesHidden'     => $hidden,
            ];
        }
        $places = [];
        $out    = [];
        foreach ($rows as $row) {
            $cid = $row['CompetitionId'];
            $places[$cid] = $places[$cid] ?? $this->places_from_detail($this->load_results_detail($cid));
            if (isset($places[$cid][$row['EntryId']])) {
                $out[] = $row + $places[$cid][$row['EntryId']];
            }
        }
        return Success($out);
    }

    // Competitions where the caller is a seated judge and judging is not over, for the link on their
    // own profile. Scoring opens when an officer moves the competition to 'judging'.
    public function GetMyJudging($token)
    {
        $mundane_id = (int) Ork3::$Lib->authorization->IsAuthorized($token);
        if (!valid_id($mundane_id)) {
            return NoAuthorization();
        }
        $this->db->Clear();
        $rs = $this->db->query(
            "SELECT DISTINCT c.competition_id, c.name, c.status, c.competition_date, c.judging_starts_at
             FROM " . DB_PREFIX . "as_judge j
             INNER JOIN " . DB_PREFIX . "as_competition c ON c.competition_id = j.competition_id
             WHERE j.mundane_id = :mid AND c.status IN ('open', 'judging')
             ORDER BY c.status = 'judging' DESC, c.competition_date, c.competition_id",
            [':mid' => $mundane_id]
        );
        $out = [];
        while ($rs && $rs->next()) {
            $out[] = [
                'CompetitionId'   => (int)$rs->competition_id,
                'Name'            => $rs->name,
                'Status'          => $rs->status,
                'CompetitionDate' => $rs->competition_date,
                'JudgingStartsAt' => $rs->judging_starts_at,
            ];
        }
        return Success($out);
    }

    // Results for a single entry the caller OWNS, gated on the competition being closed AND
    // share_with_entrants <> 'none'. Honors the sharing mode:
    //   'feedback'        => judges' written feedback only (no score numbers).
    //   'scores'          => aggregate + per-criterion + per-judge scores (no feedback).
    //   'scores_feedback' => both.
    // Judge identity is ALWAYS blinded to 'Judge 1/2/...'. Returns NoAuthorization when the entry
    // is not owned by the caller or the competition is not in a shareable state.
    public function GetMyEntryResults($token, $entry_id)
    {
        $mundane_id = (int) Ork3::$Lib->authorization->IsAuthorized($token);
        if (!valid_id($mundane_id)) {
            return NoAuthorization();
        }
        $entry_id = (int)$entry_id;
        if (!valid_id($entry_id)) {
            return InvalidParameter();
        }

        // Ownership + shareability gate in a single read: the entry's participant must be the caller,
        // and its competition must be closed with a non-'none' sharing mode.
        $this->db->Clear();
        $rs = $this->db->query(
            "SELECT e.entry_id, e.competition_id, e.title,
                    c.name AS competition_name, c.competition_date,
                    c.status AS competition_status, c.share_with_entrants, c.aggregation_method,
                    t.name AS taxonomy_name,
                    p.mundane_id AS participant_mundane_id
             FROM " . DB_PREFIX . "as_entry e
             INNER JOIN " . DB_PREFIX . "as_participant p
                    ON p.participant_id = e.participant_id AND p.competition_id = e.competition_id
             INNER JOIN " . DB_PREFIX . "as_competition c ON c.competition_id = e.competition_id
             LEFT JOIN  " . DB_PREFIX . "as_taxonomy    t
                    ON t.taxonomy_id = e.taxonomy_id AND t.competition_id = e.competition_id
             WHERE e.entry_id = :eid
             LIMIT 1",
            [':eid' => $entry_id]
        );
        if (!$rs || !$rs->next()) {
            return NoAuthorization();
        }
        if ((int)$rs->participant_mundane_id !== $mundane_id) {
            return NoAuthorization();
        }
        $comp_status = strtolower((string)$rs->competition_status);
        $share       = strtolower((string)($rs->share_with_entrants ?: 'none'));
        if ($comp_status !== 'closed' || $share === 'none') {
            return NoAuthorization();
        }
        $competition_id = (int)$rs->competition_id;
        $want_scores    = ($share === 'scores' || $share === 'scores_feedback');
        $want_feedback  = ($share === 'feedback' || $share === 'scores_feedback');

        $detail = [
            'EntryId'         => $entry_id,
            'CompetitionId'   => $competition_id,
            'CompetitionName' => $rs->competition_name,
            'CompetitionDate' => $rs->competition_date,
            'Title'           => $rs->title,
            'TaxonomyName'    => $rs->taxonomy_name,
            'Mode'            => $share,
        ];

        // The same bundle the Results tab reads, so an entrant's score is always the published one.
        // A correction made after the close changes neither until the competition is closed again.
        $results = $this->load_results_detail($competition_id);
        if (!is_array($results)) {
            return ProcessingError('Results are not available right now.');
        }
        $entry = null;
        foreach (($results['Entries'] ?? []) as $e) {
            if ((int)$e['EntryId'] === $entry_id) {
                $entry = $e;
                break;
            }
        }
        $crit_name = [];
        foreach (($results['Criteria'] ?? []) as $c) {
            $crit_name[(int)$c['CriterionId']] = (string)$c['Name'];
        }
        // Results frozen before feedback was stored with them: read it from the scores.
        $feedback_map = array_key_exists('EntryFeedback', $results)
            ? $results['EntryFeedback']
            : $this->feedback_by_entry($competition_id);
        $feedback = $entry ? ($feedback_map[$entry_id] ?? []) : [];

        // Blind judge identity: stable 'Judge N' labels in judge_id order. Never expose the judge's
        // mundane/persona, regardless of the competition's anonymous_judging setting.
        $by_judge  = $entry['JudgeCriterionScores'] ?? [];
        $judge_ids = array_values(array_unique(array_map('intval', array_merge(array_keys($by_judge), array_keys($feedback)))));
        sort($judge_ids);
        $label = [];
        foreach ($judge_ids as $n => $jid) {
            $label[$jid] = 'Judge ' . ($n + 1);
        }

        if ($want_scores) {
            $crit_out = [];
            foreach ($crit_name as $cid => $cname) {
                $avg = $entry['CriterionAverages'][$cid] ?? null;
                $crit_out[] = [
                    'CriterionId' => $cid,
                    'Name'        => $cname,
                    'Average'     => $avg !== null ? round((float)$avg, 2) : null,
                ];
            }
            $judge_out = [];
            foreach ($judge_ids as $jid) {
                if (!isset($by_judge[$jid])) {
                    continue;
                }
                $cells = [];
                foreach ($by_judge[$jid] as $cid => $sc) {
                    $cells[] = ['CriterionId' => (int)$cid, 'Name' => $crit_name[(int)$cid] ?? '', 'Score' => round((float)$sc, 2)];
                }
                $judge_out[] = [
                    'Judge'    => $label[$jid],
                    'Total'    => round((float)($entry['JudgeScores'][$jid] ?? 0), 2),
                    'Criteria' => $cells,
                    'Partial'  => in_array($jid, $entry['PartialJudgeIds'] ?? [], true),
                ];
            }
            $detail['Aggregate']         = isset($entry['Aggregate']) ? round((float)$entry['Aggregate'], 2) : null;
            $detail['JudgeCount']        = (int)($entry['JudgeCount'] ?? 0);
            $detail['AggregationMethod'] = (string)($results['Competition']['AggregationMethod'] ?? 'average');
            $detail['CriterionScores']   = $crit_out;
            $detail['JudgeScores']       = $judge_out;
        }

        if ($want_feedback) {
            $fb_out = [];
            foreach ($judge_ids as $jid) {
                if (!empty($feedback[$jid])) {
                    $fb_out[] = ['Judge' => $label[$jid], 'Feedback' => $feedback[$jid]];
                }
            }
            $detail['Feedback'] = $fb_out;
        }

        return Success($detail);
    }

    // Written feedback for a competition: entry_id => judge_id => [ {CriterionName, Feedback} ].
    private function feedback_by_entry($competition_id)
    {
        $this->db->Clear();
        $rs = $this->db->query(
            "SELECT s.entry_id, s.judge_id, s.criterion_id, s.feedback, c.name AS criterion_name
             FROM " . DB_PREFIX . "as_score s
             INNER JOIN " . DB_PREFIX . "as_entry e ON e.entry_id = s.entry_id
             LEFT JOIN  " . DB_PREFIX . "as_criterion c ON c.criterion_id = s.criterion_id
             WHERE e.competition_id = :cid AND TRIM(COALESCE(s.feedback, '')) <> ''
             ORDER BY s.entry_id, s.judge_id, c.sort_order, c.criterion_id",
            [':cid' => (int)$competition_id]
        );
        $out = [];
        while ($rs && $rs->next()) {
            $out[(int)$rs->entry_id][(int)$rs->judge_id][] = [
                'CriterionId'   => (int)$rs->criterion_id,
                'CriterionName' => (string)$rs->criterion_name,
                'Feedback'      => trim((string)$rs->feedback),
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Awards (definitions)
    // ------------------------------------------------------------------

    public function SaveAward($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }
        if ($long = $this->name_too_long($request['Name'] ?? '')) {
            return InvalidParameter($long);
        }
        $this->invalidate_results_cache($competition_id); // F14
        $this->Award->clear();
        // F28: whether this award already carries a rules JSON. Captured inside the edit branch,
        // right after find() populates the active record (reading a yapo field on a fresh/new,
        // never-found record throws "no active record set").
        $existing_rules_present = false;
        if (valid_id($request['AwardId'] ?? null)) {
            $this->Award->award_id = (int)$request['AwardId'];
            if (!$this->Award->find()) {
                return InvalidParameter();
            }
            if ((int)$this->Award->competition_id !== $competition_id) {
                return NoAuthorization();
            }
            $existing_rules_present = !empty($this->Award->rules);
        } else {
            $this->Award->competition_id = $competition_id;
        }
        $this->Award->name                    = trim($request['Name'] ?? 'Award');
        $this->Award->description             = $request['Description'] ?? '';
        $this->Award->award_type              = $request['AwardType'] ?? 'best_in_show';

        // F28: the rules JSON is CANONICAL. When an award has (or is receiving) a rules JSON, the
        // results/preset compute path (extract_rules) reads it and IGNORES the structured columns
        // (field_taxonomy_id / top_n / min_distinct_fields / min_distinct_categories), so we STOP
        // persisting those columns to avoid storing stale, contradictory data.
        $clearRules = false;
        $has_rules  = $existing_rules_present;
        if (array_key_exists('Rules', $request)) {
            $rules = is_array($request['Rules']) ? $request['Rules'] : json_decode((string)$request['Rules'], true);
            // `rules` is a JSON column with a json_valid() CHECK — writing '' is rejected
            // (silent save failure). Store valid JSON when present; otherwise clear to NULL.
            if (is_array($rules) && !empty($rules)) {
                if ($why = $this->rules_problem($rules, $competition_id)) {
                    return InvalidParameter($why);
                }
                $this->Award->rules = json_encode($rules);
                $has_rules = true;
            } else {
                $this->Award->rules = null; // yapo drops null on UPDATE; raw-clear below handles existing rows
                $clearRules = true;
                $has_rules  = false;
            }
        }

        if ($has_rules) {
            // F28: structured columns are ignored under rules precedence — clear them so a later
            // edit or preset snapshot can't resurrect stale values. '' clears the nullable INT
            // columns (yapo drops a literal null on UPDATE).
            $this->Award->field_taxonomy_id       = '';
            $this->Award->top_n                   = '';
            $this->Award->min_distinct_fields     = '';
            $this->Award->min_distinct_categories = '';
        } else {
            // F25: a supplied field id must belong to THIS competition, else a field-scoped award
            // silently targets a foreign/stale field.
            $field_tax = valid_id($request['FieldTaxonomyId'] ?? null) ? (int)$request['FieldTaxonomyId'] : 0;
            if ($field_tax > 0) {
                $this->db->Clear();
                $chk = $this->db->query("SELECT taxonomy_id FROM " . DB_PREFIX . "as_taxonomy WHERE taxonomy_id = $field_tax AND competition_id = $competition_id LIMIT 1");
                if (!$chk || !$chk->next()) {
                    return InvalidParameter('Award field does not belong to this competition.');
                }
            } elseif (in_array($request['AwardType'] ?? '', ['best_in_field', 'best_in_category'], true)) {
                return InvalidParameter('Choose the field or category this award is for.');
            }
            $this->Award->field_taxonomy_id       = $field_tax > 0 ? $field_tax : '';
            $this->Award->top_n                   = isset($request['TopN']) && $request['TopN'] !== '' ? (int)$request['TopN'] : '';
            $this->Award->min_distinct_fields     = isset($request['MinDistinctFields']) && $request['MinDistinctFields'] !== '' ? (int)$request['MinDistinctFields'] : '';
            $this->Award->min_distinct_categories = isset($request['MinDistinctCategories']) && $request['MinDistinctCategories'] !== '' ? (int)$request['MinDistinctCategories'] : '';
        }
        // An edit that sends no order keeps the one it has.
        if (isset($request['SortOrder'])) {
            $this->Award->sort_order = (int)$request['SortOrder'];
        } elseif (!valid_id($request['AwardId'] ?? null)) {
            $this->Award->sort_order = $this->next_sort_order('as_award', $competition_id);
        }
        // F25: clear stale bindings from the field-ownership check before save().
        $this->db->Clear();
        $this->Award->save();
        $award_id = (int)$this->Award->award_id;
        if ($clearRules && $award_id > 0) {
            $this->db->Clear();
            $this->db->query("UPDATE " . DB_PREFIX . "as_award SET rules = NULL WHERE award_id = $award_id");
        }
        return Success($award_id);
    }

    // Why a formula can never pick a winner in this competition, or '' when it can. An award scoped to
    // no field (or to another competition's) saved without complaint and then never matched an entry.
    private function rules_problem($rules, $competition_id)
    {
        $depths = [];
        foreach ($this->taxonomy_rows($competition_id) as $t) {
            $depths[$t['TaxonomyId']] = $t['Depth'];
        }
        $criteria = array_column($this->criteria_rows($competition_id), 'CriterionId');
        $divisions = array_column($this->division_rows($competition_id), 'DivisionId');
        foreach ((array)($rules['eligibility'] ?? []) as $rule) {
            switch ($rule['kind'] ?? '') {
                case 'division':
                    if (!in_array((int)($rule['division_id'] ?? 0), $divisions, true)) {
                        return 'Choose which division this award is for.';
                    }
                    break;
                case 'ladder_caps':
                    $caps = $this->clean_caps($rule['caps'] ?? []);
                    if (!$caps || is_string($caps)) {
                        return $caps ?: 'Set a limit for at least one ladder.';
                    }
                    break;
                case 'field':
                    if (($depths[(int)($rule['field_taxonomy_id'] ?? 0)] ?? null) !== 0) {
                        return 'Choose which field this award is for.';
                    }
                    break;
                case 'category':
                    if (($depths[(int)($rule['category_taxonomy_id'] ?? 0)] ?? null) !== 1) {
                        return 'Choose which category this award is for.';
                    }
                    break;
                case 'min_criterion':
                    if (!in_array((int)($rule['criterion_id'] ?? 0), $criteria, true)) {
                        return 'Choose the criterion for the minimum-score rule.';
                    }
                    if (!is_numeric($rule['threshold'] ?? null)) {
                        return 'Enter the lowest score for the minimum-score rule.';
                    }
                    break;
                case 'min_judges':
                    if (!is_numeric($rule['value'] ?? null) || $rule['value'] < 1) {
                        return 'Enter how many judges must have finished an entry.';
                    }
                    break;
                case 'max_ladder_count':
                    if (!is_numeric($rule['threshold'] ?? null) || $rule['threshold'] < 0) {
                        return 'Enter the highest rank on the entry’s own ladder.';
                    }
                    break;
            }
        }
        foreach ((array)($rules['tiebreakers'] ?? []) as $tb) {
            if (($tb['kind'] ?? '') === 'higher_in_criterion' && !in_array((int)($tb['criterion_id'] ?? 0), $criteria, true)) {
                return 'Choose the criterion that breaks a tie.';
            }
        }
        $ranking = $rules['ranking'] ?? [];
        if (($ranking['mode'] ?? '') === 'weighted') {
            $total = 0;
            foreach ((array)($ranking['weights'] ?? []) as $cid => $w) {
                if (!is_numeric($w) || $w < 0) {
                    return 'The weights must be numbers of 0 or more.';
                }
                $total += in_array((int)$cid, $criteria, true) ? $w : 0;
            }
            if ($total <= 0) {
                return 'Give at least one criterion a weight above 0.';
            }
        }
        if ($this->ranks_artisans($rules)) {
            $n = $ranking['mode'] === 'top_n_per_participant' ? (int)($ranking['n'] ?? 5) : PHP_INT_MAX;
            if ($n < 1 || $n > 50) {
                return 'Count from 1 to 50 entries per artisan.';
            }
            foreach (['min_fields' => ['different fields', 0], 'min_categories' => ['different categories', 1], 'min_subcategories' => ['different subcategories', 2]] as $k => [$what, $depth]) {
                $want = (int)($rules['diversity'][$k] ?? 0);
                if ($want > $n) {
                    return "An artisan’s best $n cannot cover $want $what. Count more entries or ask for fewer.";
                }
                $have = count(array_filter($depths, function ($d) use ($depth) {
                    return $depth === 2 ? $d >= 2 : $d === $depth;
                }));
                if ($want > $have) {
                    return "This competition does not have $want $what.";
                }
            }
        }
        $win = $rules['winners'] ?? [];
        if (($win['mode'] ?? '') === 'above_threshold' && !is_numeric($win['threshold'] ?? null)) {
            return 'Enter the score an entry must reach.';
        }
        if (($win['mode'] ?? '') === 'top_n' && (int)($win['n'] ?? 3) < 1) {
            return 'Enter how many places this award has.';
        }
        if (($ranking['mode'] ?? '') === 'criterion_only' && ($ranking['criterion_id'] ?? '') !== 'documentation'
            && !in_array((int)($ranking['criterion_id'] ?? 0), $criteria, true)) {
            return 'Choose the criterion to rank on.';
        }
        return '';
    }

    public function DeleteAward($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $award_id       = (int)($request['AwardId'] ?? 0);
        if (!$this->check_auth($request['Token'], $competition_id)) {
            return NoAuthorization();
        }
        $this->invalidate_results_cache($competition_id); // F14
        $this->db->Clear();
        $this->db->query("DELETE FROM " . DB_PREFIX . "as_award WHERE award_id = $award_id AND competition_id = $competition_id");
        $this->db->query("DELETE FROM " . DB_PREFIX . "as_award_decision WHERE award_id = $award_id AND competition_id = $competition_id");
        return Success();
    }

    public function GetAwards($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        // How it is judged is no secret: entrants plan their work around it.
        if (!$this->authorize_rules($request['Token'] ?? '', $competition_id)) {
            return NoAuthorization();
        }
        return Success($this->award_rows($competition_id));
    }

    private function award_rows($competition_id)
    {
        $competition_id = (int)$competition_id;
        $this->db->Clear();
        $rs = $this->db->query("
			SELECT a.*, t.name AS field_name
			FROM " . DB_PREFIX . "as_award a
			LEFT JOIN " . DB_PREFIX . "as_taxonomy t ON t.taxonomy_id = a.field_taxonomy_id
			WHERE a.competition_id = $competition_id
			ORDER BY a.sort_order, a.award_id
		");
        $out = [];
        while ($rs && $rs->next()) {
            $out[] = [
                'AwardId'               => (int)$rs->award_id,
                'Name'                  => $rs->name,
                'Description'           => $rs->description,
                'AwardType'             => $rs->award_type,
                'FieldTaxonomyId'       => $rs->field_taxonomy_id ? (int)$rs->field_taxonomy_id : null,
                'FieldName'             => $rs->field_name,
                'TopN'                  => $rs->top_n !== null ? (int)$rs->top_n : null,
                'MinDistinctFields'     => $rs->min_distinct_fields !== null ? (int)$rs->min_distinct_fields : null,
                'MinDistinctCategories' => $rs->min_distinct_categories !== null ? (int)$rs->min_distinct_categories : null,
                'Rules'                 => $rs->rules ? json_decode($rs->rules, true) : null,
                'SortOrder'             => (int)$rs->sort_order,
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Results computation
    // ------------------------------------------------------------------

    // #11/#17: public results entry point. The bundle is always built (or read) in full and then
    // redacted once for the viewer, so live and closed results cannot disagree about what is hidden,
    // and a rule that needs the artisan's record picks the same winner whoever is looking.
    public function ComputeResults($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!valid_id($competition_id)) {
            return InvalidParameter('CompetitionId required');
        }
        // F2: officers and seated judges, or any member once the competition is closed.
        if (!$this->authorize_read($request['Token'] ?? '', $competition_id, $ctx)) {
            return NoAuthorization();
        }
        $detail = $this->load_results_detail($competition_id);
        if (!is_array($detail)) {
            return InvalidParameter('Competition not found');
        }
        // A judge who is also competing waits for the close like every other entrant. They can still
        // score the fields they are not in.
        if ($this->must_wait_for_close($ctx, $competition_id)) {
            return InvalidParameter(self::WAIT_FOR_CLOSE);
        }
        // Feedback is frozen for entrants' own results (GetMyEntryResults) and never leaves here.
        unset($detail['EntryFeedback']);
        $this->add_places($detail);
        if ($ctx['is_admin'] && $detail['Competition']['Status'] !== 'closed') {
            $detail['Checks'] = $this->review_checks($detail);
        }
        $this->redact_detail_for_viewer($detail, $ctx, $competition_id);
        return Success($detail);
    }

    private const WAIT_FOR_CLOSE = 'You have an entry in this competition, so you can see the results once it closes.';

    private function must_wait_for_close($ctx, $competition_id)
    {
        return !$ctx['is_admin'] && !$this->competition_is_closed($competition_id)
            && $this->entrant_fields((int)$ctx['mundane_id'], $competition_id, [])['entries'];
    }

    // Every judge's scores and comments, from the same bundle as the rest of the results: frozen once the
    // competition is closed. Officers only, for the export. Scores: [EntryId, JudgeId, CriterionId,
    // CriterionName, Score, Feedback].
    public function GetResultScores($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!$this->check_auth($request['Token'] ?? '', $competition_id)) {
            return NoAuthorization();
        }
        $detail = $this->load_results_detail($competition_id);
        if (!is_array($detail)) {
            return InvalidParameter('Competition not found');
        }
        $feedback = $detail['EntryFeedback'] ?? $this->feedback_by_entry($competition_id);
        $names    = array_column($detail['Criteria'] ?? [], 'Name', 'CriterionId');
        $out      = [];
        foreach ($detail['Entries'] ?? [] as $e) {
            $eid = (int)$e['EntryId'];
            foreach ($e['JudgeCriterionScores'] ?? [] as $jid => $scores) {
                foreach ($scores as $cid => $score) {
                    $said = '';
                    foreach ($feedback[$eid][$jid] ?? [] as $f) {
                        // Results frozen before the id was kept have only the criterion's name.
                        if (isset($f['CriterionId']) ? (int)$f['CriterionId'] === (int)$cid : $f['CriterionName'] === (string)($names[$cid] ?? '')) {
                            $said = $f['Feedback'];
                            break;
                        }
                    }
                    $out[] = ['EntryId' => $eid, 'JudgeId' => (int)$jid, 'CriterionId' => (int)$cid, 'CriterionName' => (string)($names[$cid] ?? ''), 'Score' => $score, 'Feedback' => $said];
                }
            }
        }
        return Success($out);
    }

    // The full, UNREDACTED results bundle: the immutable snapshot of a closed competition, otherwise a
    // live computation. Callers must authorize the reader and redact before returning any of it.
    private function load_results_detail($competition_id)
    {
        $competition_id = (int)$competition_id;
        // Resolve the competition status + latest snapshot id in one indexed lookup.
        $this->db->Clear();
        $srow = $this->db->query(
            "SELECT c.status AS status, s.snapshot_id AS snapshot_id "
            . "FROM " . DB_PREFIX . "as_competition c "
            . "LEFT JOIN " . DB_PREFIX . "as_result_snapshot s ON s.competition_id = c.competition_id "
            . "WHERE c.competition_id = :cid ORDER BY s.snapshot_id DESC LIMIT 1",
            [':cid' => $competition_id]
        );
        $c_status = '';
        $snapshot_id = 0;
        if ($srow && $srow->next()) {
            $c_status    = strtolower((string)$srow->status);
            $snapshot_id = $srow->snapshot_id ? (int)$srow->snapshot_id : 0;
        }

        if ($c_status === 'closed' && $snapshot_id > 0) {
            // #17: SHORT-TTL cross-request cache of the immutable snapshot payload, keyed by the
            // snapshot_id — a natural, never-reused version stamp (a reopen->reclose writes a NEW
            // AUTO_INCREMENT snapshot_id, so the old key is orphaned; closed data is otherwise
            // immutable, so this layer can NEVER serve a stale bundle after a write). The cached
            // value is the viewer-INDEPENDENT master bundle; per-viewer redaction runs AFTER the read.
            $detail = $this->snapshot_cache_get($competition_id, $snapshot_id);
            if ($detail === false || !is_array($detail)) {
                $this->db->Clear();
                $prow = $this->db->query(
                    "SELECT payload_json FROM " . DB_PREFIX . "as_result_snapshot WHERE snapshot_id = :sid LIMIT 1",
                    [':sid' => $snapshot_id]
                );
                $detail = ($prow && $prow->next()) ? json_decode((string)$prow->payload_json, true) : null;
                if (is_array($detail)) {
                    $this->snapshot_cache_put($competition_id, $snapshot_id, $detail);
                }
            }
            if (is_array($detail)) {
                return $detail;
            }
            // Payload unreadable — fall through to a live recompute rather than failing.
        }

        return $this->compute_results_live($competition_id);
    }

    // #17: fetch a cached immutable snapshot bundle, or false on miss / no cache backend. Keyed by
    // (competition_id, snapshot_id); the snapshot_id is the immutable version stamp.
    private function snapshot_cache_get($competition_id, $snapshot_id)
    {
        if (!isset(Ork3::$Lib->ghettocache) || !isset(Ork3::$Lib->ghettocache->memcache)) {
            return false;
        }
        return Ork3::$Lib->ghettocache->get('ArtsSciences.snapshot', (int)$competition_id . '.' . (int)$snapshot_id, 60);
    }

    // #17: store an immutable snapshot bundle in the short-TTL cross-request cache.
    private function snapshot_cache_put($competition_id, $snapshot_id, $detail)
    {
        if (!isset(Ork3::$Lib->ghettocache) || !isset(Ork3::$Lib->ghettocache->memcache)) {
            return;
        }
        Ork3::$Lib->ghettocache->cache('ArtsSciences.snapshot', (int)$competition_id . '.' . (int)$snapshot_id, $detail);
    }

    // The ONE place results are redacted. $detail is a full bundle (or any subset with the same keys).
    //   officer : sees everything.
    //   judge   : own scores only, and none of the per-judge matrix under anonymous judging.
    //   member  : no per-judge scores.
    // Under anonymous judging, everyone but an officer sees entry numbers instead of people.
    // When entrants get feedback only, final scores go to nobody but officers and the judges who gave
    // them. The order and the winners stay: they are the results.
    private function redact_detail_for_viewer(&$detail, $ctx, $competition_id)
    {
        if (!empty($ctx['is_admin'])) {
            return;
        }
        if ($this->scores_hidden_from($ctx, $competition_id)) {
            $this->strip_scores($detail);
        }
        // What was suggested, how close it was and what the officer noted are for officers and judges.
        if (empty($ctx['is_judge']) || $this->entrant_fields((int)$ctx['mundane_id'], $competition_id, [])['entries']) {
            foreach (array_keys($detail['Awards'] ?? []) as $i) {
                unset($detail['Awards'][$i]['Suggested'], $detail['Awards'][$i]['Candidates'], $detail['Awards'][$i]['Decision']);
                $detail['Awards'][$i]['Warnings'] = [];
                foreach (array_keys($detail['Awards'][$i]['Winners'] ?? []) as $n) {
                    unset($detail['Awards'][$i]['Winners'][$n]['OutsideRules']);
                }
            }
        }
        foreach (array_keys($detail['Awards'] ?? []) as $i) {
            $detail['Awards'][$i]['Warnings'] = array_values(array_filter($detail['Awards'][$i]['Warnings'] ?? [], function ($w) {
                return empty($w['officers']);
            }));
        }
        $blind        = $this->entrant_names_hidden($competition_id);
        $own_judge_id = ($ctx['mundane_id'] > 0) ? $this->judge_id_for_mundane($ctx['mundane_id'], $competition_id) : 0;
        $own_only     = (!$this->competition_is_anonymous($competition_id) && $own_judge_id > 0) ? $own_judge_id : 0;

        // Make sure every list exists, so the loops below work on $detail itself. A by-reference
        // foreach over ($detail['X'] ?? []) walks a temporary copy and changes nothing.
        foreach (['Entries', 'Participants', 'Awards'] as $k) {
            if (!isset($detail[$k]) || !is_array($detail[$k])) {
                $detail[$k] = [];
            }
        }

        $number_by_entry = [];
        foreach ($detail['Entries'] as &$e) {
            $this->redact_entry($e, $blind, $own_only);
            $number_by_entry[(int)($e['EntryId'] ?? 0)] = $e['EntryNumber'] ?? '';
        }
        unset($e);

        if ($blind) {
            foreach ($detail['Participants'] as &$p) {
                $p['Persona']   = 'Artisan #' . ($p['ParticipantId'] ?? '');
                $p['MundaneId'] = null;
                $p['ParkId']    = null;
                $p['ParkName']  = null;
                $p['Guilds']    = ['O' => '', 'G' => '', 'D' => '', 'S' => ''];
            }
            unset($p);
            usort($detail['Participants'], function ($a, $b) {
                return ($a['ParticipantId'] ?? 0) <=> ($b['ParticipantId'] ?? 0);
            });
        }

        foreach ($detail['Awards'] as &$aw) {
            if (!isset($aw['Winners']) || !is_array($aw['Winners'])) {
                $aw['Winners'] = [];
            }
            foreach (['Winners', 'Suggested', 'Candidates'] as $list) {
                foreach (array_keys($aw[$list] ?? []) as $i) {
                    $w = &$aw[$list][$i];
                    unset($w['LadderCounts'], $w['Linked']);
                    if ($blind) {
                        $eid = (int)($w['EntryId'] ?? 0);
                        $w['Persona'] = (($w['Type'] ?? 'entry') === 'participant')
                            ? ('Artisan #' . ($w['ParticipantId'] ?? ''))
                            : $this->blind_entry_label($number_by_entry[$eid] ?? '', $eid);
                    }
                    // Per-participant awards nest full entry rows under the winner.
                    if (!empty($w['TopEntries']) && is_array($w['TopEntries'])) {
                        foreach ($w['TopEntries'] as &$te) {
                            $this->redact_entry($te, $blind, $own_only);
                        }
                        unset($te);
                    }
                    unset($w);
                }
            }
        }
        unset($aw);
    }

    private function scores_hidden_from($ctx, $competition_id)
    {
        $this->db->Clear();
        $rs = $this->db->query("SELECT share_with_entrants FROM " . DB_PREFIX . "as_competition WHERE competition_id = " . (int)$competition_id . " LIMIT 1");
        if (!$rs || !$rs->next() || (string)$rs->share_with_entrants !== 'feedback') {
            return false;
        }
        return empty($ctx['is_judge']) || $this->entrant_fields((int)$ctx['mundane_id'], $competition_id, [])['entries'];
    }

    private function strip_scores(&$detail)
    {
        // The rows arrive in entry order, so put them in the order of the results before the number
        // that says so is gone.
        usort($detail['Entries'], function ($a, $b) {
            return ($a['Rank'] ?? PHP_INT_MAX) <=> ($b['Rank'] ?? PHP_INT_MAX);
        });
        foreach ($detail['Entries'] as &$e) {
            $e['Aggregate'] = null;
        }
        unset($e);
        foreach ($detail['Awards'] as &$aw) {
            foreach (['Winners', 'Suggested', 'Candidates'] as $list) {
                foreach (array_keys($aw[$list] ?? []) as $n) {
                    $aw[$list][$n]['Aggregate'] = null;
                    foreach (array_keys($aw[$list][$n]['TopEntries'] ?? []) as $i) {
                        $aw[$list][$n]['TopEntries'][$i]['Aggregate'] = null;
                    }
                }
            }
        }
        unset($aw);
        $detail['ScoresHidden'] = true;
    }

    // Where each entry placed, worked out here so every page agrees and the order survives when the
    // scores are hidden. Equal scores share a place and the next one skips. Winners carry the place
    // they were given; results frozen before they did get one from the scores.
    private function add_places(&$detail)
    {
        $rank = $this->entry_ranks($detail['Entries'] ?? []);
        $by_division = [];
        foreach ($detail['Entries'] ?? [] as $e) {
            $by_division[(int)($e['DivisionId'] ?? 0)][] = $e;
        }
        unset($by_division[0]);
        $within = [];
        foreach ($by_division as $entries) {
            $within += $this->entry_ranks($entries);
        }
        $detail['Entries'] = array_map(function ($e) use ($rank, $within) {
            return $e + ['Rank' => $rank[(int)$e['EntryId']] ?? null, 'DivisionRank' => $within[(int)$e['EntryId']] ?? null];
        }, $detail['Entries'] ?? []);
        $detail['Awards'] = $detail['Awards'] ?? [];
        foreach ($detail['Awards'] as &$aw) {
            $aw['Winners'] = $aw['Winners'] ?? [];
            $place = 0;
            $prev  = null;
            foreach ($aw['Winners'] as $i => &$w) {
                if (isset($w['Place'])) {
                    continue;
                }
                $agg = isset($w['Aggregate']) ? (float)$w['Aggregate'] : null;
                $tie = $i > 0 && $agg !== null && $agg === $prev;
                if (!$tie) {
                    $place = $i + 1;
                }
                $w['Place'] = $place;
                $w['Tied']  = $tie;
                $prev = $agg;
            }
            unset($w);
        }
        unset($aw);
    }

    // entry_id => place, for the entries that were scored.
    private function entry_ranks($entries)
    {
        $agg = [];
        foreach ($entries as $e) {
            if (isset($e['Aggregate'])) {
                $agg[(int)$e['EntryId']] = round((float)$e['Aggregate'], 6);
            }
        }
        arsort($agg);
        $out  = [];
        $rank = 0;
        $n    = 0;
        $prev = null;
        foreach ($agg as $eid => $value) {
            $n++;
            if ($value !== $prev) {
                $rank = $n;
            }
            $out[$eid] = $rank;
            $prev = $value;
        }
        return $out;
    }

    private function blind_entry_label($entry_number, $entry_id)
    {
        return 'Entry #' . (($entry_number !== null && $entry_number !== '') ? $entry_number : (int)$entry_id);
    }

    // Redact one computed entry row. $own_only is the judge whose cells may stay (0 = none).
    private function redact_entry(&$e, $blind, $own_only)
    {
        if ($blind) {
            $e['Persona']      = $this->blind_entry_label($e['EntryNumber'] ?? '', $e['EntryId'] ?? 0);
            $e['MundaneId']    = null;
            $e['LadderCounts'] = [];
        }
        foreach (['JudgeScores', 'JudgeCriterionScores'] as $k) {
            $cells = $e[$k] ?? [];
            $e[$k] = ($own_only > 0 && isset($cells[$own_only])) ? [$own_only => $cells[$own_only]] : [];
        }
        unset($e['DivisionOver']);
        $e['DroppedJudgeIds'] = [];
        $e['PartialJudgeIds'] = array_values(array_intersect($e['PartialJudgeIds'] ?? [], [$own_only]));
        // Per-criterion scores are the entrant's to see (GetMyEntryResults), if the officer shares them.
        $e['CriterionAverages'] = [];
        $e['DocumentationAvg']  = null;
    }

    // #11/#17: the LIVE results computation for a draft/open/judging competition (also used to build
    // the frozen bundle at close). Returns the full unredacted detail, or null when the competition
    // does not exist. NO cross-request cache layer is added here on purpose:
    // invalidate_results_cache() runs BEFORE a write commits, so a cross-request stamp bumped at that
    // point could let a concurrent reader cache pre-write data under the post-write stamp.
    private function compute_results_live($competition_id)
    {
        // F46: the entry/criteria/ladder aggregation is shared with PreviewAward via
        // build_entry_results; this layers the per-award winner engine on top.
        $detail = $this->build_entry_results($competition_id);
        if (!is_array($detail)) {
            return null;
        }
        $entries  = $detail['Entries'];
        $criteria = $detail['Criteria'];

        $min_judges = (int)$detail['Competition']['MinJudges'];
        $decisions  = $this->award_decisions($competition_id);

        $award_results = [];
        foreach ($this->award_rows($competition_id) as $aw) {
            $s = $this->suggest_winners($aw, $entries, $criteria, $min_judges);
            $award_results[] = ['Award' => $aw] + $this->apply_decision($aw, $s, $decisions[$aw['AwardId']] ?? null, $detail);
        }
        $detail['Awards'] = $award_results;
        return $detail;
    }

    // F46: entry/criteria/ladder AGGREGATION shared by the results and PreviewAward, WITHOUT the
    // per-award winner-selection engine (so a live preview keystroke does not recompute every saved
    // award's winners). Private and unredacted: every public caller authorizes first and passes what
    // it returns through redact_detail_for_viewer.
    private function build_entry_results($competition_id)
    {
        $competition_id = (int)$competition_id;
        if (!valid_id($competition_id)) {
            return null;
        }
        // F14: per-request memo. Any write path clears it (invalidate_results_cache).
        if (isset($this->results_memo[$competition_id])) {
            return $this->results_memo[$competition_id];
        }
        $this->db->Clear();
        $this->Competition->clear();
        $this->Competition->competition_id = $competition_id;
        if (!$this->Competition->find()) {
            return null;
        }
        $comp = $this->competition_row();

        // #39: withdrawn/disqualified entries remain in the raw GetEntries listing (roster/management),
        // but are EXCLUDED here from aggregation/leaderboard/grid/award computation. Filtering them out
        // before entry_results is built keeps them from receiving aggregates or winning awards, and
        // (since suggest_winners only sees entry_results) removes them from award consideration too.
        $entries = array_values(array_filter($this->entry_rows($competition_id, false), function ($e) {
            return !in_array(strtolower((string)($e['Status'] ?? '')), self::EXCLUDED_ENTRY_STATUSES, true);
        }));
        $criteria     = $this->criteria_rows($competition_id);
        $participants = $this->participant_rows($competition_id, false, false); // never carries Notes
        $taxonomy     = $this->taxonomy_rows($competition_id);

        // Build taxonomy lookup
        $tax_by_id = [];
        foreach ($taxonomy as $t) {
            $tax_by_id[$t['TaxonomyId']] = $t;
        }
        $field_for_tax = function ($tid) use (&$tax_by_id, &$field_for_tax) {
            if (!isset($tax_by_id[$tid])) {
                return null;
            }
            $node = $tax_by_id[$tid];
            if ($node['Depth'] === 0) {
                return $node['TaxonomyId'];
            }
            if (!$node['ParentId']) {
                return $node['TaxonomyId'];
            }
            return $field_for_tax($node['ParentId']);
        };
        $category_for_tax = function ($tid) use (&$tax_by_id, &$category_for_tax) {
            if (!isset($tax_by_id[$tid])) {
                return null;
            }
            $node = $tax_by_id[$tid];
            if ($node['Depth'] === 1) {
                return $node['TaxonomyId'];
            }
            if ($node['Depth'] === 0) {
                return null;
            }
            return $category_for_tax($node['ParentId']);
        };

        // Pre-compute ladder award values for every participant in this competition.
        // Map: { mundane_id => { ladder_award_id => effective_count } }, where effective_count is
        // the artisan's RANK on that ladder (Master overrides to max_rank + 1) — see F20.
        $ladder_counts_by_mundane = $this->compute_ladder_counts_for_participants($participants, $this->ladder_cutoff($competition_id));
        $divisions = $this->division_rows($competition_id);
        $caps_of   = array_column($divisions, 'Caps', 'DivisionId');

        // Pull all scores
        $this->db->Clear();
        $rs = $this->db->query("
			SELECT s.entry_id, s.judge_id, s.criterion_id, s.score
			FROM " . DB_PREFIX . "as_score s
			INNER JOIN " . DB_PREFIX . "as_entry e ON e.entry_id = s.entry_id
			WHERE e.competition_id = $competition_id
		");
        $scores_by_entry = [];
        while ($rs && $rs->next()) {
            $scores_by_entry[(int)$rs->entry_id][] = [
                'judge_id'     => (int)$rs->judge_id,
                'criterion_id' => (int)$rs->criterion_id,
                'score'        => (float)$rs->score,
            ];
        }

        // A criterion with a weight of 0 is scored for the entrant's benefit and never counts. If none
        // has a weight, they all count the same.
        $crit_weights = [];
        foreach ($criteria as $c) {
            $crit_weights[$c['CriterionId']] = max(0.0, (float)$c['Weight']);
        }
        if (array_sum($crit_weights) <= 0) {
            $crit_weights = array_fill_keys(array_keys($crit_weights), 1.0);
        }
        $needed = array_filter($crit_weights);
        $method = $comp['AggregationMethod'];
        $criteria_total = count($needed);

        $entry_results = [];
        foreach ($entries as $e) {
            $rows = $scores_by_entry[$e['EntryId']] ?? [];
            $by_judge = [];
            foreach ($rows as $r) {
                $by_judge[$r['judge_id']][$r['criterion_id']] = $r['score'];
            }
            // Each judge's total is the weighted average of their scores. Only a finished ballot
            // counts: one high score out of five criteria is not a judge's opinion of the entry, and
            // would lift it above entries that were scored in full.
            $judge_totals = [];
            $partial      = [];
            foreach ($by_judge as $jid => $crits) {
                $sum = 0.0;
                $wsum = 0.0;
                foreach (array_intersect_key($crits, $needed) as $cid => $sc) {
                    $sum  += $needed[$cid] * $sc;
                    $wsum += $needed[$cid];
                }
                $judge_totals[$jid] = $wsum > 0 ? $sum / $wsum : 0.0;
                if (array_diff_key($needed, $crits)) {
                    $partial[] = (int)$jid;
                }
            }
            $finished = array_diff_key($judge_totals, array_flip($partial));
            $jcount   = count($finished);
            [$agg_value, $dropped_judge_ids] = $this->combine_scores($finished, $method);
            $effective_count    = $jcount - count($dropped_judge_ids);
            $incomplete_ballots = count($partial);

            $doc_total = 0.0;
            $doc_count = 0;
            foreach ($criteria as $c) {
                if (stripos($c['Name'], 'documentation') === false) {
                    continue;
                }
                foreach (array_intersect_key($by_judge, $finished) as $crits) {
                    if (isset($crits[$c['CriterionId']])) {
                        $doc_total += $crits[$c['CriterionId']];
                        $doc_count++;
                    }
                }
            }

            // The score for each criterion, from the same judges the final score came from: their
            // median when the competition uses the median, else their average. So with an average
            // the criteria add up to the final score.
            $counted   = array_diff_key($finished, array_flip($dropped_judge_ids));
            $crit_avgs = [];
            foreach ($criteria as $c) {
                $list = array_filter(array_column(array_intersect_key($by_judge, $counted), $c['CriterionId']), 'is_numeric');
                if ($list) {
                    $crit_avgs[$c['CriterionId']] = $this->combine_scores($list, $method === 'median' ? 'median' : 'average')[0];
                }
            }
            $field_id = $field_for_tax($e['TaxonomyId']);
            $ladder_id = $field_id && isset($tax_by_id[$field_id]) ? ($tax_by_id[$field_id]['LadderAwardId'] ?? null) : null;
            $master_id = $field_id && isset($tax_by_id[$field_id]) ? ($tax_by_id[$field_id]['MasterAwardId'] ?? null) : null;
            $mid = (int)($e['MundaneId'] ?? 0);

            // Grid (spreadsheet) view: expose the per-judge matrix already computed above so the
            // Results tab can render entries x judges without a second endpoint. Keyed by judge_id
            // only; identity labels are joined client-side against the anonymity-redacted GetJudges
            // output, keeping the model the single place blind-judging is enforced.
            $judge_scores = [];
            foreach ($judge_totals as $jid => $total) {
                $judge_scores[$jid] = round($total, 2);
            }
            $judge_criterion_scores = [];
            foreach ($by_judge as $jid => $crits) {
                $cell = [];
                foreach ($crits as $cid => $sc) {
                    $cell[$cid] = (float)$sc;
                }
                $judge_criterion_scores[$jid] = $cell;
            }
            $entry_results[$e['EntryId']] = [
                'EntryId'             => $e['EntryId'],
                'EntryNumber'         => $e['EntryNumber'] ?? '',
                'ParticipantId'       => $e['ParticipantId'],
                'MundaneId'           => $mid,
                'Persona'             => $e['Persona'],
                'DivisionId'          => $e['DivisionId'],
                'DivisionName'        => $e['DivisionName'],
                'DivisionOver'        => $this->over_caps($ladder_counts_by_mundane[$mid] ?? [], $caps_of[$e['DivisionId']] ?? []),
                'TaxonomyId'          => $e['TaxonomyId'],
                'TaxonomyName'        => $e['TaxonomyName'],
                'FieldId'             => $field_id,
                'FieldLadderAwardId'  => $ladder_id ? (int)$ladder_id : null,
                'FieldMasterAwardId'  => $master_id ? (int)$master_id : null,
                'LadderCounts'        => $mid && isset($ladder_counts_by_mundane[$mid]) ? $ladder_counts_by_mundane[$mid] : [],
                'CategoryId'          => $category_for_tax($e['TaxonomyId']),
                'Title'               => $e['Title'],
                'JudgeCount'          => $jcount,
                'EffectiveCount'      => $effective_count,
                'CriteriaTotal'       => $criteria_total,
                'IncompleteBallots'   => $incomplete_ballots,
                'Aggregate'           => $agg_value,
                'DocumentationAvg'    => $doc_count ? $doc_total / $doc_count : null,
                'DocumentationLength' => mb_strlen(trim((string)($e['Documentation'] ?? '')), 'UTF-8'),
                'Status'              => $e['Status'],
                'CriterionAverages'   => $crit_avgs,
                'JudgeScores'         => $judge_scores,
                'JudgeCriterionScores' => $judge_criterion_scores,
                'DroppedJudgeIds'     => $dropped_judge_ids,
                'PartialJudgeIds'     => $partial,
            ];
        }

        $bundle = [
            'Competition'  => $comp,
            'Criteria'     => $criteria,
            'Entries'      => array_values($entry_results),
            'Participants' => $participants,
            'Taxonomy'     => $taxonomy,
            'Divisions'    => $divisions,
        ];
        $this->results_memo[$competition_id] = $bundle;
        return $bundle;
    }

    // One score out of several judges' (judge_id => score), and which judges were dropped to get it.
    // Rounded, so entries that scored the same are equal and not a hair apart.
    private function combine_scores($by_judge, $method)
    {
        $n = count($by_judge);
        if (!$n) {
            return [null, []];
        }
        asort($by_judge);
        $dropped = [];
        if ($method === 'median') {
            $values = array_values($by_judge);
            $mid    = intdiv($n, 2);
            return [round($n % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2, 6), []];
        }
        // Dropping both ends takes three judges; with fewer there would be nothing left.
        if (($method === 'drop_low' && $n > 1) || ($method === 'drop_both' && $n > 2)) {
            $dropped[] = array_key_first($by_judge);
        }
        if (($method === 'drop_high' && $n > 1) || ($method === 'drop_both' && $n > 2)) {
            $dropped[] = array_key_last($by_judge);
        }
        $kept = array_diff_key($by_judge, array_flip($dropped));
        return [round(array_sum($kept) / ($method === 'sum' ? 1 : count($kept)), 6), $dropped];
    }

    // F14: drop the per-request results cache for a competition. Called from every write path so a
    // Save*/Delete*/preset-load in the same request can never be followed by a stale cached bundle.
    private function invalidate_results_cache($competition_id)
    {
        unset($this->results_memo[(int)$competition_id]);
    }

    // ------------------------------------------------------------------
    // Rule-based award evaluator.
    // Awards now have an optional `rules` JSON column describing a 5-stage
    // formula (eligibility → ranking → diversity → tiebreakers → winners).
    // Legacy enum-typed awards are converted on the fly via legacy_preset_to_rules().
    // ------------------------------------------------------------------

    // Who an award's own rules point to. This only ever suggests: an officer confirms or changes it
    // (ConfirmAward) before anything is published.
    //   Ranked      every contender in order, each with a Place; contenders the scores and the
    //               tiebreakers leave level share one.
    //   Suggested   the ones the award would go to, flattened.
    //   NeedsChoice the rules cannot settle it, so the suggestion cannot be confirmed as it stands.
    //   Basis       a fingerprint of the suggestion, to notice when it has changed.
    private function suggest_winners($award, $entry_results, $criteria, $min_judges = 1)
    {
        $warnings   = [];
        $rules      = $this->extract_rules($award);
        $candidates = $this->apply_eligibility(array_values($entry_results), $rules['eligibility'] ?? []);

        // Entries too few judges have finished are left out, and the officer is told.
        $enough = array_values(array_filter($candidates, function ($e) use ($min_judges) {
            return ($e['Aggregate'] ?? null) === null || $e['JudgeCount'] >= $min_judges;
        }));
        if ($below = count($candidates) - count($enough)) {
            $warnings[] = [
                'kind'    => 'insufficient_judges',
                'message' => ($below === 1 ? '1 entry was scored' : "$below entries were scored") . " by fewer than $min_judges judges and left out.",
            ];
        }

        // F24: criterion_only awards resolve their criterion by id, then by name.
        $ranking = $rules['ranking'] ?? ['mode' => 'single_best'];
        if (($ranking['mode'] ?? '') === 'criterion_only' && $this->resolve_criterion_id($ranking['criterion_id'] ?? null, $criteria) <= 0) {
            $warnings[] = [
                'kind'    => 'unresolved_criterion',
                'message' => 'The criterion this award is ranked on no longer exists. Edit the award, or choose the winner yourself.',
            ];
        }

        $ranked = $this->apply_ranking($enough, $ranking, $criteria, $rules['diversity'] ?? []);
        $ranked = $this->assign_tiebreak_keys($ranked, $award);
        $ranked = $this->apply_tiebreakers($ranked, $rules['tiebreakers'] ?? []);
        $cfg    = $rules['winners'] ?? ['mode' => 'single'];
        $n      = $this->winner_count($ranked, $cfg);
        $needs_choice = false;

        // The cut may fall between contenders who are level. Never pick one by accident of order.
        $level = 0;
        if ($n > 0) {
            $last  = $ranked[$n - 1]['Place'];
            $level = count(array_filter($ranked, function ($c) use ($last) {
                return $c['Place'] === $last;
            }));
            $through = $last - 1 + $level;
            if ($through > $n) {
                $n = $through;
                if (empty($rules['allow_co_winners'])) {
                    $needs_choice = true;
                    $warnings[] = [
                        'kind'    => 'unresolved_tie',
                        'message' => "$level are tied for " . $this->ordinal_label($last) . ' and nothing in the rules separates them. Choose one, or give it to them jointly.',
                    ];
                }
            }
        }
        if ($n > 0 && $this->draw_decided($ranked, $n, $rules['tiebreakers'] ?? [])) {
            $warnings[] = ['kind' => 'random_draw', 'message' => 'A random draw separated tied scores.'];
        }

        $suggested = array_map([$this, 'flatten_contender'], array_slice($ranked, 0, $n));

        // Limits can only be checked against an ORK record, and an officer may have placed an entry in
        // a division its maker is past. These name people, so they are for officers (redact_detail_for_viewer).
        $limited = in_array('ladder_caps', array_column($rules['eligibility'] ?? [], 'kind'), true);
        $by_division = in_array('division', array_column($rules['eligibility'] ?? [], 'kind'), true);
        $told = [];
        foreach (array_slice($ranked, 0, $n) as $c) {
            $e = $c['Entries'][0];
            if ($limited && !$e['MundaneId']) {
                $told[] = ['kind' => 'unknown_ladder', 'officers' => true, 'message' => $e['Persona'] . ' has no linked ORK account, so their ladder ranks could not be checked.'];
            } elseif ($by_division && ($e['DivisionOver'] ?? '') !== '') {
                $told[] = ['kind' => 'past_division', 'officers' => true, 'message' => $e['Persona'] . ' is past the limit for ' . $e['DivisionName'] . ' (' . $e['DivisionOver'] . ').'];
            }
        }
        $warnings = array_merge($warnings, array_values(array_unique($told, SORT_REGULAR)));
        return [
            'Ranked'      => $ranked,
            'Suggested'   => $suggested,
            'Single'      => ($cfg['mode'] ?? 'single') === 'single',
            'Warnings'    => $warnings,
            'NeedsChoice' => $needs_choice,
            'Basis'       => $this->fingerprint([$needs_choice, $suggested]),
        ];
    }

    private function winner_count($ranked, $cfg)
    {
        switch ($cfg['mode'] ?? 'single') {
            case 'top_n':
                return min(count($ranked), max(1, (int)($cfg['n'] ?? 3)));
            case 'above_threshold':
                $reach = round((float)($cfg['threshold'] ?? 0), 6);
                return count(array_filter($ranked, function ($c) use ($reach) {
                    return $c['Score'] >= $reach;
                }));
            default:
                return min(count($ranked), 1);
        }
    }

    // Whether the order of anyone in the first $n came down to the random draw.
    private function draw_decided($ranked, $n, $tiebreakers)
    {
        $before = [];
        foreach ($tiebreakers as $tb) {
            if (($tb['kind'] ?? '') === 'random') {
                for ($i = 0; $i < min($n, count($ranked) - 1); $i++) {
                    if ($this->compare_contenders($ranked[$i], $ranked[$i + 1], $before) === 0) {
                        return true;
                    }
                }
                return false;
            }
            $before[] = $tb;
        }
        return false;
    }

    // Who, in what place and on what score, for each list of flattened contenders in $parts.
    private function fingerprint($parts)
    {
        return hash('sha256', json_encode(array_map(function ($part) {
            return !is_array($part) ? $part : array_map(function ($w) {
                return [$w['Key'], (int)($w['Place'] ?? 0), isset($w['Aggregate']) ? sprintf('%.6f', $w['Aggregate']) : null];
            }, $part);
        }, $parts)));
    }

    // ------------------------------------------------------------------
    // The person in the loop: officers confirm, change or withhold each award.
    // ------------------------------------------------------------------

    // award_id => the stored decision.
    private function award_decisions($competition_id)
    {
        $this->db->Clear();
        $rs = $this->db->query(
            "SELECT d.*, m.persona FROM " . DB_PREFIX . "as_award_decision d "
            . "LEFT JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = d.decided_by WHERE d.competition_id = " . (int)$competition_id
        );
        $out = [];
        while ($rs && $rs->next()) {
            $out[(int)$rs->award_id] = [
                'Winners' => json_decode((string)$rs->winners, true) ?: [],
                'Note'    => (string)$rs->note,
                'Basis'   => (string)$rs->basis,
                'By'      => (string)$rs->persona,
                'At'      => (string)$rs->decided_at,
            ];
        }
        return $out;
    }

    // Lay a stored decision over the suggestion. Winners is what the award stands at: the confirmed
    // winners, or the suggestion while nobody has confirmed any. Decision.Status is
    //   open       nobody has looked at it yet
    //   stale      somebody did, and the suggestion or a chosen winner's score has changed since
    //   confirmed  ready to publish
    private function apply_decision($award, $s, $stored, $detail)
    {
        $winners = $s['Suggested'];
        $status  = 'open';
        if ($stored) {
            $winners = $this->chosen_winners($award, $s, $stored['Winners'], $detail);
            $status  = $winners !== null && $stored['Basis'] === $this->fingerprint([$s['Basis'], $winners]) ? 'confirmed' : 'stale';
            if ($status === 'stale') {
                $previous = $winners ?? [];
                $winners  = $s['Suggested'];
            }
        }
        $slots = function ($list) {
            return array_map(function ($w) {
                return ['Key' => $w['Key'], 'Place' => $w['Place']];
            }, $list);
        };
        return [
            'Winners'    => $winners,
            'Suggested'  => $s['Suggested'],
            // Enough to see how close it was; an officer can still pick anyone else.
            'Candidates' => array_map([$this, 'flatten_contender'], array_slice($s['Ranked'], 0, max(20, count($s['Suggested']) + 3))),
            'Decision'   => [
                'Status'      => $status,
                'NeedsChoice' => $s['NeedsChoice'],
                'Single'      => $s['Single'],
                'Basis'       => $s['Basis'],
                'Suggested'   => $slots($s['Suggested']),
                'Previous'    => $slots($previous ?? []),
                'Changed'     => $status === 'confirmed' && $slots($winners) != $slots($s['Suggested']),
                'Note'        => $stored['Note'] ?? '',
                'By'          => $stored['By'] ?? '',
                'At'          => $stored['At'] ?? '',
            ],
            'Warnings'   => $s['Warnings'],
        ];
    }

    // The contenders behind a list of {Key, Place}, flattened in order, or null when one of them is no
    // longer in the competition. Anyone still in it can be chosen, whatever the award's rules say.
    private function chosen_winners($award, $s, $picks, $detail)
    {
        $known = [];
        foreach ($s['Ranked'] as $c) {
            $known[$this->contender_key($c)] = $c;
        }
        $rules = $this->extract_rules($award);
        $loose = [];
        foreach ($this->apply_ranking($detail['Entries'], $rules['ranking'] ?? [], $detail['Criteria']) as $c) {
            $loose[$this->contender_key($c)] = $c;
        }
        // Then those with nothing to be ranked on.
        if ($this->ranks_artisans($rules)) {
            $by_artisan = [];
            foreach ($detail['Entries'] as $e) {
                $by_artisan[$e['ParticipantId']][] = $e;
            }
            foreach ($by_artisan as $pid => $items) {
                $loose += ["p$pid" => ['Type' => 'participant', 'Score' => null, 'Participant' => ['ParticipantId' => $pid, 'Persona' => $items[0]['Persona']], 'Entries' => $items]];
            }
        } else {
            foreach ($detail['Entries'] as $e) {
                $loose += ['e' . $e['EntryId'] => ['Type' => 'entry', 'Score' => null, 'Entry' => $e, 'Entries' => [$e]]];
            }
        }
        $out = [];
        foreach ($picks as $p) {
            $c = $known[$p['Key']] ?? $loose[$p['Key']] ?? null;
            if (!$c) {
                return null;
            }
            $w = $this->flatten_contender(['Place' => (int)$p['Place']] + $c);
            if (!isset($known[$p['Key']])) {
                $w['OutsideRules'] = true;
            }
            $out[] = $w;
        }
        foreach ($out as &$w) {
            $w['Tied'] = count(array_keys(array_column($out, 'Place'), $w['Place'])) > 1;
        }
        unset($w);
        return $out;
    }

    // Confirm who wins an award: {AwardId, Winners: [{Key, Place}], Note, Basis}. An empty list is "no
    // winner". Basis is the one the officer was looking at; if the scores have moved since, they are
    // asked to look again instead of confirming something they have not seen.
    public function ConfirmAward($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $award_id       = (int)($request['AwardId'] ?? 0);
        if (!$this->check_auth($request['Token'] ?? '', $competition_id)) {
            return NoAuthorization();
        }
        $detail = $this->build_entry_results($competition_id);
        $award  = array_column($this->award_rows($competition_id), null, 'AwardId')[$award_id] ?? null;
        if (!is_array($detail) || !$award) {
            return InvalidParameter('Award not found');
        }
        if ($detail['Competition']['Status'] === 'closed') {
            return InvalidParameter('The results are published. Reopen judging to change a winner.');
        }
        $s = $this->suggest_winners($award, $detail['Entries'], $detail['Criteria'], $detail['Competition']['MinJudges']);
        if (($request['Basis'] ?? '') !== $s['Basis']) {
            return InvalidParameter('The scores have changed since this page was loaded. Check the new suggestion and confirm again.');
        }

        $in = $request['Winners'] ?? [];
        $in = is_array($in) ? $in : json_decode((string)$in, true);
        if (!is_array($in)) {
            return InvalidParameter('Choose the winners again.');
        }
        $picks = [];
        foreach (array_values($in) as $i => $p) {
            $key = (string)($p['Key'] ?? '');
            if (isset($picks[$key])) {
                return InvalidParameter('The same winner was chosen twice.');
            }
            $picks[$key] = ['Key' => $key, 'Place' => max(1, (int)($p['Place'] ?? $i + 1))];
        }
        // Whatever numbers were typed, places read 1, 2, 3 with ties sharing one: 1, 1, 3.
        $picks = array_values($picks);
        usort($picks, function ($a, $b) {
            return $a['Place'] <=> $b['Place'];
        });
        $typed = array_column($picks, 'Place');
        foreach ($picks as $i => &$p) {
            $p['Place'] = array_search($typed[$i], $typed, true) + 1;
        }
        unset($p);
        $winners = $this->chosen_winners($award, $s, $picks, $detail);
        if ($winners === null) {
            return InvalidParameter('One of those is no longer in the competition. Reload and choose again.');
        }

        $this->db->Clear();
        $this->db->query(
            "REPLACE INTO " . DB_PREFIX . "as_award_decision (award_id, competition_id, winners, note, basis, decided_by, decided_at) "
            . "VALUES (:aid, :cid, :winners, :note, :basis, :by, :at)",
            [
                ':aid'     => $award_id,
                ':cid'     => $competition_id,
                ':winners' => json_encode($picks),
                ':note'    => mb_substr(trim((string)($request['Note'] ?? '')), 0, 500, 'UTF-8'),
                ':basis'   => $this->fingerprint([$s['Basis'], $winners]),
                ':by'      => (int)Ork3::$Lib->authorization->IsAuthorized($request['Token']),
                ':at'      => date('Y-m-d H:i:s'),
            ]
        );
        if (($this->award_decisions($competition_id)[$award_id]['Winners'] ?? null) != $picks) {
            return ProcessingError('The decision was not saved. Try again.');
        }
        return Success($award_id);
    }

    // Take a decision back: the award shows its suggestion again and waits to be confirmed.
    public function UnconfirmAward($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!$this->check_auth($request['Token'] ?? '', $competition_id)) {
            return NoAuthorization();
        }
        $this->db->Clear();
        $rs = $this->db->query("SELECT status FROM " . DB_PREFIX . "as_competition WHERE competition_id = $competition_id");
        if (!$rs || !$rs->next() || $rs->status === 'closed') {
            return InvalidParameter('The results are published. Reopen judging to change a winner.');
        }
        $this->db->Clear();
        $this->db->query("DELETE FROM " . DB_PREFIX . "as_award_decision WHERE award_id = " . (int)($request['AwardId'] ?? 0) . " AND competition_id = $competition_id");
        return Success();
    }

    // What an officer should know about the scores before publishing them: [{Level, Message}], where
    // 'warn' may change who wins. Names judges, so it is for officers only.
    private function review_checks($detail)
    {
        $out    = [];
        $list   = function ($entries) {
            $names = array_map(function ($e) {
                return ($e['EntryNumber'] !== '' ? '#' . $e['EntryNumber'] . ' ' : '') . $e['Title'];
            }, array_slice($entries, 0, 4));
            return implode(', ', $names) . (count($entries) > 4 ? ' and ' . (count($entries) - 4) . ' more' : '');
        };
        $these = function ($n, $one, $many) {
            return $n === 1 ? "1 $one" : "$n $many";
        };
        $judge  = $this->judge_names((int)$detail['Competition']['CompetitionId']);
        $absent = $unscored = $few = $scored = [];
        $min    = (int)$detail['Competition']['MinJudges'];
        foreach ($detail['Entries'] as $e) {
            if ($e['JudgeCount'] > 0) {
                $scored[] = $e;
                if ($e['JudgeCount'] < $min) {
                    $few[] = $e;
                }
            } elseif ($e['Status'] === 'registered' && !$e['JudgeCriterionScores']) {
                $absent[] = $e;
            } else {
                $unscored[] = $e;
            }
        }
        if ($unscored) {
            $out[] = ['Level' => 'warn', 'Message' => $these(count($unscored), 'entry has', 'entries have') . ' no finished ballot, so no final score: ' . $list($unscored) . '.'];
        }
        if ($absent) {
            $out[] = ['Level' => 'info', 'Message' => $these(count($absent), 'entry was', 'entries were') . ' never checked in: ' . $list($absent) . '.'];
        }
        if (!empty($detail['Divisions'])) {
            $caps  = array_column($detail['Divisions'], 'Caps', 'DivisionId');
            $loose = array_values(array_filter($detail['Entries'], function ($e) {
                return !$e['DivisionId'];
            }));
            if ($loose) {
                $out[] = ['Level' => 'warn', 'Message' => $these(count($loose), 'entry is', 'entries are') . ' in no division, so no division’s award can go to ' . (count($loose) === 1 ? 'it' : 'them') . ': ' . $list($loose) . '.'];
            }
            $past = $unknown = [];
            foreach ($detail['Entries'] as $e) {
                if ($e['DivisionOver'] !== '') {
                    $past[$e['Persona'] . ' is past the limit for ' . $e['DivisionName'] . ' (' . $e['DivisionOver'] . '), entered with '][] = $e;
                } elseif (!empty($caps[$e['DivisionId']]) && !$e['MundaneId']) {
                    $unknown[$e['Persona']] = true;
                }
            }
            foreach ($past as $what => $entries) {
                $out[] = ['Level' => 'warn', 'Message' => $what . $list($entries) . '.'];
            }
            if ($unknown) {
                $out[] = ['Level' => 'info', 'Message' => 'No linked ORK account, so the division’s ladder limits could not be checked: ' . implode(', ', array_keys($unknown)) . '.'];
            }
        }
        $unfinished = [];
        foreach ($detail['Entries'] as $e) {
            foreach ($e['PartialJudgeIds'] as $jid) {
                $unfinished[$jid][] = $e;
            }
        }
        foreach ($unfinished as $jid => $entries) {
            $out[] = ['Level' => 'warn', 'Message' => ($judge[$jid] ?? 'A judge') . ' has not scored every criterion for ' . $list($entries) . '. Unfinished ballots do not count.'];
        }
        if ($few) {
            $out[] = ['Level' => 'warn', 'Message' => $these(count($few), 'entry has', 'entries have') . " fewer than $min judges and cannot be suggested for an award: " . $list($few) . '.'];
        }
        $counts = array_column($scored, 'JudgeCount');
        if ($counts && min($counts) !== max($counts)) {
            $out[] = $detail['Competition']['AggregationMethod'] === 'sum'
                ? ['Level' => 'warn', 'Message' => 'Entries had from ' . min($counts) . ' to ' . max($counts) . ' judges, and this competition adds the scores up, so entries with more judges score higher. Use the average instead.']
                : ['Level' => 'info', 'Message' => 'Entries had from ' . min($counts) . ' to ' . max($counts) . ' judges. One judge’s opinion weighs more where there are fewer.'];
        }

        // How each judge compares with the others on the very same entries.
        $diffs = [];
        foreach ($scored as $e) {
            $totals = array_diff_key($e['JudgeScores'], array_flip($e['PartialJudgeIds']));
            foreach ($totals as $jid => $t) {
                if (count($totals) > 1) {
                    $diffs[$jid][] = $t - (array_sum($totals) - $t) / (count($totals) - 1);
                }
            }
        }
        $range = (float)$detail['Competition']['ScoringMax'] - (float)$detail['Competition']['ScoringMin'];
        foreach ($diffs as $jid => $d) {
            $off = array_sum($d) / count($d);
            if (count($d) >= 3 && abs($off) >= 0.15 * $range) {
                $out[] = ['Level' => 'info', 'Message' => ($judge[$jid] ?? 'A judge') . ' scored ' . number_format(abs($off), 1) . ($off > 0 ? ' higher' : ' lower') . ' than the other judges on the same ' . count($d) . ' entries.'];
            }
        }
        // Panels with no judge in common: nothing shows whether one was simply stricter.
        $panels = [];
        foreach ($scored as $e) {
            $panel = array_diff(array_keys($e['JudgeScores']), $e['PartialJudgeIds']);
            foreach ($panels as $i => $other) {
                if (array_intersect($panel, $other)) {
                    $panel = array_unique(array_merge($panel, $other));
                    unset($panels[$i]);
                }
            }
            $panels[] = $panel;
        }
        if (count($panels) > 1) {
            $out[] = ['Level' => 'info', 'Message' => 'The entries were scored by ' . count($panels) . ' separate groups of judges with nobody in common. An award across all of them also compares how strict each group was.'];
        }
        return $out;
    }

    private function judge_names($competition_id)
    {
        $this->db->Clear();
        $rs  = $this->db->query("SELECT j.judge_id, COALESCE(NULLIF(j.persona, ''), m.persona) AS name FROM " . DB_PREFIX . "as_judge j LEFT JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = j.mundane_id WHERE j.competition_id = " . (int)$competition_id);
        $out = [];
        while ($rs && $rs->next()) {
            $out[(int)$rs->judge_id] = (string)$rs->name;
        }
        return $out;
    }

    // F29: precompute a deterministic per-contender key so the 'random' tiebreaker is a transitive,
    // refresh-stable comparator (NEVER rand() inside a usort callback). Seeded from the award id
    // so the shuffle is stable across recomputes yet still effectively random across the tied
    // cohort. award_id is a global PK, so it uniquely encodes the competition + award.
    private function assign_tiebreak_keys($contenders, $award)
    {
        $seed = 'as-tiebreak|' . (int)($award['AwardId'] ?? 0);
        foreach ($contenders as &$c) {
            $c['RandKey'] = hash('sha256', $seed . '|' . $this->contender_key($c));
        }
        unset($c);
        return $contenders;
    }

    // 'e12' for an entry, 'p5' for a participant.
    private function contender_key($c)
    {
        return $c['Type'] === 'participant' ? 'p' . (int)$c['Participant']['ParticipantId'] : 'e' . (int)$c['Entry']['EntryId'];
    }

    // Whether an award goes to an artisan for several entries rather than to one entry.
    private function ranks_artisans($rules)
    {
        return in_array($rules['ranking']['mode'] ?? '', ['top_n_per_participant', 'all_per_participant'], true);
    }

    private function extract_rules($award)
    {
        if (!empty($award['Rules'])) {
            $r = is_array($award['Rules']) ? $award['Rules'] : json_decode((string)$award['Rules'], true);
            if (is_array($r)) {
                return $r;
            }
        }
        return $this->legacy_preset_to_rules($award);
    }

    private function legacy_preset_to_rules($award)
    {
        $preset = $award['AwardType'] ?? 'best_in_show';
        $r = ['preset' => $preset, 'eligibility' => [], 'ranking' => ['mode' => 'single_best'], 'tiebreakers' => [], 'winners' => ['mode' => 'single']];
        switch ($preset) {
            case 'best_in_show':       break;
            case 'best_novice':        $r['eligibility'][] = ['kind' => 'ladder_caps', 'caps' => self::NOVICE_CAPS];
                break;
            case 'best_documentation': $r['ranking'] = ['mode' => 'criterion_only', 'criterion_id' => 'documentation'];
                break;
            case 'best_in_field':      $r['eligibility'][] = ['kind' => 'field',    'field_taxonomy_id'    => (int)($award['FieldTaxonomyId'] ?? 0)];
                break;
            case 'best_in_category':   $r['eligibility'][] = ['kind' => 'category', 'category_taxonomy_id' => (int)($award['FieldTaxonomyId'] ?? 0)];
                break;
            case 'best_x_of_y':
                $r['ranking'] = ['mode' => 'top_n_per_participant', 'n' => max(1, (int)($award['TopN'] ?? 5))];
                $div = [];
                if (!empty($award['MinDistinctFields'])) {
                    $div['min_fields']     = (int)$award['MinDistinctFields'];
                }
                if (!empty($award['MinDistinctCategories'])) {
                    $div['min_categories'] = (int)$award['MinDistinctCategories'];
                }
                if ($div) {
                    $r['diversity'] = $div;
                }
                break;
        }
        return $r;
    }

    // --- Stage 1: Eligibility filters ---------------------------------

    private function apply_eligibility($entries, $rules)
    {
        return array_values(array_filter($entries, function ($e) use ($rules) {
            foreach ($rules as $rule) {
                if (!$this->matches_eligibility($e, $rule)) {
                    return false;
                }
            }
            return true;
        }));
    }

    private function matches_eligibility($entry, $rule)
    {
        switch ($rule['kind'] ?? '') {
            // A rule with no field or category chosen matches nothing (0 used to match unassigned entries).
            case 'field':                 return valid_id($rule['field_taxonomy_id'] ?? null) && (int)$entry['FieldId'] === (int)$rule['field_taxonomy_id'];
            case 'category':              return valid_id($rule['category_taxonomy_id'] ?? null) && (int)($entry['CategoryId'] ?? 0) === (int)$rule['category_taxonomy_id'];
            case 'taxonomy':              return ((int)$entry['TaxonomyId']) === (int)($rule['taxonomy_id']           ?? 0);
            case 'division':              return valid_id($rule['division_id'] ?? null) && (int)($entry['DivisionId'] ?? 0) === (int)$rule['division_id'];
                // The limits hold for the artisan, whatever ladder this entry belongs to.
            case 'ladder_caps':           return $this->over_caps($entry['LadderCounts'] ?? [], $rule['caps'] ?? []) === '';
            case 'documentation_required': return ((int)($entry['DocumentationLength'] ?? 0)) > 0;
            case 'min_judges':             return ((int)($entry['JudgeCount'] ?? 0)) >= (int)($rule['value'] ?? 1);
            case 'min_criterion':
                $cid = (int)($rule['criterion_id'] ?? 0);
                $thr = (float)($rule['threshold']  ?? 0);
                return isset($entry['CriterionAverages'][$cid]) && (float)$entry['CriterionAverages'][$cid] >= $thr;
            case 'has_score':              return $entry['Aggregate'] !== null;
            case 'max_ladder_count':
                // Entry is ineligible if its field's ladder count for this participant exceeds the threshold.
                // Rule format: ['kind' => 'max_ladder_count', 'threshold' => 5].
                // If the entry's field is not ladder-linked (custom field), the rule passes through.
                $ladder_id = (int)($entry['FieldLadderAwardId'] ?? 0);
                if (!$ladder_id) {
                    return true;
                }
                $threshold = (int)($rule['threshold'] ?? 5);
                $count = (int)(($entry['LadderCounts'] ?? [])[$ladder_id] ?? 0);
                return $count <= $threshold;
            default:                       return true;
        }
    }

    // Returns: { mundane_id => { ladder_award_id => effective_count } } for every A&S system field.
    // F20: the effective count is the artisan's RANK on that ladder (capped at the ladder max),
    // NOT one-per-award-row — matching annotate_guild_ladders and the rec pills. Holding the
    // Master peerage overrides to max_rank + 1 so any "at most N" gate (N <= max_rank) excludes a
    // Master. F22/F49/F53: reads the cohort's history via the shared canonical ka.award_id pass.
    private function compute_ladder_counts_for_participants($participants, $before)
    {
        $out = [];
        $mids = [];
        foreach ($participants as $p) {
            $mid = (int)($p['MundaneId'] ?? 0);
            if ($mid) {
                $mids[$mid] = true;
            }
        }
        if (!$mids) {
            return $out;
        }
        $specs   = $this->guild_ladder_specs();
        $history = $this->read_guild_ladder_history(array_keys($mids), $specs, $before);
        foreach ($history as $mid => $ladders) {
            foreach ($ladders as $lid => $h) {
                $max_rank = (int)($specs[$lid]['max_rank'] ?? 10);
                if (!empty($h['master'])) {
                    $count = $max_rank + 1;
                } else {
                    $count = min($max_rank, (int)$h['rank']);
                }
                if ($count > 0) {
                    $out[(int)$mid][(int)$lid] = $count;
                }
            }
        }
        return $out;
    }

    // --- Stage 2: Ranking (turns entries into "contenders" with a Score) ---

    private function apply_ranking($entries, $ranking, $criteria, $diversity = [])
    {
        $mode = $ranking['mode'] ?? 'single_best';

        if ($mode === 'criterion_only') {
            $cid = $this->resolve_criterion_id($ranking['criterion_id'] ?? null, $criteria);
            $out = [];
            foreach ($entries as $e) {
                if (!isset($e['CriterionAverages'][$cid])) {
                    continue;
                }
                $out[] = ['Type' => 'entry', 'Score' => (float)$e['CriterionAverages'][$cid], 'Entry' => $e, 'Entries' => [$e]];
            }
            return $out;
        }

        if ($mode === 'weighted') {
            $weights = array_filter($ranking['weights'] ?? [], function ($w) {
                return (float)$w > 0;
            });
            $out = [];
            foreach ($entries as $e) {
                $sum = 0.0;
                $wsum = 0.0;
                foreach ($weights as $cid => $w) {
                    if (isset($e['CriterionAverages'][(int)$cid])) {
                        $sum  += (float)$w * (float)$e['CriterionAverages'][(int)$cid];
                        $wsum += (float)$w;
                    }
                }
                // Without every criterion the weights would mean something else for this entry.
                if ($wsum <= 0 || array_diff_key($weights, $e['CriterionAverages'])) {
                    continue;
                }
                $out[] = ['Type' => 'entry', 'Score' => round($sum / $wsum, 6), 'Entry' => $e, 'Entries' => [$e]];
            }
            return $out;
        }

        if ($mode === 'top_n_per_participant' || $mode === 'all_per_participant') {
            $n = max(1, (int)($ranking['n'] ?? 5));
            $by_pid = [];
            foreach ($entries as $e) {
                if ($e['Aggregate'] === null) {
                    continue;
                } $by_pid[$e['ParticipantId']][] = $e;
            }
            $contenders = [];
            foreach ($by_pid as $pid => $items) {
                usort($items, function ($a, $b) {
                    return $b['Aggregate'] <=> $a['Aggregate'];
                });
                $items = $this->best_entries($items, $mode === 'top_n_per_participant' ? $n : count($items), $diversity);
                if (!$items) {
                    continue;
                }
                $total = array_sum(array_column($items, 'Aggregate'));
                $contenders[] = [
                    'Type'        => 'participant',
                    'Score'       => round($total, 6),
                    'Participant' => ['ParticipantId' => $pid, 'Persona' => $items[0]['Persona']],
                    'Entries'     => $items,
                ];
            }
            return $contenders;
        }

        // single_best (default)
        $out = [];
        foreach ($entries as $e) {
            if ($e['Aggregate'] === null) {
                continue;
            }
            $out[] = ['Type' => 'entry', 'Score' => (float)$e['Aggregate'], 'Entry' => $e, 'Entries' => [$e]];
        }
        return $out;
    }

    private function resolve_criterion_id($cid, $criteria)
    {
        if ($cid === 'documentation') {
            foreach ($criteria as $c) {
                if (stripos($c['Name'], 'documentation') !== false) {
                    return (int)$c['CriterionId'];
                }
            }
            return 0;
        }
        return (int)$cid;
    }

    // --- Stage 3: Diversity ---------------------------------------------

    // An artisan's best-scoring $n entries that together cover the variety the award asks for, best
    // first, or [] when no choice of theirs does. Not simply their top $n: with two fields asked for,
    // someone whose two best are both Garber still qualifies with their best Garber and best Owl.
    //
    // Works up the category tree. For every node it keeps the best total for each number of entries
    // taken and each amount of variety reached, so no combination has to be tried one by one.
    // $items must be sorted, highest score first.
    private function best_entries($items, $n, $diversity)
    {
        $need = [];
        foreach (['min_fields', 'min_categories', 'min_subcategories'] as $k) {
            $need[] = max(0, (int)($diversity[$k] ?? 0));
        }
        if (!array_sum($need)) {
            return array_slice($items, 0, $n);
        }
        $n    = min($n, count($items));
        $tree = [];
        foreach ($items as $e) {
            $tree[(int)$e['FieldId']][(int)$e['CategoryId']][(int)$e['TaxonomyId']][] = $e;
        }
        // state "taken|fields|categories|subcategories" => [total, entries]
        $none  = ['0|0|0|0' => [0.0, []]];
        $merge = function ($a, $b) use ($n, $need) {
            $out = [];
            foreach ($a as $ka => [$ta, $ea]) {
                $x = array_map('intval', explode('|', $ka));
                foreach ($b as $kb => [$tb, $eb]) {
                    $y = array_map('intval', explode('|', $kb));
                    if ($x[0] + $y[0] > $n) {
                        continue;
                    }
                    $k = ($x[0] + $y[0]) . '|' . min($need[0], $x[1] + $y[1]) . '|' . min($need[1], $x[2] + $y[2]) . '|' . min($need[2], $x[3] + $y[3]);
                    if (!isset($out[$k]) || $ta + $tb > $out[$k][0] + 1e-9) {
                        $out[$k] = [$ta + $tb, array_merge($ea, $eb)];
                    }
                }
            }
            return $out;
        };
        // Taking anything from a node counts it once, in slot 1 (field), 2 (category) or 3 (sub).
        $count = function ($states, $slot) use ($need) {
            $out = [];
            foreach ($states as $key => $state) {
                $x = explode('|', $key);
                $x[$slot] = $x[0] > 0 ? min($need[$slot - 1], 1) : 0;
                $out[implode('|', $x)] = $state;
            }
            return $out;
        };
        $all = $none;
        foreach ($tree as $field => $categories) {
            $in_field = $none;
            foreach ($categories as $category => $leaves) {
                $in_category = $none;
                foreach ($leaves as $leaf => $entries) {
                    $take = $none;
                    for ($k = 1; $k <= min($n, count($entries)); $k++) {
                        $first = array_slice($entries, 0, $k);
                        $take["$k|0|0|0"] = [array_sum(array_column($first, 'Aggregate')), $first];
                    }
                    $in_category = $merge($in_category, $leaf && $leaf !== $field && $leaf !== $category ? $count($take, 3) : $take);
                }
                $in_field = $merge($in_field, $category ? $count($in_category, 2) : $in_category);
            }
            $all = $merge($all, $field ? $count($in_field, 1) : $in_field);
        }
        $best = null;
        foreach ($all as $key => $state) {
            [$k, $f, $c, $s] = array_map('intval', explode('|', $key));
            if ($k < 1 || $f < $need[0] || $c < $need[1] || $s < $need[2]) {
                continue;
            }
            if (!$best || $state[0] > $best[0] + 1e-9 || (abs($state[0] - $best[0]) <= 1e-9 && $k > count($best[1]))) {
                $best = $state;
            }
        }
        if (!$best) {
            return [];
        }
        usort($best[1], function ($a, $b) {
            return $b['Aggregate'] <=> $a['Aggregate'];
        });
        return $best[1];
    }

    // --- Stage 4: Tiebreakers (sorting with cascading comparators) ---

    // Best first, each with the Place they share with anyone the scores and tiebreakers leave level.
    private function apply_tiebreakers($contenders, $tiebreakers)
    {
        usort($contenders, function ($a, $b) use ($tiebreakers) {
            return $this->compare_contenders($a, $b, $tiebreakers);
        });
        foreach ($contenders as $i => $c) {
            $same = $i > 0 && $this->compare_contenders($contenders[$i - 1], $c, $tiebreakers) === 0;
            $contenders[$i]['Place'] = $same ? $contenders[$i - 1]['Place'] : $i + 1;
            $contenders[$i]['Tied']  = $same;
            if ($same) {
                $contenders[$i - 1]['Tied'] = true;
            }
        }
        return $contenders;
    }

    private function compare_contenders($a, $b, $tiebreakers)
    {
        $cmp = $b['Score'] <=> $a['Score'];
        foreach ($tiebreakers as $tb) {
            if ($cmp !== 0) {
                break;
            }
            $cmp = $this->tiebreak_compare($a, $b, $tb);
        }
        return $cmp;
    }

    private function tiebreak_compare($a, $b, $tb)
    {
        switch ($tb['kind'] ?? '') {
            case 'higher_in_criterion': {
                $cid = (int)($tb['criterion_id'] ?? 0);
                $av = $this->avg_criterion_score($a, $cid);
                $bv = $this->avg_criterion_score($b, $cid);
                return $bv <=> $av;
            }
            case 'more_entries':
                return count($b['Entries'] ?? []) <=> count($a['Entries'] ?? []);
            case 'longer_documentation': {
                $av = $this->max_doc_length($a);
                $bv = $this->max_doc_length($b);
                return $bv <=> $av;
            }
            case 'random':
                // F29: deterministic AND transitive — compare precomputed seeded hashes
                // (assign_tiebreak_keys). NEVER rand()/mt_rand() inside a usort comparator.
                return strcmp((string)($a['RandKey'] ?? ''), (string)($b['RandKey'] ?? ''));
            default:
                return 0;
        }
    }

    private function avg_criterion_score($contender, $cid)
    {
        $vals = [];
        foreach (($contender['Entries'] ?? []) as $e) {
            if (isset($e['CriterionAverages'][$cid])) {
                $vals[] = (float)$e['CriterionAverages'][$cid];
            }
        }
        return count($vals) ? round(array_sum($vals) / count($vals), 6) : -INF;
    }

    private function max_doc_length($contender)
    {
        $lens = [];
        foreach (($contender['Entries'] ?? []) as $e) {
            $lens[] = (int)($e['DocumentationLength'] ?? 0);
        }
        return $lens ? max($lens) : 0;
    }

    // Convert internal contender shape into the flat keys the existing template renders.
    private function flatten_contender($c)
    {
        $top = ($c['Type'] ?? 'entry') === 'entry' ? ($c['Entry'] ?? null) : ($c['Entries'][0] ?? null);
        $fields = [];
        $cats = [];
        foreach (($c['Entries'] ?? []) as $e) {
            if (!empty($e['FieldId'])) {
                $fields[$e['FieldId']]    = true;
            }
            if (!empty($e['CategoryId'])) {
                $cats[$e['CategoryId']]   = true;
            }
        }
        return [
            'Key'                => $this->contender_key($c),
            'Type'               => $c['Type'] ?? 'entry',
            'Place'              => $c['Place'] ?? null,
            'Tied'               => !empty($c['Tied']),
            'EntryId'            => $top['EntryId'] ?? null,
            'ParticipantId'      => $c['Type'] === 'participant' ? ($c['Participant']['ParticipantId'] ?? null) : ($top['ParticipantId'] ?? null),
            'Persona'            => $c['Type'] === 'participant' ? ($c['Participant']['Persona']       ?? null) : ($top['Persona']       ?? null),
            'Title'              => $top['Title']        ?? null,
            'TaxonomyName'       => $top['TaxonomyName'] ?? null,
            'DivisionName'       => $top['DivisionName'] ?? null,
            'LadderCounts'       => $top['LadderCounts'] ?? [],
            'Linked'             => !empty($top['MundaneId']),
            'Aggregate'          => $c['Score']          ?? null,
            'TopEntries'         => count($c['Entries'] ?? []) > 1 ? $c['Entries'] : null,
            'EntriesCounted'     => count($c['Entries'] ?? []),
            'DistinctFields'     => count($fields),
            'DistinctCategories' => count($cats),
        ];
    }

    // Live preview: evaluate a (possibly unsaved) rules JSON without persisting.
    public function PreviewAward($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        if (!valid_id($competition_id)) {
            return InvalidParameter('CompetitionId required');
        }
        $ctx = $this->viewer_context($request['Token'] ?? '', $competition_id);
        if (!$ctx['privileged']) {
            return NoAuthorization();
        }
        // The preview ranks entries by score, so a judge who is competing waits here too (ComputeResults).
        if ($this->must_wait_for_close($ctx, $competition_id)) {
            return InvalidParameter(self::WAIT_FOR_CLOSE);
        }
        $rules_in = $request['Rules'] ?? [];
        $rules    = is_array($rules_in) ? $rules_in : json_decode((string)$rules_in, true);
        if (!is_array($rules)) {
            $rules = [];
        }

        // F46: preview needs only the entry/criteria aggregation, NOT every saved award's winners.
        $bundle = $this->build_entry_results($competition_id);
        if (!is_array($bundle)) {
            return InvalidParameter('Competition not found');
        }
        $entries  = $bundle['Entries'];
        $criteria = $bundle['Criteria'];

        $total      = count($entries);
        $eligible   = count($this->apply_eligibility($entries, $rules['eligibility'] ?? []));
        $synthetic  = ['Rules' => $rules, 'AwardType' => 'custom', 'AwardId' => (int)($request['AwardId'] ?? 0)];
        $s = $this->suggest_winners($synthetic, $entries, $criteria, $bundle['Competition']['MinJudges']);

        $shown = ['Entries' => $entries, 'Awards' => [['Winners' => $s['Suggested'], 'Warnings' => $s['Warnings']]]];
        $this->redact_detail_for_viewer($shown, $ctx, $competition_id);
        return Success([
            'TotalEntries'  => $total,
            'EligibleCount' => $eligible,
            'Winners'       => $shown['Awards'][0]['Winners'],
            'Warnings'      => $shown['Awards'][0]['Warnings'],
        ]);
    }

    // ------------------------------------------------------------------
    // Presets (kingdom-scoped templates for Taxonomy and Awards)
    // ------------------------------------------------------------------

    private function check_kingdom_auth($Token, $KingdomId)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($Token);
        if (!valid_id($mundane_id)) {
            return 0;
        }
        if (!valid_id($KingdomId)) {
            return 0;
        }
        if (!Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, (int)$KingdomId, AUTH_EDIT)) {
            return 0;
        }
        return (int)$mundane_id;
    }

    public function ListPresets($request)
    {
        $kingdom_id = (int)($request['KingdomId'] ?? 0);
        $type       = strtolower(trim((string)($request['Type'] ?? '')));
        if (!$this->check_kingdom_auth($request['Token'] ?? '', $kingdom_id)) {
            return NoAuthorization();
        }
        $table = $type === 'award' ? DB_PREFIX . 'as_preset_award' : DB_PREFIX . 'as_preset_taxonomy';
        $this->db->Clear();
        $rs = $this->db->query("SELECT preset_id, name, description, created_at, updated_at FROM $table WHERE kingdom_id = $kingdom_id ORDER BY name");
        $out = [];
        while ($rs && $rs->next()) {
            $out[] = [
                'PresetId'    => (int)$rs->preset_id,
                'Name'        => $rs->name,
                'Description' => $rs->description,
                'CreatedAt'   => $rs->created_at,
                'UpdatedAt'   => $rs->updated_at,
            ];
        }
        return Success($out);
    }

    public function GetPreset($request)
    {
        $kingdom_id = (int)($request['KingdomId'] ?? 0);
        $preset_id  = (int)($request['PresetId']  ?? 0);
        $type       = strtolower(trim((string)($request['Type'] ?? '')));
        if (!$this->check_kingdom_auth($request['Token'] ?? '', $kingdom_id)) {
            return NoAuthorization();
        }
        if (!valid_id($preset_id)) {
            return InvalidParameter('PresetId required');
        }
        $table = $type === 'award' ? DB_PREFIX . 'as_preset_award' : DB_PREFIX . 'as_preset_taxonomy';
        $this->db->Clear();
        $rs = $this->db->query("SELECT * FROM $table WHERE preset_id = $preset_id AND kingdom_id = $kingdom_id LIMIT 1");
        if (!$rs || !$rs->next()) {
            return InvalidParameter('Preset not found');
        }
        $payload = json_decode((string)$rs->payload_json, true) ?: [];
        return Success([
            'PresetId'    => (int)$rs->preset_id,
            'KingdomId'   => (int)$rs->kingdom_id,
            'Name'        => $rs->name,
            'Description' => $rs->description,
            'Payload'     => $payload,
            'CreatedAt'   => $rs->created_at,
            'UpdatedAt'   => $rs->updated_at,
        ]);
    }

    public function DeletePreset($request)
    {
        $kingdom_id = (int)($request['KingdomId'] ?? 0);
        $preset_id  = (int)($request['PresetId']  ?? 0);
        $type       = strtolower(trim((string)($request['Type'] ?? '')));
        if (!$this->check_kingdom_auth($request['Token'] ?? '', $kingdom_id)) {
            return NoAuthorization();
        }
        if (!valid_id($preset_id)) {
            return InvalidParameter('PresetId required');
        }
        $table = $type === 'award' ? DB_PREFIX . 'as_preset_award' : DB_PREFIX . 'as_preset_taxonomy';
        $this->db->Clear();
        $this->db->query("DELETE FROM $table WHERE preset_id = $preset_id AND kingdom_id = $kingdom_id");
        return Success();
    }

    // Build a portable taxonomy snapshot from a competition: nodes use parent_path
    // (array of ancestor names) instead of parent_id, so the tree can be re-inserted
    // fresh into any other competition.
    private function snapshot_taxonomy_from_competition($competition_id)
    {
        $cid = (int)$competition_id;
        $this->db->Clear();
        $rs = $this->db->query("SELECT taxonomy_id, parent_id, name, description, depth, sort_order, active, ladder_award_id FROM " . DB_PREFIX . "as_taxonomy WHERE competition_id = $cid ORDER BY depth, sort_order, taxonomy_id");
        $rows = [];
        while ($rs && $rs->next()) {
            $rows[(int)$rs->taxonomy_id] = [
                'taxonomy_id' => (int)$rs->taxonomy_id,
                'parent_id'   => $rs->parent_id ? (int)$rs->parent_id : null,
                'name'        => (string)$rs->name,
                'description' => (string)$rs->description,
                'depth'       => (int)$rs->depth,
                'sort_order'  => (int)$rs->sort_order,
                'active'      => (int)($rs->active ?? 1),
                'ladder'      => $rs->ladder_award_id ? (int)$rs->ladder_award_id : null,
            ];
        }
        $path_of = function ($id) use (&$rows, &$path_of) {
            if (!isset($rows[$id])) {
                return [];
            }
            $node = $rows[$id];
            if (!$node['parent_id']) {
                return [$node['name']];
            }
            return array_merge($path_of($node['parent_id']), [$node['name']]);
        };
        $nodes = [];
        foreach ($rows as $r) {
            $parent_path = $r['parent_id'] ? $path_of($r['parent_id']) : [];
            $nodes[] = [
                // F29: carry an explicit, stable per-node id (the source taxonomy_id) plus its parent
                // id so the load can resolve lineage UNAMBIGUOUSLY — two siblings with the same name
                // used to collapse to one (parent_id|name) key and mis-attach/skip their children.
                // parent_path is retained purely for backward-compat with older payloads that lack
                // local_id (the load falls back to it only then).
                'local_id'    => $r['taxonomy_id'],
                'parent_local' => $r['parent_id'],
                'name'        => $r['name'],
                'description' => $r['description'],
                'depth'       => $r['depth'],
                'sort_order'  => $r['sort_order'],
                'active'      => $r['active'],
                // Set on the locked Owl/Dragon/Smith/Garber rows, so a load updates those rows
                // instead of adding a second set.
                'ladder_award_id' => $r['ladder'],
                'parent_path' => $parent_path,
            ];
        }
        return ['nodes' => $nodes];
    }

    // Award snapshot. Field-scoped types are rejected entirely (per design Q2 option 2).
    private function snapshot_awards_from_competition($competition_id)
    {
        $cid = (int)$competition_id;
        $this->db->Clear();
        $rs = $this->db->query("SELECT * FROM " . DB_PREFIX . "as_award WHERE competition_id = $cid ORDER BY sort_order, award_id");
        $rows = [];
        while ($rs && $rs->next()) {
            $rows[] = [
                'name'                    => (string)$rs->name,
                'description'             => (string)$rs->description,
                'award_type'              => (string)$rs->award_type,
                'top_n'                   => $rs->top_n !== null ? (int)$rs->top_n : null,
                'min_distinct_fields'     => $rs->min_distinct_fields !== null ? (int)$rs->min_distinct_fields : null,
                'min_distinct_categories' => $rs->min_distinct_categories !== null ? (int)$rs->min_distinct_categories : null,
                'sort_order'              => (int)$rs->sort_order,
                'rules'                   => $rs->rules ? json_decode($rs->rules, true) : null,
            ];
        }
        $names = $this->rule_reference_names($cid);
        $awards = [];
        $skipped = 0;
        foreach ($rows as $row) {
            $type = $row['award_type'];
            if ($type === 'best_in_field' || $type === 'best_in_category') {
                $skipped++;
                continue;
            }
            if (is_array($row['rules'])) {
                // A formula refers to fields and criteria by id, and ids mean nothing in the next
                // competition. Store the name beside each id; the load looks the name up there.
                $row['rules'] = $this->map_rule_references($row['rules'], function ($kind, $id, $name) use ($names) {
                    return [$id, $names[$kind][(int)$id] ?? null];
                });
            }
            $awards[] = $row;
        }
        // The divisions go along, so awards made for one still fit in the next competition.
        return ['awards' => $awards, 'divisions' => $this->division_rows($cid), 'skipped_field_scoped' => $skipped];
    }

    // id => name for everything an award formula can refer to in this competition. A category's name
    // carries its field ("Owl / Leatherwork"), since two fields may use the same category name.
    private function rule_reference_names($competition_id)
    {
        $tax = [];
        foreach ($this->taxonomy_rows($competition_id) as $t) {
            $tax[$t['TaxonomyId']] = $t;
        }
        $names = ['taxonomy' => [], 'criterion' => [], 'division' => array_column($this->division_rows($competition_id), 'Name', 'DivisionId')];
        foreach ($tax as $id => $t) {
            $path = $t['Name'];
            $up   = $t['ParentId'];
            for ($i = 0; $up && isset($tax[$up]) && $i < 3; $i++) {
                $path = $tax[$up]['Name'] . ' / ' . $path;
                $up   = $tax[$up]['ParentId'];
            }
            $names['taxonomy'][$id] = $path;
        }
        foreach ($this->criteria_rows($competition_id) as $c) {
            $names['criterion'][$c['CriterionId']] = $c['Name'];
        }
        return $names;
    }

    // Walk every field/criterion reference in an award formula. $map gets (kind, id, stored name) and
    // returns [id, name] to write back; an id of null marks a reference that could not be resolved.
    private function map_rule_references(array $rules, callable $map)
    {
        $keys = [
            'field_taxonomy_id'    => 'taxonomy',
            'category_taxonomy_id' => 'taxonomy',
            'taxonomy_id'          => 'taxonomy',
            'criterion_id'         => 'criterion',
            'division_id'          => 'division',
        ];
        $apply = function (array $node) use ($keys, $map) {
            foreach ($keys as $key => $kind) {
                if (!isset($node[$key]) || $node[$key] === 'documentation') {
                    continue;
                }
                [$node[$key], $name] = $map($kind, $node[$key], $node[$key . '_name'] ?? null);
                unset($node[$key . '_name']);
                if ($name !== null) {
                    $node[$key . '_name'] = $name;
                }
            }
            return $node;
        };
        foreach (['eligibility', 'tiebreakers'] as $list) {
            foreach (($rules[$list] ?? []) as $i => $node) {
                if (is_array($node)) {
                    $rules[$list][$i] = $apply($node);
                }
            }
        }
        if (isset($rules['ranking']) && is_array($rules['ranking'])) {
            $rules['ranking'] = $apply($rules['ranking']);
            if (!empty($rules['ranking']['weights']) && is_array($rules['ranking']['weights'])) {
                $weights = [];
                $names   = [];
                foreach ($rules['ranking']['weights'] as $id => $w) {
                    [$new_id, $name] = $map('criterion', $id, $rules['ranking']['weight_names'][$id] ?? null);
                    if ($new_id === null) {
                        continue;
                    }
                    $weights[$new_id] = $w;
                    if ($name !== null) {
                        $names[$new_id] = $name;
                    }
                }
                $rules['ranking']['weights'] = $weights;
                unset($rules['ranking']['weight_names']);
                if ($names) {
                    $rules['ranking']['weight_names'] = $names;
                }
            }
        }
        return $rules;
    }

    // Preset names are unique in a kingdom, and yapo swallows the duplicate-key error: saving under a
    // taken name used to report success and store nothing.
    private function preset_name_problem($table, $kingdom_id, $preset_id, $name)
    {
        if ($name === '') {
            return 'Name required';
        }
        if (mb_strlen($name) > 120) {
            return 'Preset names can be at most 120 characters.';
        }
        $this->db->Clear();
        $rs = $this->db->query(
            "SELECT preset_id FROM " . DB_PREFIX . $table . " WHERE kingdom_id = :kid AND name = :name AND preset_id <> :pid LIMIT 1",
            [':kid' => (int)$kingdom_id, ':name' => $name, ':pid' => (int)$preset_id]
        );
        return ($rs && $rs->next())
            ? 'A preset named "' . $name . '" already exists. Choose another name, or delete the old one first.'
            : '';
    }

    public function SaveTaxonomyPreset($request)
    {
        $kingdom_id     = (int)($request['KingdomId']     ?? 0);
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $preset_id      = (int)($request['PresetId']      ?? 0); // 0 = save as new
        $mid = $this->check_kingdom_auth($request['Token'] ?? '', $kingdom_id);
        if (!$mid) {
            return NoAuthorization();
        }
        if (!valid_id($competition_id)) {
            return InvalidParameter('CompetitionId required');
        }

        // Sanity-check competition belongs to this kingdom.
        $ck = $this->competition_kingdom_id($competition_id);
        if ($ck !== $kingdom_id) {
            return NoAuthorization();
        }

        $payload = $this->snapshot_taxonomy_from_competition($competition_id);
        $this->PresetTax->clear();
        if (valid_id($preset_id)) {
            $this->PresetTax->preset_id = $preset_id;
            if (!$this->PresetTax->find()) {
                return InvalidParameter('Preset not found');
            }
            if ((int)$this->PresetTax->kingdom_id !== $kingdom_id) {
                return NoAuthorization();
            }
        } else {
            $this->PresetTax->kingdom_id = $kingdom_id;
            $this->PresetTax->created_by = $mid;
        }
        $name = trim((string)($request['Name'] ?? ''));
        if ($why = $this->preset_name_problem('as_preset_taxonomy', $kingdom_id, $preset_id, $name)) {
            return InvalidParameter($why);
        }
        $this->PresetTax->name         = $name;
        $this->PresetTax->description  = (string)($request['Description'] ?? '');
        $this->PresetTax->payload_json = json_encode($payload);
        $this->db->Clear();
        $this->PresetTax->save();
        if (!valid_id($this->PresetTax->preset_id ?? null) || (string)$this->PresetTax->name !== $name) {
            return ProcessingError('Failed to save preset.');
        }
        return Success((int)$this->PresetTax->preset_id);
    }

    public function SaveAwardPreset($request)
    {
        $kingdom_id     = (int)($request['KingdomId']     ?? 0);
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $preset_id      = (int)($request['PresetId']      ?? 0);
        $mid = $this->check_kingdom_auth($request['Token'] ?? '', $kingdom_id);
        if (!$mid) {
            return NoAuthorization();
        }
        if (!valid_id($competition_id)) {
            return InvalidParameter('CompetitionId required');
        }

        $ck = $this->competition_kingdom_id($competition_id);
        if ($ck !== $kingdom_id) {
            return NoAuthorization();
        }

        $snap = $this->snapshot_awards_from_competition($competition_id);
        if (empty($snap['awards'])) {
            return InvalidParameter('Competition has no portable (non-field-scoped) awards to save');
        }

        $this->PresetAward->clear();
        if (valid_id($preset_id)) {
            $this->PresetAward->preset_id = $preset_id;
            if (!$this->PresetAward->find()) {
                return InvalidParameter('Preset not found');
            }
            if ((int)$this->PresetAward->kingdom_id !== $kingdom_id) {
                return NoAuthorization();
            }
        } else {
            $this->PresetAward->kingdom_id = $kingdom_id;
            $this->PresetAward->created_by = $mid;
        }
        $name = trim((string)($request['Name'] ?? ''));
        if ($why = $this->preset_name_problem('as_preset_award', $kingdom_id, $preset_id, $name)) {
            return InvalidParameter($why);
        }
        $this->PresetAward->name         = $name;
        $this->PresetAward->description  = (string)($request['Description'] ?? '');
        $this->PresetAward->payload_json = json_encode($snap);
        $this->db->Clear();
        $this->PresetAward->save();
        if (!valid_id($this->PresetAward->preset_id ?? null) || (string)$this->PresetAward->name !== $name) {
            return ProcessingError('Failed to save preset.');
        }
        return Success([
            'PresetId'             => (int)$this->PresetAward->preset_id,
            'SkippedFieldScoped'   => (int)$snap['skipped_field_scoped'],
            'AwardCount'           => count($snap['awards']),
        ]);
    }

    // Pre-load summary for the confirm dialog: how many existing items, and (for taxonomy)
    // how many entries reference fields that would be wiped.
    public function PreviewLoadPreset($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $preset_id      = (int)($request['PresetId']      ?? 0);
        $type           = strtolower(trim((string)($request['Type'] ?? '')));
        if (!$this->check_auth($request['Token'] ?? '', $competition_id)) {
            return NoAuthorization();
        }
        if (!valid_id($preset_id)) {
            return InvalidParameter('PresetId required');
        }
        $kingdom_id = $this->competition_kingdom_id($competition_id);

        $this->db->Clear();
        if ($type === 'award') {
            $rs = $this->db->query("SELECT name, payload_json FROM " . DB_PREFIX . "as_preset_award WHERE preset_id = $preset_id AND kingdom_id = $kingdom_id LIMIT 1");
            if (!$rs || !$rs->next()) {
                return InvalidParameter('Preset not found');
            }
            $payload = json_decode((string)$rs->payload_json, true) ?: [];
            $preset_count = count($payload['awards'] ?? []);
            $preset_name  = (string)$rs->name;
            $this->db->Clear();
            $rs2 = $this->db->query("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "as_award WHERE competition_id = $competition_id");
            $existing = ($rs2 && $rs2->next()) ? (int)$rs2->cnt : 0;
            return Success([
                'Type'         => 'award',
                'PresetName'   => $preset_name,
                'ExistingCount' => $existing,
                'PresetCount'  => $preset_count,
            ]);
        }
        // Default: taxonomy. Say what is in the way before they type the preset's name to confirm.
        if ($needed = $this->needed_by_awards($competition_id, 'taxonomy', $this->replaceable_taxonomy_ids($competition_id), 'fields or categories the preset would replace')) {
            return InvalidParameter($needed);
        }
        $this->db->Clear();
        $rs = $this->db->query("SELECT name, payload_json FROM " . DB_PREFIX . "as_preset_taxonomy WHERE preset_id = $preset_id AND kingdom_id = $kingdom_id LIMIT 1");
        if (!$rs || !$rs->next()) {
            return InvalidParameter('Preset not found');
        }
        $payload = json_decode((string)$rs->payload_json, true) ?: [];
        $preset_count = count($payload['nodes'] ?? []);
        $preset_name  = (string)$rs->name;
        $this->db->Clear();
        $rs2 = $this->db->query("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "as_taxonomy WHERE competition_id = $competition_id");
        $existing = ($rs2 && $rs2->next()) ? (int)$rs2->cnt : 0;
        $this->db->Clear();
        // Entries filed directly under a locked system field keep it; everything else is replaced.
        $rs3 = $this->db->query("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "as_entry e INNER JOIN " . DB_PREFIX . "as_taxonomy t ON t.taxonomy_id = e.taxonomy_id WHERE e.competition_id = $competition_id AND t.is_system = 0 AND t.ladder_award_id IS NULL");
        $entries_with_field = ($rs3 && $rs3->next()) ? (int)$rs3->cnt : 0;
        return Success([
            'Type'              => 'taxonomy',
            'PresetName'        => $preset_name,
            'ExistingCount'     => $existing,
            'PresetCount'       => $preset_count,
            'OrphanEntryCount'  => $entries_with_field,
        ]);
    }

    public function LoadTaxonomyPreset($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $preset_id      = (int)($request['PresetId']      ?? 0);
        if (!$this->check_auth($request['Token'] ?? '', $competition_id)) {
            return NoAuthorization();
        }
        if (!valid_id($preset_id)) {
            return InvalidParameter('PresetId required');
        }
        $this->invalidate_results_cache($competition_id); // F14
        $kingdom_id = $this->competition_kingdom_id($competition_id);

        $this->db->Clear();
        $rs = $this->db->query("SELECT payload_json FROM " . DB_PREFIX . "as_preset_taxonomy WHERE preset_id = $preset_id AND kingdom_id = $kingdom_id LIMIT 1");
        if (!$rs || !$rs->next()) {
            return InvalidParameter('Preset not found');
        }
        $payload = json_decode((string)$rs->payload_json, true) ?: [];
        $nodes = $payload['nodes'] ?? [];
        if ($needed = $this->needed_by_awards($competition_id, 'taxonomy', $this->replaceable_taxonomy_ids($competition_id), 'fields or categories the preset would replace')) {
            return InvalidParameter($needed);
        }

        // Sort nodes shallowest-first so parents are inserted before children.
        usort($nodes, function ($a, $b) {
            return ((int)$a['depth']) - ((int)$b['depth']);
        });

        // Map "path string" -> new taxonomy_id, where path string is JSON of the name array up-to-and-including this node.
        $id_by_path = [];
        $path_key = function ($parent_path, $name) {
            return json_encode(array_merge((array)$parent_path, [$name]));
        };

        // F29: group nodes by depth so parents (shallower) are inserted before their children, then
        // insert each node INDIVIDUALLY and key lineage by an explicit per-node id (local_id) instead
        // of by (parent_id|name) — two siblings sharing a name no longer collapse and mis-attach/skip
        // their children. Payloads predating local_id fall back to the ancestor-name parent_path.
        // Trees are small (a few dozen nodes), so per-node inserts are cheap and the correctness win
        // is worth dropping the batch. Payload depth is 0..2 by construction (compute_taxonomy_depth
        // clamps); a node whose parent can't be resolved is counted as skipped (F17).
        $by_depth = [];
        foreach ($nodes as $n) {
            $d = min(2, (int)($n['depth'] ?? 0));
            $by_depth[$d][] = $n;
        }
        ksort($by_depth);

        $inserted = 0;
        $skipped  = 0; // F17: nodes whose parent couldn't be resolved.
        $new_id_by_local = []; // F29: source local_id -> newly-inserted taxonomy_id

        // F10: abort rather than run the destructive wipe non-transactionally.
        if (!$this->db->Begin()) {
            return ProcessingError('Could not start a transaction to load taxonomy preset');
        }
        try {
            // The locked system fields (Owl/Dragon/Smith/Garber) stay: the preset's copies are written
            // onto them, so entries, awards and judges pointing at them keep working. Everything else
            // is replaced, and references to it are cleared (F15/F60).
            $this->ensure_system_fields($competition_id);
            $system = []; // ladder_award_id => taxonomy_id
            $gone   = [];
            $this->db->Clear();
            $rt = $this->db->query("SELECT taxonomy_id, is_system, ladder_award_id FROM " . DB_PREFIX . "as_taxonomy WHERE competition_id = $competition_id");
            while ($rt && $rt->next()) {
                if (!empty($rt->is_system) || !empty($rt->ladder_award_id)) {
                    $system[(int)$rt->ladder_award_id] = (int)$rt->taxonomy_id;
                } else {
                    $gone[] = (int)$rt->taxonomy_id;
                }
            }
            if ($gone) {
                $gone_csv = implode(',', $gone);
                $this->db->Clear();
                $this->db->query("UPDATE " . DB_PREFIX . "as_entry SET taxonomy_id = NULL WHERE competition_id = $competition_id AND taxonomy_id IN ($gone_csv)");
                $this->db->query("UPDATE " . DB_PREFIX . "as_award SET field_taxonomy_id = NULL WHERE competition_id = $competition_id AND field_taxonomy_id IN ($gone_csv)");
                $this->prune_taxonomy_from_judges($competition_id, $gone);
                $this->db->Clear();
                $this->db->query("DELETE FROM " . DB_PREFIX . "as_taxonomy WHERE competition_id = $competition_id AND taxonomy_id IN ($gone_csv)");
            }
            // Presets saved before the ladder link was stored are matched by name.
            $ladder_by_name = [];
            foreach (self::SYSTEM_FIELDS as $f) {
                $ladder_by_name[strtolower($f['name'])] = $f['ladder'];
            }

            foreach ($by_depth as $depth => $level_nodes) {
                foreach ($level_nodes as $n) {
                    $parent_path = $n['parent_path'] ?? [];
                    $has_local   = array_key_exists('local_id', $n);
                    $parent_new  = null;
                    if ($has_local) {
                        // F29: resolve the parent by its stable source id.
                        $parent_local = (isset($n['parent_local']) && $n['parent_local'] !== null) ? (int)$n['parent_local'] : 0;
                        if ($parent_local > 0) {
                            if (!isset($new_id_by_local[$parent_local])) {
                                $skipped++; // parent skipped or payload malformed
                                continue;
                            }
                            $parent_new = (int)$new_id_by_local[$parent_local];
                        }
                    } elseif (!empty($parent_path)) {
                        // Legacy payload (no local_id): fall back to ancestor-name resolution.
                        $parent_new = $id_by_path[json_encode($parent_path)] ?? null;
                        if ($parent_new === null) {
                            $skipped++;
                            continue;
                        }
                    }

                    $name = (string)$n['name'];
                    $desc = (string)($n['description'] ?? '');
                    $sort = (int)($n['sort_order'] ?? 0);
                    $active = (int)!empty($n['active'] ?? 1);

                    $ladder = 0;
                    if ((int)$depth === 0) {
                        $ladder = array_key_exists('ladder_award_id', $n)
                            ? (int)$n['ladder_award_id']
                            : (int)($ladder_by_name[strtolower(trim($name))] ?? 0);
                    }
                    if ($ladder > 0 && isset($system[$ladder])) {
                        $sys_id = $system[$ladder];
                        $this->db->Clear();
                        $this->db->query(
                            "UPDATE " . DB_PREFIX . "as_taxonomy SET description = :d, sort_order = :s, active = :a WHERE taxonomy_id = :tid",
                            [':d' => $desc, ':s' => $sort, ':a' => $active, ':tid' => $sys_id]
                        );
                        $inserted++;
                        if ($has_local) {
                            $new_id_by_local[(int)$n['local_id']] = $sys_id;
                        }
                        $id_by_path[$path_key($parent_path, $name)] = $sys_id;
                        continue;
                    }

                    $this->Taxonomy->clear();
                    $this->Taxonomy->competition_id = $competition_id;
                    if ($parent_new !== null) {
                        // Roots: leave parent_id unset so yapo omits it and the column defaults to NULL.
                        $this->Taxonomy->parent_id = (int)$parent_new;
                    }
                    $this->Taxonomy->name        = $name;
                    $this->Taxonomy->description = $desc;
                    $this->Taxonomy->depth       = (int)$depth;
                    $this->Taxonomy->sort_order  = $sort;
                    $this->Taxonomy->active      = $active;
                    $this->db->Clear();
                    $this->Taxonomy->save();
                    $new = (int)($this->Taxonomy->taxonomy_id ?? 0);
                    if ($new <= 0) {
                        $skipped++;
                        continue;
                    }
                    $inserted++;
                    if ($has_local) {
                        $new_id_by_local[(int)$n['local_id']] = $new;
                    }
                    // Keep the legacy path map current so old/mixed payloads still resolve children.
                    $id_by_path[$path_key($parent_path, $name)] = $new;
                }
            }

            $this->db->Commit();
        } catch (\Throwable $e) {
            $this->db->Rollback();
            return ProcessingError('Failed to load taxonomy preset');
        }
        // F17: report skipped nodes (mirrors SaveAwardPreset's SkippedFieldScoped).
        return Success(['Inserted' => $inserted, 'Skipped' => $skipped]);
    }

    private function copy_division($competition_id, $d)
    {
        $caps = $this->clean_caps($d['Caps'] ?? []);
        $sort = $this->next_sort_order('as_division', $competition_id);
        $this->db->Clear();
        $this->db->query(
            "INSERT INTO " . DB_PREFIX . "as_division (competition_id, name, description, caps, sort_order) VALUES (" . (int)$competition_id . ", :name, :descr, :caps, $sort)",
            [':name' => $d['Name'], ':descr' => (string)($d['Description'] ?? ''), ':caps' => json_encode((object)(is_array($caps) ? $caps : []))]
        );
        $id = array_search($d['Name'], array_column($this->division_rows($competition_id), 'Name', 'DivisionId'), true);
        if (!$id) {
            throw new \RuntimeException('failed to add the division');
        }
        return $id;
    }

    public function LoadAwardPreset($request)
    {
        $competition_id = (int)($request['CompetitionId'] ?? 0);
        $preset_id      = (int)($request['PresetId']      ?? 0);
        if (!$this->check_auth($request['Token'] ?? '', $competition_id)) {
            return NoAuthorization();
        }
        if (!valid_id($preset_id)) {
            return InvalidParameter('PresetId required');
        }
        $this->invalidate_results_cache($competition_id); // F14
        $kingdom_id = $this->competition_kingdom_id($competition_id);

        $this->db->Clear();
        $rs = $this->db->query("SELECT payload_json FROM " . DB_PREFIX . "as_preset_award WHERE preset_id = $preset_id AND kingdom_id = $kingdom_id LIMIT 1");
        if (!$rs || !$rs->next()) {
            return InvalidParameter('Preset not found');
        }
        $payload = json_decode((string)$rs->payload_json, true) ?: [];
        $awards  = $payload['awards'] ?? [];

        // #65: build a single multi-row INSERT with bound placeholders (was one INSERT per award
        // via the yapo object, then addslashes()-interpolated). Awards have no parent-child
        // dependency, so batching is safe; per-row placeholders keep quotes/unicode round-tripping.
        $names     = $this->rule_reference_names($competition_id);
        // Divisions this competition lacks get a stand-in id below 0 until an award turns out to need them.
        $new_divisions = [];
        foreach ($payload['divisions'] ?? [] as $i => $d) {
            if (!in_array(mb_strtolower($d['Name']), array_map('mb_strtolower', $names['division']), true)) {
                $new_divisions[-1 - $i] = $d;
                $names['division'][-1 - $i] = $d['Name'];
            }
        }
        $rules_at  = []; // bind name => rules
        $unmatched = []; // "Award name (missing thing)" for each award that cannot work here
        $value_rows = [];
        $bind       = [];
        $i          = 0;
        foreach ($awards as $a) {
            $type = (string)($a['award_type'] ?? 'best_in_show');
            // Defensive: refuse to insert field-scoped types from a payload (shouldn't be present).
            if ($type === 'best_in_field' || $type === 'best_in_category') {
                continue;
            }
            if (!empty($a['rules']) && is_array($a['rules'])) {
                $missing = [];
                $a['rules'] = $this->map_rule_references($a['rules'], function ($kind, $id, $name) use ($names, &$missing) {
                    if ($name === null) {
                        // Saved before names were stored: the id is only good in its own competition.
                        if (isset($names[$kind][(int)$id])) {
                            return [(int)$id, null];
                        }
                        $missing[] = ['criterion' => 'a criterion', 'division' => 'a division'][$kind] ?? 'a field or category';
                        return [null, null];
                    }
                    foreach ($names[$kind] as $here_id => $here_name) {
                        if (strcasecmp(trim($here_name), trim($name)) === 0) {
                            return [(int)$here_id, null];
                        }
                    }
                    $missing[] = $name;
                    return [null, null];
                });
                if ($missing) {
                    $unmatched[] = (string)($a['name'] ?? 'Award') . ' (needs ' . implode(', ', array_unique($missing)) . ')';
                    continue;
                }
            }
            $p = ":a{$i}_";
            $value_rows[] = "({$p}cid, {$p}name, {$p}desc, {$p}type, NULL, "
                . "{$p}topn, {$p}mdf, {$p}mdc, {$p}sort, {$p}rules)";
            $bind["{$p}cid"]    = (int)$competition_id;
            $bind["{$p}name"]   = (string)($a['name'] ?? 'Award');
            $bind["{$p}desc"]   = (string)($a['description'] ?? '');
            $bind["{$p}type"]   = $type;
            $bind["{$p}topn"]   = isset($a['top_n']) && $a['top_n'] !== null ? (int)$a['top_n'] : null;
            $bind["{$p}mdf"]    = isset($a['min_distinct_fields']) && $a['min_distinct_fields'] !== null ? (int)$a['min_distinct_fields'] : null;
            $bind["{$p}mdc"]    = isset($a['min_distinct_categories']) && $a['min_distinct_categories'] !== null ? (int)$a['min_distinct_categories'] : null;
            $bind["{$p}sort"]   = (int)($a['sort_order'] ?? 0);
            $rules_at["{$p}rules"] = !empty($a['rules']) ? $a['rules'] : null;
            $i++;
        }
        $inserted = count($value_rows);
        if ($inserted === 0) {
            return InvalidParameter('None of this preset\'s awards fit this competition, so nothing was changed'
                . ($unmatched ? ': ' . implode('; ', $unmatched) : '') . '.');
        }
        // F10: abort rather than run the destructive wipe non-transactionally.
        if (!$this->db->Begin()) {
            return ProcessingError('Could not start a transaction to load award preset');
        }
        try {
            $copied = []; // stand-in id => the division made for it
            foreach ($rules_at as $key => $rules) {
                foreach ($rules['eligibility'] ?? [] as $n => $rule) {
                    $id = (int)($rule['division_id'] ?? 0);
                    if ($id < 0) {
                        $copied[$id] = $copied[$id] ?? $this->copy_division($competition_id, $new_divisions[$id]);
                        $rules['eligibility'][$n]['division_id'] = $copied[$id];
                    }
                }
                $bind[$key] = $rules ? json_encode($rules) : null;
            }
            // Wipe existing awards.
            $this->db->Clear();
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_award WHERE competition_id = $competition_id");
            $this->db->query("DELETE FROM " . DB_PREFIX . "as_award_decision WHERE competition_id = $competition_id");
            $this->db->Clear();
            $this->db->query(
                "INSERT INTO " . DB_PREFIX . "as_award "
                . "(competition_id, name, description, award_type, field_taxonomy_id, "
                . "top_n, min_distinct_fields, min_distinct_categories, sort_order, rules) "
                . "VALUES " . implode(', ', $value_rows),
                $bind
            );
            $this->db->Commit();
        } catch (\Throwable $e) {
            $this->db->Rollback();
            return ProcessingError('Failed to load award preset');
        }
        return Success(['Inserted' => $inserted, 'Unmatched' => $unmatched]);
    }

    // ------------------------------------------------------------------
    // Kingdom-scoped lookups for the competition editor (moved out of the
    // Ajax controller — F35 — so no raw $DB lives in a controller).
    // ------------------------------------------------------------------

    // Future events for a kingdom: those with at least one calendar detail dated today or later.
    // {Token, KingdomId} -> Success([{EventId, Name, NextDate}])
    public function FutureEvents($request)
    {
        $kingdom_id = (int)($request['KingdomId'] ?? 0);
        if ($this->check_kingdom_auth($request['Token'] ?? '', $kingdom_id) <= 0) {
            return NoAuthorization();
        }
        $kid = (int)$kingdom_id;
        $this->db->Clear();
        $rs = $this->db->query("
			SELECT e.event_id AS event_id, e.name AS name, MIN(d.event_start) AS next_date
			FROM " . DB_PREFIX . "event e
			INNER JOIN " . DB_PREFIX . "event_calendardetail d ON d.event_id = e.event_id
			WHERE e.kingdom_id = $kid
			  AND d.event_start >= CURDATE()
			GROUP BY e.event_id, e.name
			ORDER BY next_date ASC
			LIMIT 100
		");
        $out = [];
        while ($rs && $rs->next()) {
            $out[] = [
                'EventId'  => (int)$rs->event_id,
                'Name'     => $rs->name,
                'NextDate' => $rs->next_date,
            ];
        }
        return Success($out);
    }

    // Player search with proximity ranking, scoped to the competition kingdom's family (F47):
    // the kingdom itself, its parent (one level up), and any child principalities — never a
    // global full-table scan. Rows matching the park surface first, then the kingdom, then the rest.
    // {Token, KingdomId, ParkId, Query} -> Success([{MundaneId, Persona, KingdomId, ParkId, ParkName, KingdomName, Scope}])
    public function PlayerSearch($request)
    {
        $kingdom_id = (int)($request['KingdomId'] ?? 0);
        if ($this->check_kingdom_auth($request['Token'] ?? '', $kingdom_id) <= 0) {
            return NoAuthorization();
        }
        $q = trim((string)($request['Query'] ?? ''));
        if (strlen($q) < 2) {
            return Success([]);
        }
        $kid = max(0, $kingdom_id);
        $pid = max(0, (int)($request['ParkId'] ?? 0));

        // Escape the backslash FIRST (F35): if it were escaped last, the doubling pass would
        // re-escape the backslashes just introduced when neutralizing the % and _ wildcards.
        $qLikeEsc = '%' . str_replace(['\\', "'", '%', '_'], ['\\\\', "''", '\\%', '\\_'], $q) . '%';

        // F47: resolve the kingdom family once (kingdom + parent + child principalities) and
        // constrain the search to it, rather than scanning every mundane in the database.
        $family = [$kid];
        $this->db->Clear();
        $rk = $this->db->query("SELECT parent_kingdom_id FROM " . DB_PREFIX . "kingdom WHERE kingdom_id = $kid LIMIT 1");
        if ($rk && $rk->next() && valid_id($rk->parent_kingdom_id)) {
            $family[] = (int)$rk->parent_kingdom_id;
        }
        $this->db->Clear();
        $rc = $this->db->query("SELECT kingdom_id FROM " . DB_PREFIX . "kingdom WHERE parent_kingdom_id = $kid");
        while ($rc && $rc->next()) {
            $family[] = (int)$rc->kingdom_id;
        }
        $family = array_values(array_unique(array_filter(array_map('intval', $family), function ($v) {
            return $v > 0;
        })));
        $family_csv = $family ? implode(',', $family) : '0';

        // Bucket each row by proximity so a single ORDER BY pushes closer matches up.
        $rankExpr = "(CASE
			WHEN $pid > 0 AND p.park_id    = $pid THEN 1
			WHEN $kid > 0 AND p.kingdom_id = $kid THEN 2
			ELSE 3
		END)";
        $this->db->Clear();
        $rs = $this->db->query("
			SELECT m.mundane_id AS mundane_id, m.persona AS persona,
			       p.kingdom_id AS kingdom_id, p.park_id AS park_id,
			       p.name AS park_name, k.name AS kingdom_name,
			       $rankExpr AS bucket
			FROM " . DB_PREFIX . "mundane m
			LEFT JOIN " . DB_PREFIX . "park    p ON p.park_id    = m.park_id
			LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = p.kingdom_id
			WHERE m.persona LIKE '$qLikeEsc'
			  AND m.suspended = 0
			  AND m.active    = 1
			  AND p.kingdom_id IN ($family_csv)
			ORDER BY bucket ASC, m.persona ASC
			LIMIT 15
		");
        $out = [];
        while ($rs && $rs->next()) {
            $bucket = (int)$rs->bucket;
            $out[] = [
                'MundaneId'   => (int)$rs->mundane_id,
                'Persona'     => $rs->persona,
                'KingdomId'   => (int)$rs->kingdom_id,
                'ParkId'      => (int)$rs->park_id,
                'ParkName'    => $rs->park_name,
                'KingdomName' => $rs->kingdom_name,
                'Scope'       => $bucket === 1 ? 'park' : ($bucket === 2 ? 'kingdom' : 'other'),
            ];
        }
        return Success($out);
    }
}
