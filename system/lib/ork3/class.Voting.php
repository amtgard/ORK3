<?php

/**
 * Voting module — elections and althings for a kingdom or park.
 *
 * Specs: docs/superpowers/specs/2026-05-07-voting-module-design.md and
 *        docs/superpowers/specs/2026-05-09-voting-reopen-and-impact-design.md
 *
 * Works with:
 *   VotingClock        every "now", and every date typed in or shown
 *   VotingEligibility  who may vote, and the words for why not
 *   VotingTally        the counting rules (no database)
 *
 * Life of an event: draft → (marked ready) → open → closed → published.
 * An open event can be paused back to draft for a correction (reopened_at set)
 * and resumed. A closed one can be published, unpublished and published again.
 * Anything but a published event can be cancelled; a draft that never opened
 * can be deleted.
 *
 * Mutators take a request array with a Token and return Success()/ProcessingError()
 * arrays. A failure may carry 'Code' (what the page should do next, e.g.
 * confirm_required) and 'Fields' (field name => message, to show beside it).
 */
class Voting extends Ork3
{
    private const EVENT_COLUMNS = 'voting_event_id, event_type, scope_type, scope_id, title, description, start_date, end_date,
        allow_provisional, status, published_at, eligible_count, ballots_cast, paper_ballots,
        created_by_mundane_id, reopened_at, reopened_by_mundane_id, quorum_count, quorum_fraction, quorum_overridden_at,
        quorum_override_note, ready_at, first_opened_at, closed_at, electorate_frozen_at, provisional_reviewed_at, cancelled_at,
        cancel_reason, runoff_from_race_id';

    private const RACE_COLUMNS = 'r.voting_race_id, r.voting_event_id, r.race_type, r.voting_mode, r.title, r.rationale,
        r.allow_none_of_above, r.display_order, r.original_title, r.original_rationale,
        r.tie_resolved_winner_choice_id, r.tie_resolved_outcome, r.tie_resolution_note, r.tie_resolution_at,
        r.no_majority_resolution, r.no_majority_winner_choice_id, r.runoff_event_id, r.no_majority_note, r.eliminations, r.ballot_kind';

    private const CHOICE_COLUMNS = 'c.voting_choice_id, c.voting_race_id, c.candidate_mundane_id, c.label, c.display_order,
        c.withdrawn_at, c.original_label';

    private const TIES = ['tie', 'tie_at_final', 'tie_at_elimination'];

    private const NOT_A_CANDIDATE = 'You are a candidate in this election, so someone else has to do this. Add an election manager who is not running.';

    // ════════════════════════════════════════════════════════════════════
    //                        DATABASE HELPERS
    // ════════════════════════════════════════════════════════════════════
    // Rows come back as plain arrays of the selected columns, never as result
    // objects (which carry the SQL text with them).

    private function rows(string $sql, array $params = []): array
    {
        $this->db->Clear();
        if ($params) {
            $this->db->SetData($params);
        }
        $rs  = $this->db->DataSet($sql);
        $out = [];
        while ($rs && $rs->Next()) {
            $out[] = $rs->CurrentFieldSet();
        }
        $this->db->Clear();
        return $out;
    }

    private function row(string $sql, array $params = []): ?array
    {
        return $this->rows($sql, $params)[0] ?? null;
    }

    /** Run a write; throws when the statement fails, so a transaction can unwind. */
    private function write(string $sql, array $params = []): void
    {
        $this->db->Clear();
        if ($params) {
            $this->db->SetData($params);
        }
        $ok = $this->db->ExecuteChecked($sql);
        $this->db->Clear();
        if (!$ok) {
            throw new RuntimeException('Voting: a database write failed.');
        }
    }

    private function insert(string $table, array $values): int
    {
        $params = [];
        foreach ($values as $column => $value) {
            $params[':' . $column] = $value;
        }
        $this->write(
            'INSERT INTO ' . DB_PREFIX . $table . ' (`' . implode('`, `', array_keys($values)) . '`) VALUES (' . implode(', ', array_keys($params)) . ')',
            $params
        );
        return (int) $this->db->GetLastInsertId();
    }

    private function update(string $table, string $key, int $id, array $values): void
    {
        $sets   = [];
        $params = [];
        foreach ($values as $column => $value) {
            $sets[] = '`' . $column . '` = :' . $column;
            $params[':' . $column] = $value;
        }
        $this->write('UPDATE ' . DB_PREFIX . $table . ' SET ' . implode(', ', $sets) . ' WHERE ' . $key . ' = ' . $id, $params);
    }

    /** Run $work in a transaction; a thrown error rolls everything back. */
    private function transaction(callable $work)
    {
        $this->db->BeginTrans();
        try {
            $result = $work();
            if (!$this->db->CommitTrans()) {
                throw new RuntimeException('Voting: the changes could not be saved.');
            }
            return $result;
        } catch (Throwable $e) {
            if ($this->db->InTrans()) {
                $this->db->RollbackTrans();
            }
            throw $e;
        }
    }

    private static function ids(array $ids): string
    {
        return implode(',', array_map('intval', $ids)) ?: '0';
    }

    private function fault(string $message, string $code = '', array $fields = []): array
    {
        $r = ProcessingError('', $message);
        $r['Code'] = $code;
        if ($fields) {
            $r['Fields'] = $fields;
        }
        return $r;
    }

    private function denied(string $message = 'You do not have permission to do that.'): array
    {
        return NoAuthorization('', $message) + ['Code' => 'not_authorized'];
    }

    private function actor($request): int
    {
        $id = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        return valid_id($id) ? (int) $id : 0;
    }

    private function eventRow(int $id): ?array
    {
        return $id > 0 ? $this->row('SELECT ' . self::EVENT_COLUMNS . ' FROM ' . DB_PREFIX . 'voting_event WHERE voting_event_id = ' . $id) : null;
    }

    private function raceRow(int $id): ?array
    {
        return $id > 0 ? $this->row('SELECT ' . self::RACE_COLUMNS . ' FROM ' . DB_PREFIX . 'voting_race r WHERE r.voting_race_id = ' . $id) : null;
    }

    private function choiceRow(int $id): ?array
    {
        return $id > 0 ? $this->row('SELECT ' . self::CHOICE_COLUMNS . ' FROM ' . DB_PREFIX . 'voting_choice c WHERE c.voting_choice_id = ' . $id) : null;
    }

    /** Race rows with their choices, in ballot order, keyed by race id. */
    private function racesWithChoices(int $event_id): array
    {
        $races = [];
        foreach ($this->rows('SELECT ' . self::RACE_COLUMNS . ' FROM ' . DB_PREFIX . "voting_race r WHERE r.voting_event_id = $event_id ORDER BY r.display_order, r.voting_race_id") as $r) {
            $races[(int) $r['voting_race_id']] = $r + ['choices' => []];
        }
        if ($races) {
            $choices = $this->rows('SELECT ' . self::CHOICE_COLUMNS . ' FROM ' . DB_PREFIX . 'voting_choice c WHERE c.voting_race_id IN (' . self::ids(array_keys($races)) . ') ORDER BY c.display_order, c.voting_choice_id');
            foreach ($choices as $c) {
                $c['id'] = (int) $c['voting_choice_id'];
                $races[(int) $c['voting_race_id']]['choices'][] = $c;
            }
        }
        foreach ($races as &$race) {
            $race['kind'] = VotingTally::ballotKind($race);
        }
        return $races;
    }

    /** Text as typed: control characters out, ends trimmed. Escaping happens where it is shown. */
    private static function text($value, int $max = 65000): string
    {
        $value = preg_replace('/[^\P{C}\n\t]/u', '', str_replace("\r\n", "\n", (string) $value)) ?? '';
        return mb_substr(trim($value), 0, $max);
    }

    /** Title and label problems, or '' when it is fine. */
    private static function textProblem(string $value, string $what): string
    {
        if ($value === '') {
            return 'Enter ' . $what . '.';
        }
        return mb_strlen($value) > 255 ? 'Keep this to 255 characters or fewer.' : '';
    }

    /** [css name, words] for an event's state, the same on every page. */
    public static function statusLabel(array $event): array
    {
        if ($event['status'] === 'draft') {
            if ($event['reopened_at'] !== null) {
                return ['paused', 'Voting paused'];
            }
            return $event['ready_at'] !== null ? ['ready', 'Ready to open'] : ['draft', 'Draft'];
        }
        $words = ['open' => 'Voting open', 'closed' => 'Voting closed', 'published' => 'Results published', 'unpublished' => 'Results taken down', 'cancelled' => 'Cancelled'];
        return [$event['status'], $words[$event['status']] ?? $event['status']];
    }

    private static function plural(int $n, string $one, ?string $many = null): string
    {
        return $n . ' ' . ($n === 1 ? $one : ($many ?? $one . 's'));
    }

    // ════════════════════════════════════════════════════════════════════
    //                        ELIGIBILITY
    // ════════════════════════════════════════════════════════════════════

    private function kingdomOf(string $scope_type, int $scope_id): int
    {
        if ($scope_type === 'kingdom') {
            return $scope_id;
        }
        $row = $this->row('SELECT kingdom_id FROM ' . DB_PREFIX . "park WHERE park_id = $scope_id");
        return $row ? (int) $row['kingdom_id'] : 0;
    }

    /** One player's standing for a scope, today or (as of) an election's closing date. */
    public function check_eligibility_live($mundane_id, $scope_type, $scope_id, ?string $as_of = null)
    {
        $kingdom_id = $this->kingdomOf($scope_type, (int) $scope_id);
        $resolved   = VotingEligibility::resolveRules($kingdom_id);
        $rows       = VotingEligibility::players($kingdom_id, $scope_type === 'park' ? (int) $scope_id : 0, (int) $mundane_id, $as_of);
        $player     = $rows[0] ?? [];
        $eligible   = !empty($player['VotingEligible']);
        return [
            'eligible'             => $eligible,
            'provisional_possible' => !$eligible && VotingEligibility::onlyDuesMissing($player, $resolved['rules']),
            'rules'                => $resolved['rules'],
            'is_default'           => $resolved['is_default'],
            'player'               => $player,
            'reason'               => VotingEligibility::reason($eligible, $player, $resolved['rules']),
            'caveats'              => VotingEligibility::caveats($resolved['rules']),
        ];
    }

    /** Everyone who may vote in a scope: rules used, count, ids, and the roster rows. */
    public function compute_eligible_roll($scope_type, $scope_id, ?string $as_of = null)
    {
        $kingdom_id = $this->kingdomOf($scope_type, (int) $scope_id);
        $resolved   = VotingEligibility::resolveRules($kingdom_id);
        $players    = [];
        foreach (VotingEligibility::players($kingdom_id, $scope_type === 'park' ? (int) $scope_id : 0, 0, $as_of) as $p) {
            if (!empty($p['VotingEligible']) && (int) $p['MundaneId'] > 0) {
                $players[] = [
                    'MundaneId' => (int) $p['MundaneId'],
                    'Persona'   => (string) ($p['Persona'] ?? ''),
                    'ParkName'  => (string) ($p['ParkName'] ?? ''),
                    'DuesPaid'  => (int) ($p['DuesPaid'] ?? 0),
                    'AttCount'  => (int) ($p['AttCount'] ?? 0),
                ];
            }
        }
        return [
            'rules'      => $resolved['rules'],
            'is_default' => $resolved['is_default'],
            'summary'    => VotingEligibility::summary($resolved['rules'], $resolved['is_default']),
            'caveats'    => VotingEligibility::caveats($resolved['rules']),
            'count'      => count($players),
            'ids'        => array_column($players, 'MundaneId'),
            'players'    => $players,
        ];
    }

    // ════════════════════════════════════════════════════════════════════
    //                        WHO MAY DO WHAT
    // ════════════════════════════════════════════════════════════════════

    public function user_is_admin($mundane_id)
    {
        return valid_id($mundane_id) && Ork3::$Lib->authorization->HasAuthority((int) $mundane_id, AUTH_ADMIN, 0, AUTH_ADMIN);
    }

    /** A sitting officer of the scope, or an ORK administrator. */
    public function user_can_run_in_scope($mundane_id, $scope_type, $scope_id)
    {
        if (!valid_id($mundane_id)) {
            return false;
        }
        return $this->user_is_admin($mundane_id)
            || (bool) Ork3::$Lib->authorization->HasAuthority((int) $mundane_id, $scope_type === 'kingdom' ? AUTH_KINGDOM : AUTH_PARK, (int) $scope_id, AUTH_EDIT);
    }

    /**
     * An officer of the scope, or a named election manager of an event here that
     * is still running. Gates player search, so it ends when the event does.
     */
    public function user_can_manage_voting_in_scope($mundane_id, $scope_type, $scope_id)
    {
        if ($this->user_can_run_in_scope($mundane_id, $scope_type, $scope_id)) {
            return true;
        }
        return valid_id($mundane_id) && (bool) $this->row(
            'SELECT 1 AS ok FROM ' . DB_PREFIX . 'voting_runner vr JOIN ' . DB_PREFIX . "voting_event e ON e.voting_event_id = vr.voting_event_id
             WHERE vr.mundane_id = :mid AND e.scope_type = :st AND e.scope_id = :sid AND e.status NOT IN ('published','cancelled') LIMIT 1",
            [':mid' => (int) $mundane_id, ':st' => $scope_type === 'kingdom' ? 'kingdom' : 'park', ':sid' => (int) $scope_id]
        );
    }

    public function user_is_runner_of_event($mundane_id, $voting_event_id, $event_data = null)
    {
        if (!valid_id($mundane_id)) {
            return false;
        }
        $event = is_array($event_data) && isset($event_data['scope_type'], $event_data['scope_id'], $event_data['status'])
            ? $event_data : $this->eventRow((int) $voting_event_id);
        if (!$event) {
            return false;
        }
        if ($this->user_can_run_in_scope($mundane_id, $event['scope_type'], (int) $event['scope_id'])) {
            return true;
        }
        // A named election manager's access ends with the event.
        return !in_array($event['status'], ['published', 'cancelled'], true) && (bool) $this->row(
            'SELECT 1 AS ok FROM ' . DB_PREFIX . 'voting_runner WHERE voting_event_id = ' . (int) $voting_event_id . ' AND mundane_id = ' . (int) $mundane_id
        );
    }

    /** On the ballot in any race of the event (someone who has withdrawn still counts). */
    public function user_is_candidate_in_event($mundane_id, $voting_event_id)
    {
        return valid_id($mundane_id) && (bool) $this->row(
            'SELECT 1 AS ok FROM ' . DB_PREFIX . 'voting_choice c JOIN ' . DB_PREFIX . 'voting_race r ON r.voting_race_id = c.voting_race_id
             WHERE r.voting_event_id = ' . (int) $voting_event_id . ' AND c.candidate_mundane_id = ' . (int) $mundane_id . ' LIMIT 1'
        );
    }

    public function event_id_for_race($voting_race_id)
    {
        return (int) ($this->raceRow((int) $voting_race_id)['voting_event_id'] ?? 0);
    }

    public function event_id_for_choice($voting_choice_id)
    {
        return $this->event_id_for_race((int) ($this->choiceRow((int) $voting_choice_id)['voting_race_id'] ?? 0));
    }

    public function event_id_for_ballot($voting_ballot_id)
    {
        return (int) ($this->row('SELECT voting_event_id FROM ' . DB_PREFIX . 'voting_ballot WHERE voting_ballot_id = ' . (int) $voting_ballot_id)['voting_event_id'] ?? 0);
    }

    // ════════════════════════════════════════════════════════════════════
    //                        PER-KINGDOM SWITCH
    // ════════════════════════════════════════════════════════════════════

    /** Has an ORK administrator turned online voting on for this scope's kingdom? */
    public function voting_enabled($scope_type, $scope_id)
    {
        $kingdom_id = $this->kingdomOf($scope_type, (int) $scope_id);
        $row = $this->row('SELECT enabled FROM ' . DB_PREFIX . "voting_kingdom WHERE kingdom_id = $kingdom_id");
        return $row !== null && (int) $row['enabled'] === 1;
    }

    public function SetKingdomVoting($request)
    {
        $actor = $this->actor($request);
        if (!$this->user_is_admin($actor)) {
            return $this->denied('Only an ORK administrator can turn online voting on or off for a kingdom.');
        }
        $kingdom_id = (int) ($request['KingdomId'] ?? 0);
        if (!$this->row('SELECT kingdom_id FROM ' . DB_PREFIX . "kingdom WHERE kingdom_id = $kingdom_id")) {
            return $this->fault('That kingdom could not be found.');
        }
        $enabled = !empty($request['Enabled']) ? 1 : 0;
        $this->write(
            'INSERT INTO ' . DB_PREFIX . 'voting_kingdom (kingdom_id, enabled, changed_by_mundane_id, changed_at) VALUES (:k, :e, :by, :at)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), changed_by_mundane_id = VALUES(changed_by_mundane_id), changed_at = VALUES(changed_at)',
            [':k' => $kingdom_id, ':e' => $enabled, ':by' => $actor, ':at' => VotingClock::now()]
        );
        Ork3::$Lib->dangeraudit->audit(__CLASS__ . '::' . __FUNCTION__, ['KingdomId' => $kingdom_id, 'Enabled' => $enabled], 'Kingdom', $kingdom_id, null, ['voting_enabled' => $enabled]);
        return Success($enabled);
    }

    // ════════════════════════════════════════════════════════════════════
    //                        AUDIT
    // ════════════════════════════════════════════════════════════════════

    private function audit(int $event_id, string $action, ?array $detail = null, ?int $actor = null): void
    {
        $this->insert('voting_audit', [
            'voting_event_id'  => $event_id,
            'actor_mundane_id' => $actor,
            'action'           => $action,
            'detail'           => $detail !== null ? json_encode($detail) : null,
            'created_at'       => VotingClock::now(),
        ]);
    }

    /**
     * The event's history as plain sentences, newest first.
     * Only an ORK administrator sees which voter an entry is about.
     */
    public function audit_log($voting_event_id, $limit = 500, $redact_voters = false)
    {
        $event_id = (int) $voting_event_id;
        $rows = $this->rows('SELECT a.voting_audit_id, a.actor_mundane_id, a.action, a.detail, a.created_at, m.persona, m.username
            FROM ' . DB_PREFIX . 'voting_audit a LEFT JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = a.actor_mundane_id
            WHERE a.voting_event_id = $event_id ORDER BY a.created_at DESC, a.voting_audit_id DESC LIMIT " . (int) $limit);

        $people = [];
        foreach ($rows as &$row) {
            $row['data'] = json_decode((string) $row['detail'], true) ?: [];
            foreach (['voter_mundane_id', 'mundane_id', 'delegate', 'candidate_mundane_id'] as $k) {
                if (!empty($row['data'][$k])) {
                    $people[] = (int) $row['data'][$k];
                }
            }
        }
        unset($row);
        $names   = $this->namesOf($people);
        $races   = $this->racesWithChoices($event_id);
        $choices = [];
        foreach ($races as $race) {
            foreach ($race['choices'] as $c) {
                $choices[$c['id']] = $c['label'];
            }
        }

        $out = [];
        foreach ($rows as $row) {
            $by_voter = in_array($row['action'], ['ballot_cast', 'ballot_changed'], true);
            $actor = $row['actor_mundane_id'] === null ? 'The ORK (automatic)'
                : (string) ($row['persona'] ?: $row['username'] ?: 'Player #' . (int) $row['actor_mundane_id']);
            if ($by_voter && $redact_voters) {
                $actor = 'A voter';
            }
            $out[] = [
                'when'     => $row['created_at'],
                'actor'    => $actor,
                'action'   => $row['action'],
                'sentence' => $this->auditSentence($row['action'], $row['data'], $names, $races, $choices, (bool) $redact_voters),
            ];
        }
        return $out;
    }

    private function namesOf(array $ids): array
    {
        $names = [];
        if ($ids) {
            foreach ($this->rows('SELECT mundane_id, persona, username FROM ' . DB_PREFIX . 'mundane WHERE mundane_id IN (' . self::ids(array_unique($ids)) . ')') as $m) {
                $names[(int) $m['mundane_id']] = (string) ($m['persona'] ?: $m['username']);
            }
        }
        return $names;
    }

    private function auditSentence(string $action, array $d, array $names, array $races, array $choices, bool $redact): string
    {
        $person = static fn ($id) => $names[(int) $id] ?? 'player #' . (int) $id;
        $voter  = $redact ? 'a voter' : $person($d['voter_mundane_id'] ?? $d['mundane_id'] ?? 0);
        $race   = '“' . ($d['race_title'] ?? $d['title'] ?? $races[(int) ($d['race_id'] ?? 0)]['title'] ?? 'a removed race') . '”';
        $choice = static fn ($id) => $choices[(int) $id] ?? 'a removed choice';
        $label  = (string) ($d['label'] ?? '');
        $why    = trim((string) ($d['note'] ?? $d['reason'] ?? '')) !== '' ? ' Reason given: “' . trim((string) ($d['note'] ?? $d['reason'])) . '”' : '';

        switch ($action) {
            case 'event_created':
                return 'Created the event.';
            case 'event_updated':
                if (isset($d['status'])) {
                    $words = ['open' => 'Voting opened', 'closed' => 'Voting closed'];
                    return ($words[$d['status']] ?? 'Status changed to ' . $d['status']) . (!empty($d['auto']) ? ' on schedule.' : '.');
                }
                $labels = ['title' => 'title', 'description' => 'description', 'start_date' => 'opening time', 'end_date' => 'closing time',
                    'allow_provisional' => 'held-ballot setting', 'quorum_count' => 'quorum', 'quorum_fraction' => 'quorum'];
                $changed = array_unique(array_map(static fn ($k) => $labels[$k] ?? $k, array_keys($d)));
                $extra = '';
                foreach (['start_date', 'end_date'] as $k) {
                    if (isset($d[$k])) {
                        $extra .= ' The ' . $labels[$k] . ' is now ' . VotingClock::label($d[$k]['to']) . ' (was ' . VotingClock::label($d[$k]['from']) . ').';
                    }
                }
                return 'Changed the ' . implode(', ', $changed) . '.' . $extra;
            case 'event_ready':
                return 'Marked the ballot ready to open on schedule.';
            case 'event_not_ready':
                return 'The ballot is no longer marked ready' . (!empty($d['because_edited']) ? ', because it was edited.' : '.');
            case 'event_reopened':
                return 'Paused voting to edit the ballot.';
            case 'event_resumed_keep':
                return 'Resumed voting and kept every vote.';
            case 'event_resumed_discard':
                $titles = array_map(static fn ($id) => '“' . ($races[(int) $id]['title'] ?? 'a removed race') . '”', $d['impacted_races'] ?? []);
                return 'Resumed voting. Votes were cleared in ' . implode(', ', $titles) . ' and those voters were asked to vote there again.';
            case 'event_cancelled':
                return 'Cancelled the event.' . $why;
            case 'race_created':
                return 'Added ' . $race . ' to the ballot.';
            case 'race_removed':
                return 'Removed ' . $race . ' from the ballot' . (!empty($d['ballots']) ? ', with the votes on ' . self::plural((int) $d['ballots'], 'ballot') : '') . '.';
            case 'race_wording_edited':
                $now   = '“' . ($races[(int) ($d['race_id'] ?? 0)]['title'] ?? 'a removed race') . '”';
                $parts = array_filter([
                    isset($d['title']) ? 'Renamed “' . $d['title']['from'] . '” to “' . $d['title']['to'] . '”' : null,
                    isset($d['rationale']) ? 'Changed the description of ' . $now : null,
                ]);
                return implode('. ', $parts) . '.';
            case 'race_settings_edited':
                return 'Changed how ' . $race . ' is voted on or counted.';
            case 'candidate_added':
            case 'option_added':
                return 'Added ' . ($label !== '' ? $label : 'a choice') . ' to ' . $race . '.';
            case 'candidate_removed':
                return 'Removed ' . $label . ' from ' . $race . '.';
            case 'candidate_withdrawn':
                return 'Withdrew ' . $label . ' from ' . $race . '.';
            case 'candidate_restored':
                return 'Put ' . $label . ' back into ' . $race . '.';
            case 'choice_label_edited':
                return 'Renamed “' . ($d['from'] ?? '') . '” to “' . ($d['to'] ?? '') . '” in ' . $race . '.';
            case 'ballot_cast':
                return 'Cast a ballot' . (!empty($d['is_provisional']) ? ', held until dues are recorded.' : '.');
            case 'ballot_changed':
                return 'Changed their ballot.';
            case 'ballot_runner_entered':
                return 'Entered a paper ballot for ' . $voter . '.' . $why;
            case 'ballot_replaced_by_paper':
                return 'Entered a paper ballot for ' . $voter . ', replacing ' . (!empty($d['replaced_online_ballot']) ? 'the one they cast online.' : 'an earlier paper ballot.') . $why;
            case 'ballot_eligibility_attested':
                return 'Confirmed that ' . $voter . ' is eligible although the ORK could not.' . $why;
            case 'provisional_released_runner':
                return 'Counted a held ballot' . ($redact ? '' : ' from ' . $voter) . '.' . $why;
            case 'provisional_released_system':
                return 'A held ballot' . ($redact ? '' : ' from ' . $voter) . ' was counted: the voter became eligible.';
            case 'provisional_rejected':
                return 'Decided not to count a held ballot' . ($redact ? '' : ' from ' . $voter) . '.' . $why;
            case 'provisional_review_finished':
                return 'Finished reviewing held ballots' . (!empty($d['left']) ? '; ' . self::plural((int) $d['left'], 'ballot was', 'ballots were') . ' left uncounted.' : '.');
            case 'tie_resolved':
                if (!empty($d['eliminated'])) {
                    return 'Broke a last-place tie in ' . $race . ' (round ' . (int) ($d['round'] ?? 0) . '): ' . $choice($d['eliminated']) . ' was removed.' . $why;
                }
                if (!empty($d['outcome'])) {
                    return 'Broke a tie in ' . $race . ': it ' . ($d['outcome'] === 'pass' ? 'passes' : 'fails') . '.' . $why;
                }
                return 'Broke a tie in ' . $race . ' in favor of ' . $choice($d['winner'] ?? 0) . '.' . $why;
            case 'no_majority_resolved':
                return (($d['resolution'] ?? '') === 'runoff'
                    ? 'Called a runoff for ' . $race . '.'
                    : 'Declared ' . $choice($d['winner'] ?? 0) . ' the winner of ' . $race . ' without a majority.') . $why;
            case 'resolution_undone':
                return 'Undid the decision on ' . $race . '.';
            case 'quorum_overridden':
                return 'Chose to publish although quorum was not met.' . $why;
            case 'results_published':
                return 'Published the results.';
            case 'results_unpublished':
                return 'Took the published results down.';
            case 'runner_delegated':
                return 'Made ' . $person($d['delegate'] ?? 0) . ' an election manager.';
            case 'runner_undelegated':
                return 'Removed ' . $person($d['delegate'] ?? 0) . ' as an election manager.';
            case 'admin_voter_choice_view':
                return 'Looked at how ' . $voter . ' voted.' . $why;
            case 'player_merged':
                return 'Two accounts for the same player were merged' . (!empty($d['duplicate_ballot']) ? '; only one of their two ballots counts.' : '.');
        }
        return ucfirst(str_replace('_', ' ', $action)) . '.';
    }

    // ════════════════════════════════════════════════════════════════════
    //                        BUILDING THE BALLOT
    // ════════════════════════════════════════════════════════════════════

    /** Shared checks for a change to a draft. Returns [actor, event] or a refusal array. */
    private function draftFor($request, int $event_id): array
    {
        $actor = $this->actor($request);
        $event = $actor ? $this->eventRow($event_id) : null;
        if (!$event || !$this->user_is_runner_of_event($actor, $event_id, $event)) {
            return [0, null, $this->denied()];
        }
        if ($event['status'] !== 'draft') {
            return [$actor, null, $this->fault($event['status'] === 'open'
                ? 'Voting is open. Pause voting before editing the ballot.'
                : 'The ballot can no longer be edited.', 'not_draft')];
        }
        return [$actor, $event, null];
    }

    /** Any edit takes the "ready" mark off, so a half-finished change never opens by itself. */
    private function unready(array $event, int $actor): void
    {
        if ($event['ready_at'] !== null) {
            $this->update('voting_event', 'voting_event_id', (int) $event['voting_event_id'], ['ready_at' => null, 'ready_by_mundane_id' => null]);
            $this->audit((int) $event['voting_event_id'], 'event_not_ready', ['because_edited' => 1], $actor);
        }
    }

    /**
     * Read and check the event form. Returns [columns, field errors]; only the
     * fields present in the request are read, except when $all is true (create).
     */
    private function readEventForm(array $request, bool $all, ?array $current = null): array
    {
        $values = $errors = [];
        if ($all || array_key_exists('Title', $request)) {
            $values['title'] = self::text($request['Title'] ?? '', 1000);
            if ($problem = self::textProblem($values['title'], 'a title')) {
                $errors['Title'] = $problem;
            }
        }
        if ($all || array_key_exists('Description', $request)) {
            $values['description'] = self::text($request['Description'] ?? '');
        }
        foreach (['StartDate' => ['start_date', 'an opening'], 'EndDate' => ['end_date', 'a closing']] as $field => [$column, $name]) {
            if ($all || array_key_exists($field, $request)) {
                $values[$column] = VotingClock::fromInput($request[$field] ?? '');
                if ($values[$column] === null) {
                    $errors[$field] = 'Enter ' . $name . ' date and time.';
                }
            }
        }
        $start = $values['start_date'] ?? $current['start_date'] ?? null;
        $end   = $values['end_date'] ?? $current['end_date'] ?? null;
        if (!isset($errors['StartDate']) && !isset($errors['EndDate']) && (isset($values['start_date']) || isset($values['end_date']))) {
            if ($end <= $start) {
                $errors['EndDate'] = 'Voting has to close after it opens.';
            } elseif ($end <= VotingClock::now()) {
                $errors['EndDate'] = 'The closing time has already passed. Pick a later one.';
            }
        }
        if ($all || array_key_exists('AllowProvisional', $request)) {
            $values['allow_provisional'] = !empty($request['AllowProvisional']) ? 1 : 0;
        }
        if (array_key_exists('QuorumType', $request)) {
            $type  = $request['QuorumType'];
            $value = trim((string) ($request['QuorumValue'] ?? ''));
            $values['quorum_count'] = 0;
            $values['quorum_fraction'] = null;
            if ($type === 'count') {
                if (!ctype_digit($value) || (int) $value < 1 || (int) $value > 1000000) {
                    $errors['QuorumValue'] = 'Enter how many ballots are needed.';
                }
                $values['quorum_count'] = (int) $value;
            } elseif ($type === 'percent') {
                if (!is_numeric($value) || (float) $value <= 0 || (float) $value > 100) {
                    $errors['QuorumValue'] = 'Enter a percentage from 1 to 100.';
                } else {
                    $values['quorum_fraction'] = number_format((float) $value / 100, 4, '.', '');
                }
            }
        }
        return [$values, $errors];
    }

    /**
     * Create an event and, in the same step, its ballot. Items is a list of
     * races, each with the fields of AddRace. An office nobody is standing for
     * is left off when it is marked Optional, so a form can offer the usual
     * offices without asking which are up. VotingMode and AllowNoneOfAbove
     * apply to every office.
     */
    public function CreateEvent($request)
    {
        $actor = $this->actor($request);
        $scope_type = $request['ScopeType'] ?? '';
        $scope_id   = (int) ($request['ScopeId'] ?? 0);
        if (!$actor || !in_array($scope_type, ['kingdom', 'park'], true) || !$this->kingdomOf($scope_type, $scope_id)
            || !$this->user_can_run_in_scope($actor, $scope_type, $scope_id)) {
            return $this->denied();
        }
        if (!$this->voting_enabled($scope_type, $scope_id)) {
            return $this->fault('Online voting is not turned on for this kingdom yet. Ask an ORK administrator to turn it on.', 'not_enabled');
        }
        [$values, $errors] = $this->readEventForm($request, true);
        if (!in_array($request['EventType'] ?? '', ['election', 'althing'], true)) {
            $errors['EventType'] = 'Choose Election or Althing.';
        }
        $races  = [];
        $shared = array_intersect_key($request, ['VotingMode' => 1, 'AllowNoneOfAbove' => 1]);
        foreach (is_array($request['Items'] ?? null) ? $request['Items'] : [] as $i => $item) {
            $item  = is_array($item) ? $item : [];
            $names = trim(self::word($item, 'Candidates') . self::word($item, 'Typed'));
            if ($names === '' && (!empty($item['Optional']) || trim(self::word($item, 'Title') . self::word($item, 'Rationale')) === '')) {
                continue;
            }
            [$race, $problems] = $this->readRace($item + $shared, $scope_type, $scope_id);
            foreach ($problems as $field => $problem) {
                $errors["Items[$i][$field]"] = $problem;
            }
            $races[] = $race;
        }
        if ($errors) {
            return $this->fault(count($errors) === 1 ? reset($errors) : 'Please fix the highlighted fields.', 'invalid', $errors);
        }
        $event_id = $this->transaction(function () use ($request, $values, $races, $scope_type, $scope_id, $actor) {
            $id = $this->insert('voting_event', $values + [
                'event_type' => $request['EventType'], 'scope_type' => $scope_type, 'scope_id' => $scope_id,
                'status' => 'draft', 'created_by_mundane_id' => $actor, 'created_at' => VotingClock::now(),
            ]);
            $this->audit($id, 'event_created', ['title' => $values['title']], $actor);
            foreach ($races as $race) {
                $this->insertRace($id, $race, $actor);
            }
            return $id;
        });
        return Success($event_id);
    }

    public function UpdateEvent($request)
    {
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        [$actor, $event, $refusal] = $this->draftFor($request, $event_id);
        if ($refusal) {
            return $refusal;
        }
        [$values, $errors] = $this->readEventForm($request, false, $event);
        if ($errors) {
            return $this->fault('Please fix the highlighted fields.', 'invalid', $errors);
        }
        // How the winner is decided, for every office at once.
        $changes = [];
        foreach ($this->racesWithChoices($event_id) as $race) {
            if ($race['race_type'] === 'position') {
                [$change, $refusal] = $this->settingsChange($race, $request);
                if ($refusal) {
                    return $refusal;
                }
                $changes[] = [$race, $change];
            }
        }
        $changes = array_filter($changes, static fn ($c) => $c[1] !== []);
        $diff = [];
        foreach ($values as $column => $new) {
            $old = $event[$column];
            $same = $column === 'quorum_fraction' ? (float) $old === (float) $new : (string) $old === (string) $new;
            if (!$same) {
                $diff[$column] = ['from' => $old, 'to' => $new];
            }
        }
        // Once voters have seen the ballot these are promises, not settings.
        if ($event['first_opened_at'] !== null) {
            $locked = array_intersect_key($diff, array_flip(['start_date', 'quorum_count', 'quorum_fraction']));
            if ($locked) {
                return $this->fault('Voting has already opened once, so the opening time and quorum can no longer change.', 'locked');
            }
        }
        if ($diff || $changes) {
            $this->transaction(function () use ($event_id, $diff, $changes, $actor, $event) {
                if ($diff) {
                    $this->update('voting_event', 'voting_event_id', $event_id, array_map(static fn ($d) => $d['to'], $diff));
                    $this->audit($event_id, 'event_updated', $diff, $actor);
                }
                foreach ($changes as [$race, $change]) {
                    $this->saveSettings($race, $change, $actor);
                }
                $this->unready($event, $actor);
            });
        }
        return Success($event_id);
    }

    /** A plain string from a form, or ''. */
    private static function word(array $request, string $field): string
    {
        return is_scalar($request[$field] ?? null) ? (string) $request[$field] : '';
    }

    /**
     * How an event's offices are decided, when they all agree: voting_mode and
     * allow_none_of_above, each null where the offices differ. The starting
     * point is that the most votes wins.
     */
    public static function officeRules(array $races): array
    {
        $rules = [];
        foreach (['voting_mode' => 'plurality', 'allow_none_of_above' => 0] as $c => $usual) {
            $seen = array_unique(array_column(array_filter($races, static fn ($r) => $r['race_type'] === 'position'), $c));
            $rules[$c] = count($seen) > 1 ? null : ($seen ? reset($seen) : $usual);
        }
        return $rules;
    }

    /**
     * Read and check one race: RaceType, Title, Rationale, VotingMode,
     * AllowNoneOfAbove, Candidates ("12,34") for an office, Options (one per
     * line) for a pick-one question. Typed is what is left in the name box, so a
     * name that was never picked from the list is not silently dropped.
     *
     * @return array{0: array, 1: array<string, string>} the race, field errors
     */
    private function readRace(array $request, string $scope_type, int $scope_id): array
    {
        $type   = self::word($request, 'RaceType');
        $title  = self::text(self::word($request, 'Title'), 1000);
        $errors = $choices = [];
        if (!in_array($type, ['position', 'yesno', 'multichoice'], true)) {
            $errors['RaceType'] = 'Choose what kind of question this is.';
        }
        if ($problem = self::textProblem($title, $type === 'position' ? 'the office' : 'the question')) {
            $errors['Title'] = $problem;
        }
        if ($type === 'position') {
            foreach (array_unique(array_filter(array_map('intval', explode(',', self::word($request, 'Candidates'))))) as $id) {
                [$name, $problem] = $this->candidate($id, $scope_type, $scope_id);
                if ($problem) {
                    $errors['Typed'] = $problem;
                }
                $choices[] = ['label' => $name, 'candidate_mundane_id' => $id];
            }
            $typed = trim(self::word($request, 'Typed'));
            if ($typed !== '') {
                $errors['Typed'] = 'Pick “' . $typed . '” from the list that appears as you type, or clear the box.';
            }
        } elseif ($type === 'yesno') {
            $choices = [['label' => 'Yes'], ['label' => 'No']];
        } elseif ($type === 'multichoice') {
            foreach (preg_split('/\R/u', self::word($request, 'Options')) ?: [] as $line) {
                $label = self::text($line, 1000);
                if ($label === '') {
                    continue;
                }
                if ($problem = self::textProblem($label, 'an option')) {
                    $errors['Options'] = $problem;
                } elseif (in_array(mb_strtolower($label), array_map('mb_strtolower', array_column($choices, 'label')), true)) {
                    $errors['Options'] = '“' . $label . '” is there twice.';
                }
                $choices[] = ['label' => $label];
            }
        }
        $mode = self::word($request, 'VotingMode') ?: 'plurality';
        if ($type === 'position' && !in_array($mode, ['plurality', 'majority', 'irv'], true)) {
            $errors['VotingMode'] = 'Choose how the winner is decided.';
        }
        return [[
            'race_type' => $type, 'title' => $title, 'rationale' => self::text(self::word($request, 'Rationale')),
            'voting_mode' => ['yesno' => 'majority', 'multichoice' => 'plurality'][$type] ?? $mode,
            'allow_none_of_above' => $type !== 'yesno' && !empty($request['AllowNoneOfAbove']) ? 1 : 0,
            'choices' => $choices,
        ], $errors];
    }

    private function insertRace(int $event_id, array $race, int $actor): int
    {
        $choices = $race['choices'];
        unset($race['choices']);
        $order = (int) ($this->row('SELECT MAX(display_order) AS n FROM ' . DB_PREFIX . "voting_race WHERE voting_event_id = $event_id")['n'] ?? 0) + 1;
        $id    = $this->insert('voting_race', $race + ['voting_event_id' => $event_id, 'display_order' => $order]);
        $this->audit($event_id, 'race_created', ['race_id' => $id, 'title' => $race['title'], 'race_type' => $race['race_type']], $actor);
        foreach ($choices as $c) {
            if ($race['race_type'] === 'yesno') {
                $this->insert('voting_choice', $c + ['voting_race_id' => $id, 'display_order' => $c['label'] === 'Yes' ? 0 : 1]);
            } else {
                $this->insertChoice($event_id, $id, $race['title'], $c['label'], $c['candidate_mundane_id'] ?? null, $actor);
            }
        }
        return $id;
    }

    /** Add a race with its candidates or options. An office follows the rules of the others unless told otherwise. */
    public function AddRace($request)
    {
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        [$actor, $event, $refusal] = $this->draftFor($request, $event_id);
        if ($refusal) {
            return $refusal;
        }
        if (($request['RaceType'] ?? '') === 'position') {
            $rules    = self::officeRules($this->racesWithChoices($event_id));
            $request += ['VotingMode' => (string) $rules['voting_mode'], 'AllowNoneOfAbove' => (int) $rules['allow_none_of_above']];
        }
        [$race, $errors] = $this->readRace($request, $event['scope_type'], (int) $event['scope_id']);
        if ($errors) {
            return $this->fault(count($errors) === 1 ? reset($errors) : 'Please fix the highlighted fields.', 'invalid', $errors);
        }
        return Success($this->transaction(function () use ($event_id, $race, $event, $actor) {
            $id = $this->insertRace($event_id, $race, $actor);
            $this->unready($event, $actor);
            return $id;
        }));
    }

    private function insertChoice(int $event_id, int $race_id, string $race_title, string $label, ?int $candidate_id, int $actor): int
    {
        $order = (int) ($this->row('SELECT MAX(display_order) AS n FROM ' . DB_PREFIX . "voting_choice WHERE voting_race_id = $race_id")['n'] ?? 0) + 1;
        $id = $this->insert('voting_choice', ['voting_race_id' => $race_id, 'candidate_mundane_id' => $candidate_id, 'label' => $label, 'display_order' => $order]);
        $this->audit($event_id, $candidate_id ? 'candidate_added' : 'option_added', array_filter([
            'race_id' => $race_id, 'race_title' => $race_title, 'voting_choice_id' => $id, 'candidate_mundane_id' => $candidate_id, 'label' => $label,
        ]), $actor);
        return $id;
    }

    private function addChoice(array $event, array $race, string $label, ?int $candidate_id, int $actor): int
    {
        return $this->transaction(function () use ($event, $race, $label, $candidate_id, $actor) {
            $id = $this->insertChoice((int) $race['voting_event_id'], (int) $race['voting_race_id'], $race['title'], $label, $candidate_id, $actor);
            $this->unready($event, $actor);
            return $id;
        });
    }

    /** Can this player stand here? [their name, why not or '']. */
    private function candidate(int $id, string $scope_type, int $scope_id): array
    {
        $player = $this->row('SELECT persona, given_name, surname, username, kingdom_id, active, suspended FROM ' . DB_PREFIX . "mundane WHERE mundane_id = $id");
        if (!$player) {
            return ['', 'Choose a player from the list.'];
        }
        $name = trim((string) $player['persona']) ?: (trim($player['given_name'] . ' ' . $player['surname']) ?: (string) $player['username']);
        $problem = '';
        if ((int) $player['active'] !== 1 || (int) $player['suspended'] === 1) {
            $problem = $name . ' is not an active player in good standing.';
        } elseif ((int) $player['kingdom_id'] !== $this->kingdomOf($scope_type, $scope_id)) {
            $problem = $name . ' is not a member of this kingdom.';
        }
        return [mb_substr($name, 0, 255), $problem];
    }

    public function AddCandidate($request)
    {
        $race = $this->raceRow((int) ($request['VotingRaceId'] ?? 0));
        [$actor, $event, $refusal] = $this->draftFor($request, (int) ($race['voting_event_id'] ?? 0));
        if ($refusal) {
            return $refusal;
        }
        if ($race['race_type'] !== 'position') {
            return $this->fault('Candidates can only be added to an office.');
        }
        $id = (int) ($request['CandidateMundaneId'] ?? 0);
        [$name, $problem] = $this->candidate($id, $event['scope_type'], (int) $event['scope_id']);
        $dupe = $problem ? null : $this->row('SELECT withdrawn_at FROM ' . DB_PREFIX . 'voting_choice WHERE voting_race_id = ' . (int) $race['voting_race_id'] . " AND candidate_mundane_id = $id");
        if ($dupe) {
            $problem = $dupe['withdrawn_at'] !== null
                ? $name . ' withdrew from this race. Use Put back instead.'
                : $name . ' is already in this race.';
        }
        if ($problem) {
            return $this->fault($problem, 'invalid', ['Candidate' => $problem]);
        }
        return Success($this->addChoice($event, $race, $name, $id, $actor));
    }

    private function optionProblem(int $race_id, string $label, int $except = 0): string
    {
        if ($problem = self::textProblem($label, 'an option')) {
            return $problem;
        }
        foreach ($this->rows('SELECT voting_choice_id, label FROM ' . DB_PREFIX . "voting_choice WHERE voting_race_id = $race_id") as $c) {
            if ((int) $c['voting_choice_id'] !== $except && mb_strtolower($c['label']) === mb_strtolower($label)) {
                return '“' . $label . '” is already an option here.';
            }
        }
        return '';
    }

    public function AddOption($request)
    {
        $race = $this->raceRow((int) ($request['VotingRaceId'] ?? 0));
        [$actor, $event, $refusal] = $this->draftFor($request, (int) ($race['voting_event_id'] ?? 0));
        if ($refusal) {
            return $refusal;
        }
        if ($race['race_type'] !== 'multichoice') {
            return $this->fault('Options can only be added to a pick-one question.');
        }
        $label = self::text($request['Label'] ?? '', 1000);
        if ($problem = $this->optionProblem((int) $race['voting_race_id'], $label)) {
            return $this->fault($problem, 'invalid', ['Label' => $problem]);
        }
        return Success($this->addChoice($event, $race, $label, null, $actor));
    }

    public function EditChoice($request)
    {
        $choice = $this->choiceRow((int) ($request['VotingChoiceId'] ?? 0));
        $race   = $this->raceRow((int) ($choice['voting_race_id'] ?? 0));
        [$actor, $event, $refusal] = $this->draftFor($request, (int) ($race['voting_event_id'] ?? 0));
        if ($refusal) {
            return $refusal;
        }
        if ($race['race_type'] !== 'multichoice') {
            return $this->fault('Only the options of a pick-one question can be renamed.');
        }
        $id    = (int) $choice['voting_choice_id'];
        $label = self::text($request['Label'] ?? '', 1000);
        if ($problem = $this->optionProblem((int) $race['voting_race_id'], $label, $id)) {
            return $this->fault($problem, 'invalid', ['Label' => $problem]);
        }
        if ($label !== $choice['label']) {
            $values = ['label' => $label];
            if ($choice['original_label'] === null && $this->ballotsIn((int) $race['voting_race_id'])) {
                $values['original_label'] = $choice['label'];
            }
            $this->transaction(function () use ($id, $values, $race, $choice, $label, $actor, $event) {
                $this->update('voting_choice', 'voting_choice_id', $id, $values);
                $this->audit((int) $race['voting_event_id'], 'choice_label_edited', ['choice_id' => $id, 'race_id' => (int) $race['voting_race_id'], 'from' => $choice['label'], 'to' => $label], $actor);
                $this->unready($event, $actor);
            });
        }
        return Success($id);
    }

    /** Take a candidate or option off the ballot: deleted before voting starts, marked withdrawn after. */
    public function RemoveChoice($request)
    {
        $choice = $this->choiceRow((int) ($request['VotingChoiceId'] ?? 0));
        $race   = $this->raceRow((int) ($choice['voting_race_id'] ?? 0));
        [$actor, $event, $refusal] = $this->draftFor($request, (int) ($race['voting_event_id'] ?? 0));
        if ($refusal) {
            return $refusal;
        }
        if ($race['race_type'] === 'yesno') {
            return $this->fault('Yes and No cannot be removed. Remove the whole question instead.');
        }
        $id = (int) $choice['voting_choice_id'];
        // Decided by whether anyone has voted in the EVENT, so this never reveals
        // whether this particular candidate has votes.
        $withdraw = (bool) $this->row('SELECT 1 AS ok FROM ' . DB_PREFIX . 'voting_active_ballot WHERE voting_event_id = ' . (int) $race['voting_event_id'] . ' LIMIT 1');
        $this->transaction(function () use ($id, $withdraw, $race, $choice, $actor, $event) {
            if ($withdraw) {
                $this->update('voting_choice', 'voting_choice_id', $id, ['withdrawn_at' => VotingClock::now(), 'withdrawn_by_mundane_id' => $actor]);
            } else {
                $this->write('DELETE FROM ' . DB_PREFIX . "voting_choice WHERE voting_choice_id = $id");
            }
            $this->audit((int) $race['voting_event_id'], $withdraw ? 'candidate_withdrawn' : 'candidate_removed', [
                'race_id' => (int) $race['voting_race_id'], 'race_title' => $race['title'], 'choice_id' => $id, 'label' => $choice['label'],
            ], $actor);
            $this->unready($event, $actor);
        });
        return Success(['withdrawn' => $withdraw ? 1 : 0]);
    }

    public function RestoreChoice($request)
    {
        $choice = $this->choiceRow((int) ($request['VotingChoiceId'] ?? 0));
        $race   = $this->raceRow((int) ($choice['voting_race_id'] ?? 0));
        [$actor, $event, $refusal] = $this->draftFor($request, (int) ($race['voting_event_id'] ?? 0));
        if ($refusal) {
            return $refusal;
        }
        $id = (int) $choice['voting_choice_id'];
        if ($choice['withdrawn_at'] !== null) {
            $this->transaction(function () use ($id, $race, $choice, $actor, $event) {
                $this->update('voting_choice', 'voting_choice_id', $id, ['withdrawn_at' => null, 'withdrawn_by_mundane_id' => null]);
                $this->audit((int) $race['voting_event_id'], 'candidate_restored', ['race_id' => (int) $race['voting_race_id'], 'race_title' => $race['title'], 'choice_id' => $id, 'label' => $choice['label']], $actor);
                $this->unready($event, $actor);
            });
        }
        return Success($id);
    }

    /** How many current ballots hold a vote in this race. */
    private function ballotsIn(int $race_id): int
    {
        return (int) $this->row('SELECT COUNT(DISTINCT v.voting_ballot_id) AS n FROM ' . DB_PREFIX . 'voting_vote v
            JOIN ' . DB_PREFIX . "voting_active_ballot ab ON ab.voting_ballot_id = v.voting_ballot_id WHERE v.voting_race_id = $race_id")['n'];
    }

    /** Change a race's wording and, until someone has voted in it, how it is decided. */
    public function EditRace($request)
    {
        $race = $this->raceRow((int) ($request['VotingRaceId'] ?? 0));
        [$actor, $event, $refusal] = $this->draftFor($request, (int) ($race['voting_event_id'] ?? 0));
        if ($refusal) {
            return $refusal;
        }
        $race_id = (int) $race['voting_race_id'];
        $title   = array_key_exists('Title', $request) && $request['Title'] !== null ? self::text($request['Title'], 1000) : $race['title'];
        $why     = array_key_exists('Rationale', $request) && $request['Rationale'] !== null ? self::text($request['Rationale']) : (string) $race['rationale'];
        if ($problem = self::textProblem($title, $race['race_type'] === 'position' ? 'the office' : 'the question')) {
            return $this->fault($problem, 'invalid', ['Title' => $problem]);
        }
        [$change, $refusal] = $this->settingsChange($race, $request);
        if ($refusal) {
            return $refusal;
        }
        $voted = $this->ballotsIn($race_id) > 0;
        $values = $diff = [];
        foreach (['title' => $title, 'rationale' => $why] as $column => $new) {
            if ($new !== (string) $race[$column]) {
                $values[$column] = $new;
                $diff[$column]   = ['from' => (string) $race[$column], 'to' => $new];
                if ($voted && $race['original_' . $column] === null) {
                    $values['original_' . $column] = (string) $race[$column];
                }
            }
        }
        if ($values || $change) {
            $this->transaction(function () use ($race_id, $values, $change, $race, $diff, $voted, $actor, $event) {
                if ($values) {
                    $this->update('voting_race', 'voting_race_id', $race_id, $values);
                    $this->audit((int) $race['voting_event_id'], 'race_wording_edited', ['race_id' => $race_id, 'had_votes' => $voted ? 1 : 0] + $diff, $actor);
                }
                if ($change) {
                    $this->saveSettings($race, $change, $actor);
                }
                $this->unready($event, $actor);
            });
        }
        return Success($race_id);
    }

    /** What VotingMode and AllowNoneOfAbove would change in a race: [column => from/to, refusal or null]. */
    private function settingsChange(array $race, array $request): array
    {
        $new  = [];
        $mode = self::word($request, 'VotingMode');
        if ($mode !== '' && $race['race_type'] === 'position') {
            if (!in_array($mode, ['plurality', 'majority', 'irv'], true)) {
                return [[], $this->fault('Choose how the winner is decided.', 'invalid', ['VotingMode' => 'Choose one.'])];
            }
            $new['voting_mode'] = $mode;
        }
        if (self::word($request, 'AllowNoneOfAbove') !== '' && $race['race_type'] !== 'yesno') {
            $new['allow_none_of_above'] = !empty($request['AllowNoneOfAbove']) ? 1 : 0;
        }
        $diff = [];
        foreach ($new as $c => $value) {
            if ((string) $value !== (string) $race[$c]) {
                $diff[$c] = ['from' => $race[$c], 'to' => $value];
            }
        }
        if ($diff && $this->ballotsIn((int) $race['voting_race_id'])) {
            return [[], $this->fault('Members have already voted in “' . $race['title'] . '”, so how it is decided cannot change.', 'locked')];
        }
        return [$diff, null];
    }

    private function saveSettings(array $race, array $diff, int $actor): void
    {
        $this->update('voting_race', 'voting_race_id', (int) $race['voting_race_id'], array_map(static fn ($d) => $d['to'], $diff));
        $this->audit((int) $race['voting_event_id'], 'race_settings_edited', ['race_id' => (int) $race['voting_race_id'], 'race_title' => $race['title']] + $diff, $actor);
    }

    public function RemoveRace($request)
    {
        $race = $this->raceRow((int) ($request['VotingRaceId'] ?? 0));
        [$actor, $event, $refusal] = $this->draftFor($request, (int) ($race['voting_event_id'] ?? 0));
        if ($refusal) {
            return $refusal;
        }
        $race_id = (int) $race['voting_race_id'];
        $ballots = $this->ballotsIn($race_id);
        if ($ballots && empty($request['Confirm'])) {
            return $this->fault(self::plural($ballots, 'member has', 'members have') . ' already voted in “' . $race['title'] . '”. Removing it deletes those votes. Votes in the other races are kept.', 'confirm_required');
        }
        $this->transaction(function () use ($race_id, $race, $ballots, $actor, $event) {
            $this->write('DELETE FROM ' . DB_PREFIX . "voting_race WHERE voting_race_id = $race_id");
            $this->audit((int) $race['voting_event_id'], 'race_removed', ['race_id' => $race_id, 'title' => $race['title'], 'ballots' => $ballots], $actor);
            $this->unready($event, $actor);
        });
        return Success($race_id);
    }

    // ════════════════════════════════════════════════════════════════════
    //                        OPENING, PAUSING, CLOSING
    // ════════════════════════════════════════════════════════════════════

    /** What still has to be done before this event can open, in plain words. Empty = nothing. */
    public function open_problems($voting_event_id)
    {
        $problems = [];
        $races = $this->racesWithChoices((int) $voting_event_id);
        if (!$races) {
            $problems[] = ['race_id' => 0, 'text' => 'Add at least one race or question.'];
        }
        foreach ($races as $id => $race) {
            if (trim($race['title']) === '') {
                $problems[] = ['race_id' => $id, 'text' => 'Give every race a title.'];
            }
            $running = count(VotingTally::running($race['choices']));
            if ($race['race_type'] === 'position' && $running < 1) {
                $problems[] = ['race_id' => $id, 'text' => 'Add a candidate to “' . $race['title'] . '”, or remove it.'];
            } elseif ($race['race_type'] === 'multichoice' && $running < 2) {
                $problems[] = ['race_id' => $id, 'text' => 'Give “' . $race['title'] . '” at least two options.'];
            } elseif ($race['race_type'] === 'yesno' && $running < 2) {
                $problems[] = ['race_id' => $id, 'text' => '“' . $race['title'] . '” is missing its Yes and No. Remove it and add it again.'];
            }
        }
        return $problems;
    }

    private function openRefusal(array $event): ?array
    {
        if (!$this->voting_enabled($event['scope_type'], $event['scope_id'])) {
            return $this->fault('Online voting is not turned on for this kingdom.', 'not_enabled');
        }
        if ($event['end_date'] <= VotingClock::now()) {
            return $this->fault('The closing time has already passed. Set a later one first.', 'invalid', ['EndDate' => 'The closing time has already passed. Pick a later one.']);
        }
        $problems = $this->open_problems((int) $event['voting_event_id']);
        return $problems ? $this->fault(implode(' ', array_column($problems, 'text')), 'not_ready') : null;
    }

    /** The officer says the ballot is finished: it will open by itself at its opening time. */
    public function MarkReady($request)
    {
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        [$actor, $event, $refusal] = $this->draftFor($request, $event_id);
        if ($refusal) {
            return $refusal;
        }
        if ($event['reopened_at'] !== null) {
            return $this->fault('Voting is paused. Use Resume voting.');
        }
        $ready = !empty($request['Ready']);
        if ($ready && ($refusal = $this->openRefusal($event))) {
            return $refusal;
        }
        if ($ready !== ($event['ready_at'] !== null)) {
            $this->transaction(function () use ($event_id, $ready, $actor) {
                $this->update('voting_event', 'voting_event_id', $event_id, ['ready_at' => $ready ? VotingClock::now() : null, 'ready_by_mundane_id' => $ready ? $actor : null]);
                $this->audit($event_id, $ready ? 'event_ready' : 'event_not_ready', null, $actor);
            });
        }
        return Success($event_id);
    }

    /** Open voting now, whatever the planned opening time was. */
    public function OpenEvent($request)
    {
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        [$actor, $event, $refusal] = $this->draftFor($request, $event_id);
        if ($refusal) {
            return $refusal;
        }
        if ($event['reopened_at'] !== null) {
            return $this->fault('Voting is paused. Use Resume voting.');
        }
        if ($refusal = $this->openRefusal($event)) {
            return $refusal;
        }
        $this->openRow($event, $actor);
        return Success($event_id);
    }

    private function openRow(array $event, ?int $actor): void
    {
        $event_id = (int) $event['voting_event_id'];
        $this->transaction(function () use ($event_id, $actor) {
            $live = $this->row('SELECT status, start_date FROM ' . DB_PREFIX . "voting_event WHERE voting_event_id = $event_id FOR UPDATE");
            if (!$live || $live['status'] !== 'draft') {
                return; // someone else got here first
            }
            $now = VotingClock::now();
            $this->update('voting_event', 'voting_event_id', $event_id, [
                'status' => 'open', 'start_date' => $actor === null ? $live['start_date'] : $now, 'first_opened_at' => $actor === null ? $live['start_date'] : $now,
            ]);
            $this->rememberKinds($event_id);
            $this->audit($event_id, 'event_updated', ['status' => 'open'] + ($actor === null ? ['auto' => true] : []), $actor);
        });
    }

    /** Note each race's ballot shape at opening, to spot a race that changes shape while paused. */
    private function rememberKinds(int $event_id): void
    {
        foreach ($this->racesWithChoices($event_id) as $id => $race) {
            $this->update('voting_race', 'voting_race_id', $id, ['ballot_kind' => $race['kind']]);
        }
    }

    /** Pause voting so the ballot can be corrected. */
    public function ReopenEvent($request)
    {
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        $actor = $this->actor($request);
        $event = $this->eventRow($event_id);
        if (!$event || !$this->user_is_runner_of_event($actor, $event_id, $event)) {
            return $this->denied();
        }
        if ($event['status'] !== 'open' || $event['end_date'] <= VotingClock::now()) {
            return $this->fault('Only an election that is open can be paused.');
        }
        $ballots = $this->ballot_counts($event_id)['total'];
        if ($ballots && empty($request['Confirm'])) {
            return $this->fault(self::plural($ballots, 'member has', 'members have') . ' already voted. Nobody can vote while the ballot is being edited, and some changes may mean those members have to vote again.', 'confirm_required');
        }
        $this->transaction(function () use ($event_id, $ballots, $actor) {
            $this->update('voting_event', 'voting_event_id', $event_id, ['status' => 'draft', 'reopened_at' => VotingClock::now(), 'reopened_by_mundane_id' => $actor, 'ready_at' => null]);
            // A decision about a result belongs to that count; a changed ballot needs a new one.
            foreach ($this->rows('SELECT voting_race_id FROM ' . DB_PREFIX . "voting_race WHERE voting_event_id = $event_id") as $r) {
                $this->update('voting_race', 'voting_race_id', (int) $r['voting_race_id'], self::NO_RESOLUTION);
            }
            $this->audit($event_id, 'event_reopened', ['had_votes' => $ballots ? 1 : 0], $actor);
        });
        return Success($event_id);
    }

    private const NO_RESOLUTION = [
        'tie_resolved_winner_choice_id' => null, 'tie_resolved_outcome' => null, 'tie_resolution_note' => null, 'tie_resolution_at' => null,
        'tie_resolved_by_mundane_id' => null, 'no_majority_resolution' => null, 'no_majority_winner_choice_id' => null, 'runoff_event_id' => null,
        'no_majority_note' => null, 'no_majority_resolved_at' => null, 'no_majority_resolved_by_mundane_id' => null, 'eliminations' => null,
    ];

    /**
     * What the edits made while paused do to ballots already cast. Each impact
     * names its race and how many ballots voted in that RACE — never how many
     * chose a candidate, which would be a live result. 'forced' marks a race
     * that turned from a contest into a Yes/No question or back: its old votes
     * no longer mean anything, so they are always cleared.
     */
    public function PreviewResume($voting_event_id)
    {
        $event_id = (int) $voting_event_id;
        $event = $this->eventRow($event_id);
        $none  = ['impacts' => [], 'requires_decision' => false, 'forced_races' => [], 'choice_races' => []];
        if (!$event || $event['status'] !== 'draft' || $event['reopened_at'] === null) {
            return $none;
        }
        $added = [];
        $renamed = [];
        $reworded = [];
        foreach ($this->rows('SELECT action, detail FROM ' . DB_PREFIX . "voting_audit WHERE voting_event_id = $event_id
            AND action IN ('candidate_added','option_added','choice_label_edited','race_wording_edited')
            AND voting_audit_id > (SELECT MAX(p.voting_audit_id) FROM " . DB_PREFIX . "voting_audit p WHERE p.voting_event_id = $event_id AND p.action = 'event_reopened')") as $a) {
            $d = json_decode((string) $a['detail'], true) ?: [];
            if ($a['action'] === 'race_wording_edited') {
                $reworded[(int) ($d['race_id'] ?? 0)] = true;
            } elseif ($a['action'] === 'choice_label_edited') {
                $renamed[(int) ($d['choice_id'] ?? 0)] = true;
            } else {
                $added[(int) ($d['voting_choice_id'] ?? 0)] = true;
            }
        }
        $impacts = [];
        foreach ($this->racesWithChoices($event_id) as $race_id => $race) {
            $ballots = $this->ballotsIn($race_id);
            if (!$ballots) {
                continue;
            }
            $common = ['race_id' => $race_id, 'race_title' => $race['title'], 'ballots' => $ballots, 'forced' => false];
            if ($race['ballot_kind'] !== null && $race['ballot_kind'] !== $race['kind']) {
                $impacts[] = ['kind' => 'race_kind_changed', 'forced' => true, 'text' => $race['kind'] === 'confidence'
                    ? 'Only one candidate is left, so this is now a Yes or No vote.'
                    : 'There is now more than one candidate, so this is no longer a Yes or No vote.'] + $common;
            }
            foreach ($race['choices'] as $c) {
                if ($c['withdrawn_at'] !== null && $c['withdrawn_at'] >= $event['reopened_at']) {
                    $impacts[] = ['kind' => 'choice_withdrawn', 'text' => $c['label'] . ' was withdrawn.'] + $common;
                } elseif (isset($added[$c['id']]) && $c['withdrawn_at'] === null) {
                    $impacts[] = ['kind' => 'choice_added', 'text' => $c['label'] . ' was added after those members voted.'] + $common;
                } elseif (isset($renamed[$c['id']])) {
                    $impacts[] = ['kind' => 'choice_label_edited', 'text' => '“' . $c['original_label'] . '” was changed to “' . $c['label'] . '”.'] + $common;
                }
            }
            if (isset($reworded[$race_id])) {
                $impacts[] = ['kind' => 'race_wording_edited', 'text' => 'The wording of the question was changed.'] + $common;
            }
        }
        $forced = array_values(array_unique(array_column(array_filter($impacts, static fn ($i) => $i['forced']), 'race_id')));
        $choice = array_values(array_diff(array_unique(array_column($impacts, 'race_id')), $forced));
        return ['impacts' => $impacts, 'requires_decision' => (bool) $choice, 'forced_races' => $forced, 'choice_races' => $choice];
    }

    public function ResumeEvent($request)
    {
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        [$actor, $event, $refusal] = $this->draftFor($request, $event_id);
        if ($refusal) {
            return $refusal;
        }
        if ($event['reopened_at'] === null) {
            return $this->fault('Voting is not paused.');
        }
        if ($refusal = $this->openRefusal($event)) {
            return $refusal;
        }
        $preview  = $this->PreviewResume($event_id);
        $decision = $request['Decision'] ?? '';
        if ($preview['requires_decision'] && !in_array($decision, ['keep', 'discard'], true)) {
            return $this->fault('Choose whether to keep or clear the votes in the races that changed.', 'decision_required', ['Decision' => 'Choose one.']);
        }
        if (!$preview['requires_decision'] && $preview['forced_races'] && empty($request['Confirm'])) {
            return $this->fault('Some votes have to be cleared. Check the list and confirm.', 'confirm_required');
        }
        $clear = array_merge($preview['forced_races'], $decision === 'discard' ? $preview['choice_races'] : []);

        $this->transaction(function () use ($event_id, $clear, $preview, $actor) {
            if ($clear) {
                $in  = self::ids($clear);
                $now = VotingClock::now();
                // Remember exactly whose vote in which race was cleared, then clear it.
                $this->write('INSERT IGNORE INTO ' . DB_PREFIX . 'voting_revote (voting_event_id, voter_mundane_id, voting_race_id, created_at)
                    SELECT DISTINCT ab.voting_event_id, ab.voter_mundane_id, v.voting_race_id, :now
                    FROM ' . DB_PREFIX . 'voting_active_ballot ab JOIN ' . DB_PREFIX . "voting_vote v ON v.voting_ballot_id = ab.voting_ballot_id
                    WHERE ab.voting_event_id = $event_id AND v.voting_race_id IN ($in)", [':now' => $now]);
                $this->write('DELETE v FROM ' . DB_PREFIX . 'voting_vote v JOIN ' . DB_PREFIX . "voting_active_ballot ab ON ab.voting_ballot_id = v.voting_ballot_id
                    WHERE ab.voting_event_id = $event_id AND v.voting_race_id IN ($in)");
                $this->write('UPDATE ' . DB_PREFIX . "voting_race SET original_title = NULL, original_rationale = NULL WHERE voting_race_id IN ($in)");
                $this->write('UPDATE ' . DB_PREFIX . "voting_choice SET original_label = NULL WHERE voting_race_id IN ($in)");
            }
            $this->update('voting_event', 'voting_event_id', $event_id, ['status' => 'open', 'reopened_at' => null, 'reopened_by_mundane_id' => null]);
            $this->rememberKinds($event_id);
            $this->audit($event_id, $clear ? 'event_resumed_discard' : 'event_resumed_keep', ['impact_count' => count($preview['impacts']), 'impacted_races' => array_values($clear)], $actor);
        });
        return Success($event_id);
    }

    public function CloseEvent($request)
    {
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        $actor = $this->actor($request);
        $event = $this->eventRow($event_id);
        if (!$event || !$this->user_is_runner_of_event($actor, $event_id, $event)) {
            return $this->denied();
        }
        if ($event['status'] !== 'open') {
            return $this->fault('Voting is not open.');
        }
        if ($this->user_is_candidate_in_event($actor, $event_id)) {
            return $this->fault(self::NOT_A_CANDIDATE . ' Voting still closes by itself at the closing time.', 'candidate');
        }
        $this->closeRow($event_id, min(VotingClock::now(), $event['end_date']), $actor);
        return Success($event_id);
    }

    /** Close, then settle who was eligible. A ballot being saved at that moment finishes first. */
    private function closeRow(int $event_id, string $closed_at, ?int $actor): void
    {
        $this->transaction(function () use ($event_id, $closed_at, $actor) {
            $live = $this->row('SELECT status FROM ' . DB_PREFIX . "voting_event WHERE voting_event_id = $event_id FOR UPDATE");
            if ($live && $live['status'] === 'open') {
                $this->update('voting_event', 'voting_event_id', $event_id, ['status' => 'closed', 'closed_at' => $closed_at]);
                $this->audit($event_id, 'event_updated', ['status' => 'closed'] + ($actor === null ? ['auto' => true] : ['manual' => true]), $actor);
            }
        });
        $this->freezeElectorate($event_id);
    }

    /**
     * At close: count the held ballots whose voters qualify as of the closing
     * date, then fix the list of eligible voters. Safe to run again; if it is
     * interrupted the next visit or scheduled run finishes it.
     */
    private function freezeElectorate(int $event_id): void
    {
        $event = $this->eventRow($event_id);
        if (!$event || $event['status'] !== 'closed' || $event['electorate_frozen_at'] !== null) {
            return;
        }
        $as_of = VotingClock::dateOf($event['closed_at'] ?? $event['end_date']);
        $roll  = $this->compute_eligible_roll($event['scope_type'], $event['scope_id'], $as_of);
        $this->transaction(function () use ($event_id, $roll) {
            $live = $this->row('SELECT electorate_frozen_at FROM ' . DB_PREFIX . "voting_event WHERE voting_event_id = $event_id FOR UPDATE");
            if ($live['electorate_frozen_at'] !== null) {
                return;
            }
            $this->releaseEligible($event_id, $roll['ids']);
            $now = VotingClock::now();
            foreach (array_chunk($roll['ids'], 500) as $chunk) {
                $tuples = array_map(static fn ($id) => "($event_id, " . (int) $id . ', 1, 0, :rules, :now)', $chunk);
                $this->write(
                    'INSERT INTO ' . DB_PREFIX . 'voting_eligibility_snapshot (voting_event_id, mundane_id, eligible, was_provisional, source_rules, evaluated_at)
                     VALUES ' . implode(', ', $tuples) . '
                     ON DUPLICATE KEY UPDATE eligible = 1, source_rules = VALUES(source_rules), evaluated_at = VALUES(evaluated_at)',
                    [':rules' => json_encode($roll['rules']), ':now' => $now]
                );
            }
            $this->update('voting_event', 'voting_event_id', $event_id, ['electorate_frozen_at' => $now]);
            $this->refreshTurnout($event_id);
        });
    }

    /** Store the turnout figures, and open the results once no held ballot is undecided. */
    private function refreshTurnout(int $event_id): void
    {
        $counts   = $this->ballot_counts($event_id);
        $eligible = (int) $this->row('SELECT COUNT(*) AS n FROM (
                SELECT mundane_id FROM ' . DB_PREFIX . "voting_eligibility_snapshot WHERE voting_event_id = $event_id AND eligible = 1
                UNION
                SELECT ab.voter_mundane_id FROM " . DB_PREFIX . 'voting_active_ballot ab JOIN ' . DB_PREFIX . "voting_ballot b ON b.voting_ballot_id = ab.voting_ballot_id
                WHERE ab.voting_event_id = $event_id AND b.is_provisional = 0
            ) voters")['n'];
        $values = ['eligible_count' => $eligible, 'ballots_cast' => $counts['counted'], 'paper_ballots' => $counts['paper']];
        if ($counts['provisional'] === 0) {
            $row = $this->row('SELECT provisional_reviewed_at FROM ' . DB_PREFIX . "voting_event WHERE voting_event_id = $event_id");
            if ($row['provisional_reviewed_at'] === null) {
                $values['provisional_reviewed_at'] = VotingClock::now();
            }
        }
        $this->update('voting_event', 'voting_event_id', $event_id, $values);
    }

    /**
     * Bring every event up to date with the clock: open the ready drafts whose
     * time has come and close the open events whose time is up. Called by
     * bin/voting-sweep.php on a schedule and by every voting page, so a page is
     * right even where no schedule is set up. One indexed read when nothing is due.
     */
    public function cycle_event_status()
    {
        $now = VotingClock::now();
        $due = $this->rows('SELECT ' . self::EVENT_COLUMNS . ' FROM ' . DB_PREFIX . "voting_event
            WHERE (status = 'draft' AND ready_at IS NOT NULL AND reopened_at IS NULL AND start_date <= :a AND end_date > :b)
               OR (status = 'open' AND end_date <= :c)
               OR (status = 'closed' AND electorate_frozen_at IS NULL)", [':a' => $now, ':b' => $now, ':c' => $now]);
        $done = ['opened' => 0, 'closed' => 0];
        foreach ($due as $event) {
            $id = (int) $event['voting_event_id'];
            try {
                if ($event['status'] === 'draft') {
                    if ($this->openRefusal($event) === null) {
                        $this->openRow($event, null);
                        $done['opened']++;
                    }
                } elseif ($event['status'] === 'open') {
                    $this->closeRow($id, $event['end_date'], null);
                    $done['closed']++;
                } else {
                    $this->freezeElectorate($id);
                }
            } catch (Throwable $e) {
                error_log('Voting: event ' . $id . ' could not be brought up to date: ' . $e->getMessage());
            }
        }
        return $done;
    }

    public function DeleteEvent($request)
    {
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        [$actor, $event, $refusal] = $this->draftFor($request, $event_id);
        if ($refusal) {
            return $refusal;
        }
        if ($event['first_opened_at'] !== null) {
            return $this->fault('Voting has opened before, so this cannot be deleted. Cancel it instead; its record is kept.', 'opened');
        }
        $this->transaction(fn () => $this->deleteDraft($event_id));
        Ork3::$Lib->dangeraudit->audit(__CLASS__ . '::' . __FUNCTION__, ['VotingEventId' => $event_id], ucfirst($event['scope_type']), (int) $event['scope_id'], ['title' => $event['title']], null);
        return Success(['scope_type' => $event['scope_type'], 'scope_id' => (int) $event['scope_id']]);
    }

    private function deleteDraft(int $event_id): void
    {
        $this->write('DELETE FROM ' . DB_PREFIX . "voting_event WHERE voting_event_id = $event_id AND status = 'draft' AND first_opened_at IS NULL");
        // If it was a runoff, the race that called it needs a decision again.
        $this->write('UPDATE ' . DB_PREFIX . "voting_race SET no_majority_resolution = NULL, no_majority_note = NULL, no_majority_resolved_at = NULL,
            no_majority_resolved_by_mundane_id = NULL, runoff_event_id = NULL WHERE runoff_event_id = $event_id");
    }

    public function CancelEvent($request)
    {
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        $actor  = $this->actor($request);
        $event  = $this->eventRow($event_id);
        $reason = self::text($request['Reason'] ?? '', 2000);
        if (!$event || !$this->user_is_runner_of_event($actor, $event_id, $event)) {
            return $this->denied();
        }
        if (in_array($event['status'], ['published', 'cancelled'], true)) {
            return $this->fault($event['status'] === 'published' ? 'Take the published results down before cancelling.' : 'This is already cancelled.');
        }
        if ($this->user_is_candidate_in_event($actor, $event_id)) {
            return $this->fault(self::NOT_A_CANDIDATE, 'candidate');
        }
        if ($reason === '') {
            return $this->fault('Say why it is being cancelled. Members will see this.', 'invalid', ['Reason' => 'Say why it is being cancelled.']);
        }
        $this->transaction(function () use ($event_id, $reason, $actor) {
            $this->update('voting_event', 'voting_event_id', $event_id, ['status' => 'cancelled', 'cancelled_at' => VotingClock::now(), 'cancelled_by_mundane_id' => $actor, 'cancel_reason' => $reason, 'ready_at' => null]);
            $this->audit($event_id, 'event_cancelled', ['reason' => $reason], $actor);
        });
        return Success($event_id);
    }

    // ════════════════════════════════════════════════════════════════════
    //                        VOTING
    // ════════════════════════════════════════════════════════════════════

    /** Changes whenever the ballot does, so a page left open across an edit cannot submit. */
    public static function ballotVersion(array $races): string
    {
        $parts = [];
        foreach ($races as $race) {
            $parts[] = [(int) $race['voting_race_id'], (string) $race['title'], (string) $race['rationale'], $race['kind'] ?? VotingTally::ballotKind($race),
                array_map(static fn ($c) => [(int) $c['voting_choice_id'], (string) $c['label']], VotingTally::running($race['choices']))];
        }
        return md5((string) json_encode($parts));
    }

    /**
     * Turn a submitted ballot into vote rows. Each entry:
     *   VotingRaceId, ChoiceIds (in order, for a ranked race), IsAbstain, IsNoneOfAbove.
     * An entry with nothing chosen is a race deliberately left blank.
     *
     * @return array{0: ?array, 1: array<int, true>, 2: list<array>} refusal, races covered, rows
     */
    private function readVotes($votes, array $races): array
    {
        if (!is_array($votes)) {
            return [$this->fault('Your choices could not be read. Reload the page and try again.', 'invalid'), [], []];
        }
        $covered = [];
        $rows    = [];
        foreach ($votes as $v) {
            $race_id = is_array($v) ? (int) ($v['VotingRaceId'] ?? 0) : 0;
            $race    = $races[$race_id] ?? null;
            if (!$race || isset($covered[$race_id])) {
                return [$this->fault('This ballot has changed since you opened it. Reload the page and try again.', 'ballot_changed'), [], []];
            }
            $covered[$race_id] = true;
            $ids     = array_values(array_filter(array_map('intval', (array) ($v['ChoiceIds'] ?? []))));
            $abstain = !empty($v['IsAbstain']);
            $nota    = !empty($v['IsNoneOfAbove']);
            $where   = ' in “' . $race['title'] . '”';
            if ((int) $abstain + (int) $nota + (int) (bool) $ids > 1 || count(array_unique($ids)) !== count($ids) || (count($ids) > 1 && $race['kind'] !== 'ranked')) {
                return [$this->fault('Pick just one answer' . $where . '.', 'invalid', ['race_' . $race_id => 'Pick just one answer.']), [], []];
            }
            // In a one-candidate race "No" is stored as none-of-the-above, whatever the setting.
            $is_no_vote = $race['kind'] === 'confidence' && $race['race_type'] === 'position';
            if ($nota && !(int) $race['allow_none_of_above'] && !$is_no_vote) {
                return [$this->fault('None of the above is not an option' . $where . '.', 'invalid'), [], []];
            }
            $choices = array_column($race['choices'], null, 'id');
            foreach ($ids as $i => $id) {
                if (!isset($choices[$id])) {
                    return [$this->fault('This ballot has changed since you opened it. Reload the page and try again.', 'ballot_changed'), [], []];
                }
                if ($choices[$id]['withdrawn_at'] !== null) {
                    return [$this->fault($choices[$id]['label'] . ' has withdrawn from “' . $race['title'] . '”. Reload the page and choose again.', 'withdrawn'), [], []];
                }
                $rows[] = ['voting_race_id' => $race_id, 'voting_choice_id' => $id, 'rank' => $race['kind'] === 'ranked' ? $i + 1 : null, 'is_abstain' => 0, 'is_none_of_above' => 0];
            }
            if ($abstain || $nota) {
                $rows[] = ['voting_race_id' => $race_id, 'voting_choice_id' => null, 'rank' => null, 'is_abstain' => $abstain ? 1 : 0, 'is_none_of_above' => $nota ? 1 : 0];
            }
        }
        return [null, $covered, $rows];
    }

    /** Why a manager may not enter a paper ballot for this player, or ''. */
    private function paperVoterProblem(array $event, int $voter_id): string
    {
        $p = $this->row('SELECT persona, username, kingdom_id, park_id, active, suspended FROM ' . DB_PREFIX . "mundane WHERE mundane_id = $voter_id");
        if (!$p) {
            return 'Choose a voter from the list.';
        }
        $name = $p['persona'] ?: $p['username'];
        if ((int) $p['suspended'] === 1) {
            return $name . ' is suspended and cannot vote.';
        }
        if ((int) $p['active'] !== 1) {
            return $name . '\'s account is not active.';
        }
        $here = $event['scope_type'] === 'park'
            ? (int) $p['park_id'] === (int) $event['scope_id']
            : (int) $p['kingdom_id'] === (int) $event['scope_id'];
        return $here ? '' : $name . ' is not a member of this ' . $event['scope_type'] . '.';
    }

    /**
     * Record a ballot: a member's own, or (VoterMundaneId given and someone
     * else) a paper ballot typed in by an election manager.
     *
     * The new ballot replaces the voter's earlier one. A race missing from the
     * submission keeps its earlier vote; a race sent with nothing chosen is blank.
     */
    public function CastBallot($request)
    {
        $actor    = $this->actor($request);
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        $event    = $actor ? $this->eventRow($event_id) : null;
        if (!$event) {
            return $this->denied('Please log in and try again.');
        }
        $voter    = (int) ($request['VoterMundaneId'] ?? $actor);
        $is_paper = !empty($request['IsPaper']) || $voter !== $actor;
        $reason   = self::text($request['Reason'] ?? '', 255);
        $attested = false;

        if ($is_paper) {
            if (!$this->user_is_runner_of_event($actor, $event_id, $event)) {
                return $this->denied();
            }
            if ($this->user_is_candidate_in_event($actor, $event_id)) {
                return $this->fault(self::NOT_A_CANDIDATE, 'candidate');
            }
            if ($problem = $this->paperVoterProblem($event, $voter)) {
                return $this->fault($problem, 'invalid', ['Voter' => $problem]);
            }
            if ($reason === '') {
                return $this->fault('Say why you are entering this ballot.', 'invalid', ['Reason' => 'Say why you are entering this ballot, such as “handed in at the park”.']);
            }
        }
        if ($event['status'] !== 'open' || $event['end_date'] <= VotingClock::now()) {
            return $this->fault($event['reopened_at'] !== null
                ? 'Voting is paused while the ballot is corrected. Your ballot was not sent. Please come back shortly.'
                : 'Voting is closed. Your ballot was not sent.', 'closed');
        }

        // Worked out before the transaction: it is the slow part.
        $prior = $this->active_ballot_for_voter($event_id, $voter);
        $elig  = $this->check_eligibility_live($voter, $event['scope_type'], $event['scope_id']);
        $provisional = 0;
        if (!$elig['eligible']) {
            $was_counted = $prior && (int) $prior['is_provisional'] === 0 && $elig['reason']['code'] !== 'suspended';
            if ($was_counted) {
                $provisional = 0; // already accepted once; changing a vote never costs it
            } elseif ($is_paper && !empty($request['AttestEligibility'])) {
                $attested = true;
            } elseif ((int) $event['allow_provisional'] && $elig['provisional_possible']) {
                $provisional = 1;
            } else {
                return $this->fault(($is_paper ? 'The ORK shows this member cannot vote: ' : '') . $elig['reason']['text'], $is_paper ? 'not_eligible_paper' : 'not_eligible');
            }
        }

        try {
            return $this->transaction(function () use ($request, $event_id, $event, $voter, $actor, $is_paper, $reason, $attested, $provisional, $elig) {
                // The event row is shared with other voters but not with a close or a
                // pause, so nothing is accepted after voting ends. The voter's own row
                // makes a double tap wait its turn.
                $live = $this->row('SELECT status, end_date FROM ' . DB_PREFIX . "voting_event WHERE voting_event_id = $event_id LOCK IN SHARE MODE");
                $this->row('SELECT mundane_id FROM ' . DB_PREFIX . "mundane WHERE mundane_id = $voter FOR UPDATE");
                if ($live['status'] !== 'open' || $live['end_date'] <= VotingClock::now()) {
                    return $this->fault('Voting has just closed. Your ballot was not sent.', 'closed');
                }
                $races = $this->racesWithChoices($event_id);
                if (!empty($request['BallotVersion']) && $request['BallotVersion'] !== self::ballotVersion($races)) {
                    return $this->fault('The ballot was corrected after you opened this page. Reload it, check your choices, and submit again.', 'ballot_changed');
                }
                [$refusal, $covered, $rows] = $this->readVotes($request['Votes'] ?? null, $races);
                if ($refusal) {
                    return $refusal;
                }
                $prior = $this->row('SELECT b.voting_ballot_id, b.entered_by_runner_id FROM ' . DB_PREFIX . 'voting_active_ballot ab
                    JOIN ' . DB_PREFIX . "voting_ballot b ON b.voting_ballot_id = ab.voting_ballot_id
                    WHERE ab.voting_event_id = $event_id AND ab.voter_mundane_id = $voter FOR UPDATE");
                $prior_id     = $prior ? (int) $prior['voting_ballot_id'] : 0;
                $prior_online = $prior && $prior['entered_by_runner_id'] === null;
                if ($is_paper && $prior_online && empty($request['OverwriteConfirm'])) {
                    return $this->fault('This member already voted online. Entering this paper ballot replaces that vote, and they will be told.', 'confirm_required');
                }

                // A race that was not sent keeps its earlier vote, unless that vote can no longer count.
                if ($prior_id) {
                    foreach ($this->rows('SELECT v.voting_race_id, v.voting_choice_id, v.`rank`, v.is_abstain, v.is_none_of_above FROM ' . DB_PREFIX . 'voting_vote v
                        LEFT JOIN ' . DB_PREFIX . "voting_choice c ON c.voting_choice_id = v.voting_choice_id
                        WHERE v.voting_ballot_id = $prior_id AND (v.voting_choice_id IS NULL OR (c.voting_choice_id IS NOT NULL AND c.withdrawn_at IS NULL))
                        ORDER BY v.voting_race_id, v.`rank`") as $v) {
                        if (!isset($covered[(int) $v['voting_race_id']]) && isset($races[(int) $v['voting_race_id']])) {
                            $rows[] = $v;
                        }
                    }
                }
                if (!$rows) {
                    return $this->fault('Nothing is chosen yet. Choose at least one answer before submitting.', 'empty');
                }

                $now = VotingClock::now();
                $ballot_id = $this->insert('voting_ballot', [
                    'voting_event_id' => $event_id, 'voter_mundane_id' => $voter, 'is_provisional' => $provisional,
                    'entered_by_runner_id' => $is_paper ? $actor : null, 'entry_reason' => $is_paper ? $reason : null, 'submitted_at' => $now,
                ]);
                foreach ($rows as $v) {
                    $this->insert('voting_vote', ['voting_ballot_id' => $ballot_id] + $v);
                }
                if ($prior_id) {
                    $this->update('voting_ballot', 'voting_ballot_id', $prior_id, ['superseded_by_ballot_id' => $ballot_id]);
                }
                $this->write('INSERT INTO ' . DB_PREFIX . "voting_active_ballot (voting_event_id, voter_mundane_id, voting_ballot_id)
                    VALUES ($event_id, $voter, $ballot_id) ON DUPLICATE KEY UPDATE voting_ballot_id = VALUES(voting_ballot_id)");
                if ($covered) {
                    $this->write('DELETE FROM ' . DB_PREFIX . "voting_revote WHERE voting_event_id = $event_id AND voter_mundane_id = $voter
                        AND voting_race_id IN (" . self::ids(array_keys($covered)) . ')');
                }

                if ($is_paper) {
                    $detail = ['voter_mundane_id' => $voter, 'reason' => $reason];
                    if ($prior_id) {
                        $this->audit($event_id, 'ballot_replaced_by_paper', $detail + ['replaced_online_ballot' => $prior_online ? 1 : 0], $actor);
                    } else {
                        $this->audit($event_id, 'ballot_runner_entered', $detail, $actor);
                    }
                    if ($attested) {
                        $this->audit($event_id, 'ballot_eligibility_attested', $detail + ['shown_as' => $elig['reason']['code']], $actor);
                    }
                } else {
                    $this->audit($event_id, $prior_id ? 'ballot_changed' : 'ballot_cast', ['is_provisional' => $provisional], $actor);
                }
                return Success(['voting_ballot_id' => $ballot_id, 'is_provisional' => $provisional, 'submitted_at' => $now, 'replaced' => $prior_id ? 1 : 0]);
            });
        } catch (Throwable $e) {
            error_log('Voting: ballot for event ' . $event_id . ' was not saved: ' . $e->getMessage());
            return $this->fault('Your ballot could not be saved, so nothing was sent. Please try again.', 'save_failed');
        }
    }

    // ── Ballots held until dues are recorded ──

    /** Count the held ballots in an event whose voters are on this list. */
    private function releaseEligible(int $event_id, array $eligible_ids): int
    {
        if (!$eligible_ids) {
            return 0;
        }
        $held = $this->rows('SELECT b.voting_ballot_id, b.voter_mundane_id FROM ' . DB_PREFIX . 'voting_active_ballot ab
            JOIN ' . DB_PREFIX . "voting_ballot b ON b.voting_ballot_id = ab.voting_ballot_id
            WHERE ab.voting_event_id = $event_id AND b.is_provisional = 1 AND b.provisional_rejected_at IS NULL
              AND b.voter_mundane_id IN (" . self::ids($eligible_ids) . ')');
        foreach ($held as $b) {
            $this->update('voting_ballot', 'voting_ballot_id', (int) $b['voting_ballot_id'], ['is_provisional' => 0, 'provisional_released_at' => VotingClock::now()]);
            $this->audit($event_id, 'provisional_released_system', ['voter_mundane_id' => (int) $b['voter_mundane_id']]);
        }
        return count($held);
    }

    /**
     * Count this player's held ballots if they now qualify. Called when dues are
     * recorded (Player::AddDues) and when they next open the ORK. While voting
     * is open they are judged as of today; after it closes, as of the closing
     * date, until the held ballots have been reviewed.
     */
    public function reevaluate_provisional_for_player($mundane_id)
    {
        $mundane_id = (int) $mundane_id;
        $released = 0;
        foreach ($this->rows('SELECT DISTINCT e.voting_event_id, e.scope_type, e.scope_id, e.status, e.closed_at, e.end_date
            FROM ' . DB_PREFIX . 'voting_ballot b
            JOIN ' . DB_PREFIX . 'voting_active_ballot ab ON ab.voting_ballot_id = b.voting_ballot_id
            JOIN ' . DB_PREFIX . "voting_event e ON e.voting_event_id = b.voting_event_id
            WHERE b.voter_mundane_id = $mundane_id AND b.is_provisional = 1 AND b.superseded_by_ballot_id IS NULL AND b.provisional_rejected_at IS NULL
              AND (e.status IN ('open','draft') OR (e.status = 'closed' AND e.provisional_reviewed_at IS NULL))") as $e) {
            $id    = (int) $e['voting_event_id'];
            $as_of = $e['status'] === 'closed' ? VotingClock::dateOf($e['closed_at'] ?? $e['end_date']) : null;
            if (!$this->check_eligibility_live($mundane_id, $e['scope_type'], $e['scope_id'], $as_of)['eligible']) {
                continue;
            }
            $released += $this->transaction(function () use ($id, $mundane_id, $e) {
                $live = $this->row('SELECT status, provisional_reviewed_at FROM ' . DB_PREFIX . "voting_event WHERE voting_event_id = $id FOR UPDATE");
                if ($live['status'] !== $e['status'] || $live['provisional_reviewed_at'] !== null) {
                    return 0;
                }
                $n = $this->releaseEligible($id, [$mundane_id]);
                if ($live['status'] === 'closed') {
                    $this->refreshTurnout($id);
                }
                return $n;
            });
        }
        return $released;
    }

    /** A manager decides one held ballot: Count = 1 counts it, 0 leaves it out (only after closing). */
    public function DecideProvisional($request)
    {
        $ballot_id = (int) ($request['VotingBallotId'] ?? 0);
        $event_id  = $this->event_id_for_ballot($ballot_id);
        $actor = $this->actor($request);
        $event = $this->eventRow($event_id);
        if (!$event || !$this->user_is_runner_of_event($actor, $event_id, $event)) {
            return $this->denied();
        }
        if ($this->user_is_candidate_in_event($actor, $event_id)) {
            return $this->fault(self::NOT_A_CANDIDATE, 'candidate');
        }
        $count  = !empty($request['Count']);
        $reason = self::text($request['Reason'] ?? '', 1000);
        if ($reason === '') {
            return $this->fault('Say why.', 'invalid', ['Reason' => 'Say why. This is kept in the event\'s history.']);
        }
        return $this->transaction(function () use ($event_id, $ballot_id, $count, $reason, $actor) {
            $live = $this->row('SELECT status, provisional_reviewed_at FROM ' . DB_PREFIX . "voting_event WHERE voting_event_id = $event_id FOR UPDATE");
            if ($live['provisional_reviewed_at'] !== null || !in_array($live['status'], ['open', 'closed'], true)) {
                return $this->fault('Held ballots have already been reviewed, and results may have been seen, so this can no longer change.', 'reviewed');
            }
            if (!$count && $live['status'] === 'open') {
                return $this->fault('Wait until voting closes. This member still has time to pay their dues.');
            }
            $ballot = $this->row('SELECT b.voter_mundane_id, b.is_provisional, b.provisional_rejected_at FROM ' . DB_PREFIX . 'voting_active_ballot ab
                JOIN ' . DB_PREFIX . "voting_ballot b ON b.voting_ballot_id = ab.voting_ballot_id WHERE b.voting_ballot_id = $ballot_id");
            if (!$ballot || (int) $ballot['is_provisional'] !== 1 || $ballot['provisional_rejected_at'] !== null) {
                return $this->fault('This ballot is no longer waiting for a decision.', 'gone');
            }
            $now = VotingClock::now();
            $this->update('voting_ballot', 'voting_ballot_id', $ballot_id, $count
                ? ['is_provisional' => 0, 'provisional_released_at' => $now, 'provisional_released_by_mundane_id' => $actor]
                : ['provisional_rejected_at' => $now, 'provisional_released_by_mundane_id' => $actor]);
            $this->audit($event_id, $count ? 'provisional_released_runner' : 'provisional_rejected', ['voter_mundane_id' => (int) $ballot['voter_mundane_id'], 'reason' => $reason], $actor);
            if ($live['status'] === 'closed') {
                $this->refreshTurnout($event_id);
            }
            return Success($event_id);
        });
    }

    /** Leave every still-undecided held ballot out and unlock the results. */
    public function FinishProvisionalReview($request)
    {
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        $actor = $this->actor($request);
        $event = $this->eventRow($event_id);
        if (!$event || !$this->user_is_runner_of_event($actor, $event_id, $event)) {
            return $this->denied();
        }
        if ($this->user_is_candidate_in_event($actor, $event_id)) {
            return $this->fault(self::NOT_A_CANDIDATE, 'candidate');
        }
        if ($event['status'] !== 'closed' || $event['electorate_frozen_at'] === null) {
            return $this->fault('Voting has to close first.');
        }
        $this->transaction(function () use ($event_id, $actor) {
            $this->row('SELECT voting_event_id FROM ' . DB_PREFIX . "voting_event WHERE voting_event_id = $event_id FOR UPDATE");
            $left = $this->ballot_counts($event_id)['provisional'];
            $this->write('UPDATE ' . DB_PREFIX . 'voting_ballot b JOIN ' . DB_PREFIX . "voting_active_ballot ab ON ab.voting_ballot_id = b.voting_ballot_id
                SET b.provisional_rejected_at = :now, b.provisional_released_by_mundane_id = :by
                WHERE ab.voting_event_id = $event_id AND b.is_provisional = 1 AND b.provisional_rejected_at IS NULL", [':now' => VotingClock::now(), ':by' => $actor]);
            $this->audit($event_id, 'provisional_review_finished', ['left' => $left], $actor);
            $this->refreshTurnout($event_id);
        });
        return Success($event_id);
    }

    // ── Paper ballots ──

    /** What the paper ballot form needs to know about one voter. */
    public function paper_voter($voting_event_id, $voter_mundane_id)
    {
        $event = $this->eventRow((int) $voting_event_id);
        if (!$event) {
            return ['problem' => 'That event could not be found.'];
        }
        $voter = (int) $voter_mundane_id;
        if ($problem = $this->paperVoterProblem($event, $voter)) {
            return ['problem' => $problem];
        }
        $elig  = $this->check_eligibility_live($voter, $event['scope_type'], $event['scope_id']);
        $prior = $this->active_ballot_for_voter((int) $voting_event_id, $voter);
        return [
            'problem'     => '',
            'eligible'    => $elig['eligible'],
            'reason'      => $elig['reason']['text'],
            'can_hold'    => $elig['provisional_possible'] && (int) $event['allow_provisional'] === 1,
            'voted'       => $prior ? ($prior['entered_by_runner_id'] === null ? 'online' : 'paper') : '',
            'was_counted' => $prior && (int) $prior['is_provisional'] === 0,
        ];
    }

    public function external_ballots_roster($voting_event_id)
    {
        return $this->rows('SELECT b.voter_mundane_id, b.submitted_at, b.entry_reason, b.is_provisional, b.provisional_rejected_at,
                COALESCE(NULLIF(v.persona, \'\'), v.username) AS voter_name, COALESCE(NULLIF(r.persona, \'\'), r.username) AS entered_by_name,
                EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'voting_ballot o WHERE o.superseded_by_ballot_id = b.voting_ballot_id AND o.entered_by_runner_id IS NULL) AS replaced_online
            FROM ' . DB_PREFIX . 'voting_active_ballot ab
            JOIN ' . DB_PREFIX . 'voting_ballot b ON b.voting_ballot_id = ab.voting_ballot_id
            LEFT JOIN ' . DB_PREFIX . 'mundane v ON v.mundane_id = b.voter_mundane_id
            LEFT JOIN ' . DB_PREFIX . 'mundane r ON r.mundane_id = b.entered_by_runner_id
            WHERE ab.voting_event_id = ' . (int) $voting_event_id . ' AND b.entered_by_runner_id IS NOT NULL ORDER BY b.submitted_at DESC, b.voting_ballot_id DESC');
    }

    /** Paper ballots entered in this player's name that they have not yet been told about. */
    public function paper_replacement_notices($voter_mundane_id)
    {
        $rows = $this->rows('SELECT b.voting_ballot_id, b.voting_event_id, b.submitted_at, e.title, e.status,
                EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'voting_ballot o WHERE o.superseded_by_ballot_id = b.voting_ballot_id AND o.entered_by_runner_id IS NULL) AS replaced_online
            FROM ' . DB_PREFIX . 'voting_ballot b
            JOIN ' . DB_PREFIX . 'voting_active_ballot ab ON ab.voting_ballot_id = b.voting_ballot_id
            JOIN ' . DB_PREFIX . 'voting_event e ON e.voting_event_id = b.voting_event_id
            WHERE b.voter_mundane_id = ' . (int) $voter_mundane_id . " AND b.entered_by_runner_id IS NOT NULL AND b.entered_by_runner_id <> b.voter_mundane_id
              AND b.runner_notice_ack_at IS NULL AND e.status <> 'cancelled' ORDER BY b.submitted_at DESC");
        foreach ($rows as &$r) {
            $r['submitted_iso'] = VotingClock::iso($r['submitted_at']);
            $r['replaced_online'] = (int) $r['replaced_online'];
        }
        return $rows;
    }

    public function ack_paper_notice($voter_mundane_id, $voting_ballot_id)
    {
        $this->write('UPDATE ' . DB_PREFIX . 'voting_ballot SET runner_notice_ack_at = :now WHERE voting_ballot_id = :id AND voter_mundane_id = :voter
            AND entered_by_runner_id IS NOT NULL AND runner_notice_ack_at IS NULL', [':now' => VotingClock::now(), ':id' => (int) $voting_ballot_id, ':voter' => (int) $voter_mundane_id]);
        return true;
    }

    // ── Reading ballots ──

    public function active_ballot_for_voter($voting_event_id, $voter_mundane_id)
    {
        return $this->row('SELECT b.voting_ballot_id, b.is_provisional, b.provisional_rejected_at, b.entered_by_runner_id, b.submitted_at
            FROM ' . DB_PREFIX . 'voting_active_ballot ab JOIN ' . DB_PREFIX . 'voting_ballot b ON b.voting_ballot_id = ab.voting_ballot_id
            WHERE ab.voting_event_id = ' . (int) $voting_event_id . ' AND ab.voter_mundane_id = ' . (int) $voter_mundane_id);
    }

    /** The votes on one ballot by race: ['choice_ids' => [in order], 'is_abstain', 'is_none_of_above']. */
    public function active_ballot_votes($voting_ballot_id)
    {
        $out = [];
        foreach ($this->rows('SELECT voting_race_id, voting_choice_id, is_abstain, is_none_of_above FROM ' . DB_PREFIX . 'voting_vote
            WHERE voting_ballot_id = ' . (int) $voting_ballot_id . ' ORDER BY voting_race_id, `rank`, voting_vote_id') as $v) {
            $race = (int) $v['voting_race_id'];
            $out[$race] ??= ['choice_ids' => [], 'is_abstain' => 0, 'is_none_of_above' => 0];
            $out[$race]['is_abstain']       |= (int) $v['is_abstain'];
            $out[$race]['is_none_of_above'] |= (int) $v['is_none_of_above'];
            if ($v['voting_choice_id'] !== null) {
                $out[$race]['choice_ids'][] = (int) $v['voting_choice_id'];
            }
        }
        return $out;
    }

    /** Races where this voter's vote was cleared by a correction and not yet cast again. */
    public function pending_revote_race_ids($voting_event_id, $voter_mundane_id)
    {
        return array_map('intval', array_column($this->rows('SELECT voting_race_id FROM ' . DB_PREFIX . 'voting_revote
            WHERE voting_event_id = ' . (int) $voting_event_id . ' AND voter_mundane_id = ' . (int) $voter_mundane_id), 'voting_race_id'));
    }

    public function ballot_counts($voting_event_id)
    {
        $r = $this->row('SELECT COUNT(*) AS total, SUM(b.is_provisional = 0) AS counted,
                SUM(b.is_provisional = 1 AND b.provisional_rejected_at IS NULL) AS provisional,
                SUM(b.provisional_rejected_at IS NOT NULL AND b.is_provisional = 1) AS rejected,
                SUM(b.is_provisional = 0 AND b.entered_by_runner_id IS NOT NULL) AS paper
            FROM ' . DB_PREFIX . 'voting_active_ballot ab JOIN ' . DB_PREFIX . 'voting_ballot b ON b.voting_ballot_id = ab.voting_ballot_id
            WHERE ab.voting_event_id = ' . (int) $voting_event_id);
        return array_map('intval', $r);
    }

    /** Ballots waiting for dues, with why each one is held. */
    public function provisional_ballots($voting_event_id)
    {
        $event = $this->eventRow((int) $voting_event_id);
        $rows  = $this->rows('SELECT b.voting_ballot_id, b.voter_mundane_id, b.submitted_at, COALESCE(NULLIF(m.persona, \'\'), m.username) AS voter_name, p.name AS park_name
            FROM ' . DB_PREFIX . 'voting_active_ballot ab
            JOIN ' . DB_PREFIX . 'voting_ballot b ON b.voting_ballot_id = ab.voting_ballot_id
            LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = b.voter_mundane_id
            LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id
            WHERE ab.voting_event_id = ' . (int) $voting_event_id . ' AND b.is_provisional = 1 AND b.provisional_rejected_at IS NULL ORDER BY b.submitted_at, b.voting_ballot_id');
        if ($rows) {
            $as_of  = $event['closed_at'] !== null ? VotingClock::dateOf($event['closed_at']) : null;
            foreach ($rows as &$r) {
                $r['why'] = $this->check_eligibility_live((int) $r['voter_mundane_id'], $event['scope_type'], $event['scope_id'], $as_of)['reason']['code'] === 'dues'
                    ? 'No current dues recorded' : 'Does not meet the voting rules';
            }
        }
        return $rows;
    }

    /**
     * How one named member voted. ORK administrators only, and every look is
     * written to the event's history first.
     */
    public function AdminViewBallot($request)
    {
        $actor    = $this->actor($request);
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        $voter    = (int) ($request['VoterMundaneId'] ?? 0);
        $reason   = self::text($request['Reason'] ?? '', 1000);
        if (!$this->user_is_admin($actor) || !$this->eventRow($event_id)) {
            return $this->denied('Only an ORK administrator can look at a member\'s ballot.');
        }
        if ($this->user_is_candidate_in_event($actor, $event_id)) {
            return $this->fault(self::NOT_A_CANDIDATE, 'candidate');
        }
        if ($reason === '') {
            return $this->fault('Say why you need to see this ballot.', 'invalid', ['Reason' => 'Say why you need to see this ballot.']);
        }
        $this->audit($event_id, 'admin_voter_choice_view', ['voter_mundane_id' => $voter, 'reason' => $reason], $actor);
        $ballot = $this->active_ballot_for_voter($event_id, $voter);
        return Success($ballot ? $this->describeBallot($event_id, (int) $ballot['voting_ballot_id']) : []);
    }

    /** A ballot in words: [['race' => title, 'answers' => ['1. …', …] or ['Yes'], 'withdrawn' => bool], …]. */
    public function describeBallot(int $event_id, int $ballot_id): array
    {
        $votes = $this->active_ballot_votes($ballot_id);
        $out   = [];
        foreach ($this->racesWithChoices($event_id) as $race_id => $race) {
            $v = $votes[$race_id] ?? null;
            $choices = array_column($race['choices'], null, 'id');
            $answers = [];
            $withdrawn = false;
            if (!$v) {
                $answers[] = 'Left blank';
            } elseif ($v['is_abstain']) {
                $answers[] = 'Abstain';
            } elseif ($v['is_none_of_above']) {
                $answers[] = $race['kind'] === 'confidence' ? 'No' : 'None of the above';
            } else {
                foreach ($v['choice_ids'] as $i => $id) {
                    $c = $choices[$id] ?? ['label' => 'Removed choice', 'withdrawn_at' => null];
                    $label = $race['kind'] === 'confidence' && $race['race_type'] === 'position' ? 'Yes, ' . $c['label'] : $c['label'];
                    if ($c['withdrawn_at'] !== null) {
                        $label .= ' (withdrew)';
                        $withdrawn = true;
                    }
                    $answers[] = $race['kind'] === 'ranked' ? ($i + 1) . '. ' . $label : $label;
                }
            }
            $out[] = ['race_id' => $race_id, 'race' => $race['title'], 'answers' => $answers, 'withdrawn' => $withdrawn, 'blank' => !$v];
        }
        return $out;
    }

    // ════════════════════════════════════════════════════════════════════
    //                        COUNTING
    // ════════════════════════════════════════════════════════════════════

    /** The counting rules, for callers and tests that have the ballots in hand. */
    public static function tally_pure($race, $ballots)
    {
        return VotingTally::tally($race, $ballots);
    }

    /**
     * Count every race and apply the decisions officers have made. Each entry:
     *   race       the race and its choices
     *   result     VotingTally's answer
     *   final      ['winner_id', 'outcome', 'needs' => ''|'tie'|'yesno_tie'|'elimination'|'majority', 'how' => ''|'tie'|'override'|'runoff', 'note', 'runoff_event_id']
     *   headline   ['title', 'detail'] — the result in a sentence
     */
    public function tally($voting_event_id)
    {
        $event_id = (int) $voting_event_id;
        $event    = $this->eventRow($event_id);
        if (!$event) {
            return [];
        }
        $counts  = $this->ballot_counts($event_id);
        $ballots = [];
        foreach ($this->rows('SELECT v.voting_ballot_id, v.voting_race_id, v.voting_choice_id, v.`rank`, v.is_abstain, v.is_none_of_above
            FROM ' . DB_PREFIX . 'voting_vote v
            JOIN ' . DB_PREFIX . 'voting_active_ballot ab ON ab.voting_ballot_id = v.voting_ballot_id
            JOIN ' . DB_PREFIX . "voting_ballot b ON b.voting_ballot_id = v.voting_ballot_id
            WHERE ab.voting_event_id = $event_id AND b.is_provisional = 0 ORDER BY v.voting_ballot_id, v.`rank`") as $v) {
            $ballots[(int) $v['voting_race_id']][(int) $v['voting_ballot_id']]['votes'][] = [
                'choice_id' => $v['voting_choice_id'] !== null ? (int) $v['voting_choice_id'] : null,
                'rank'      => $v['rank'] !== null ? (int) $v['rank'] : null,
                'is_abstain' => (int) $v['is_abstain'], 'is_nota' => (int) $v['is_none_of_above'],
            ];
        }
        $out = [];
        foreach ($this->racesWithChoices($event_id) as $race_id => $race) {
            $race['eliminations']    = json_decode((string) ($race['eliminations'] ?? ''), true) ?: [];
            $race['ballots_total']   = $counts['counted'];
            $race['quorum_count']    = $event['quorum_count'];
            $race['quorum_fraction'] = $event['quorum_fraction'];
            $race['eligible_count']  = $event['electorate_frozen_at'] !== null ? (int) $event['eligible_count'] : null;
            $result = VotingTally::tally($race, array_values($ballots[$race_id] ?? []));
            if ($result['outcome'] === 'no_quorum' && $event['quorum_overridden_at'] !== null) {
                $result['outcome'] = $result['underlying_outcome'];
                $result['quorum']['overridden'] = true;
                $result['quorum']['note'] = (string) $event['quorum_override_note'];
            }
            $final = $this->finalResult($race, $result);
            $out[$race_id] = ['race' => $race, 'result' => $result, 'final' => $final, 'headline' => $this->headline($race, $result, $final)];
        }
        return $out;
    }

    private function finalResult(array $race, array $result): array
    {
        $final = ['winner_id' => $result['winner_choice_id'] ?? null, 'outcome' => $result['outcome'], 'needs' => '', 'how' => '', 'note' => '', 'runoff_event_id' => null];
        $is_tie = in_array($result['outcome'], self::TIES, true);
        if (!$is_tie && $result['outcome'] !== 'no_majority') {
            return $final;
        }
        if ($race['no_majority_resolution'] === 'runoff' && $race['runoff_event_id'] !== null) {
            return ['outcome' => 'runoff', 'how' => 'runoff', 'note' => (string) $race['no_majority_note'], 'runoff_event_id' => (int) $race['runoff_event_id']] + $final;
        }
        if ($result['outcome'] === 'no_majority') {
            if ($race['no_majority_resolution'] === 'override') {
                return ['outcome' => 'win', 'winner_id' => (int) $race['no_majority_winner_choice_id'], 'how' => 'override', 'note' => (string) $race['no_majority_note']] + $final;
            }
            return ['needs' => 'majority'] + $final;
        }
        if ($result['outcome'] === 'tie_at_elimination') {
            return ['needs' => 'elimination'] + $final;
        }
        if ($result['kind'] === 'confidence') {
            return in_array($race['tie_resolved_outcome'], ['pass', 'fail'], true)
                ? ['outcome' => $race['tie_resolved_outcome'], 'how' => 'tie', 'note' => (string) $race['tie_resolution_note']] + $final
                : ['needs' => 'yesno_tie'] + $final;
        }
        $picked = (int) $race['tie_resolved_winner_choice_id'];
        return $picked && in_array($picked, $result['tie'], true)
            ? ['outcome' => 'win', 'winner_id' => $picked, 'how' => 'tie', 'note' => (string) $race['tie_resolution_note']] + $final
            : ['needs' => 'tie'] + $final;
    }

    private function headline(array $race, array $r, array $final): array
    {
        $labels   = array_column($race['choices'], 'label', 'id');
        $office   = $race['race_type'] === 'position';
        $yes      = $office ? ($labels[$r['yes_choice_id'] ?? 0] ?? 'The candidate') : '';
        $names    = static fn (array $ids) => implode(count($ids) === 2 ? ' and ' : ', ', array_map(static fn ($id) => $labels[$id] ?? 'a removed choice', $ids));
        $verb     = $office ? ' wins' : ' is chosen';
        $say      = static fn ($title, $detail = '') => ['title' => $title, 'detail' => $detail];

        switch ($final['outcome']) {
            case 'no_quorum':
                return $say('Quorum was not met, so nothing was decided', $r['quorum']['turnout'] . ' voted and ' . $r['quorum']['required'] . ' were needed.');
            case 'no_candidates':
                return $say('No candidates', 'Everyone standing withdrew, so nobody was elected.');
            case 'no_votes':
                return $say('No votes were cast for anyone', 'Nothing was decided.');
            case 'none_of_above':
                return $say('None of the above', 'No ' . ($office ? 'candidate' : 'option') . ' beat “None of the above”, so ' . ($office ? 'nobody was elected.' : 'nothing was chosen.'));
            case 'runoff':
                return $say('A runoff will decide this', $r['outcome'] === 'no_majority' ? 'Nobody got more than half the votes.' : 'It was a tie.');
            case 'pass':
            case 'fail':
                $won    = $final['outcome'] === 'pass';
                $detail = $r['yes'] . ' yes, ' . $r['no'] . ' no.';
                if ($final['how'] === 'tie') {
                    $detail = 'Tied at ' . $r['yes'] . ' each. The tie was decided by an election manager.';
                }
                return $say($office ? $yes . ($won ? ' is elected' : ' is not elected') : ($won ? 'Passed' : 'Did not pass'), $detail);
            case 'win':
                $title = ($labels[$final['winner_id']] ?? 'A removed choice') . $verb;
                if ($final['how'] === 'tie') {
                    return $say($title, 'After a tie, decided by an election manager.');
                }
                if ($final['how'] === 'override') {
                    return $say($title, 'Nobody got more than half the votes. An election manager made this decision.');
                }
                if (isset($r['rounds'])) {
                    return $say($title, $r['winner_votes'] . ' of ' . $r['total_ballots'] . ' ballots after ' . self::plural(count($r['rounds']), 'round') . '.');
                }
                return $say($title, $r['counts'][$final['winner_id']] . ' of ' . (array_sum($r['counts']) + $r['nota']) . ' votes.');
            case 'tie':
            case 'tie_at_final':
                return $r['kind'] === 'confidence' ? $say('Tied', $r['yes'] . ' yes, ' . $r['no'] . ' no.') : $say('Tied: ' . $names($r['tie']));
            case 'tie_at_elimination':
                return $say('A tie for last place has to be decided', $names($r['tie']) . ' are tied in round ' . $r['tie_round'] . '. One has to go before counting can carry on.');
            case 'no_majority':
                $lead = $r['leader_choice_id'];
                return $say('Nobody got more than half the votes', ($labels[$lead] ?? '') . ' leads with ' . $r['counts'][$lead] . ' of ' . $r['denominator'] . '.');
        }
        return $say('Could not be counted');
    }

    // ── Decisions about results ──

    /** Checks shared by every decision about a closed event's results: [actor, event, refusal]. */
    private function resultsFor($request, int $event_id): array
    {
        $actor = $this->actor($request);
        $event = $actor ? $this->eventRow($event_id) : null;
        if (!$event || !$this->user_is_runner_of_event($actor, $event_id, $event)) {
            return [0, null, $this->denied()];
        }
        if ($this->user_is_candidate_in_event($actor, $event_id)) {
            return [$actor, null, $this->fault(self::NOT_A_CANDIDATE, 'candidate')];
        }
        if (!in_array($event['status'], ['closed', 'unpublished'], true)) {
            return [$actor, null, $this->fault($event['status'] === 'published' ? 'Take the published results down first.' : 'Voting has to close first.')];
        }
        if ($event['provisional_reviewed_at'] === null || $event['electorate_frozen_at'] === null) {
            return [$actor, null, $this->fault('Decide the held ballots first.', 'review_first')];
        }
        return [$actor, $event, null];
    }

    /**
     * Break a tie. WinnerChoiceId for a contest, Outcome pass|fail for a Yes/No
     * question, EliminatedChoiceId for a last-place tie in a ranked count.
     */
    public function ResolveTie($request)
    {
        $race_id = (int) ($request['VotingRaceId'] ?? 0);
        [$actor, , $refusal] = $this->resultsFor($request, $this->event_id_for_race($race_id));
        if ($refusal) {
            return $refusal;
        }
        $event_id = $this->event_id_for_race($race_id);
        $entry    = $this->tally($event_id)[$race_id];
        $needs    = $entry['final']['needs'];
        $note     = self::text($request['Note'] ?? '', 2000);
        if (!in_array($needs, ['tie', 'yesno_tie', 'elimination'], true)) {
            return $this->fault('This race does not have a tie to break.', 'no_tie');
        }
        if ($note === '') {
            return $this->fault('Say how the tie was broken.', 'invalid', ['Note' => 'Say how the tie was broken. This is published with the results.']);
        }
        $done = ['tie_resolution_note' => $note, 'tie_resolution_at' => VotingClock::now(), 'tie_resolved_by_mundane_id' => $actor];
        $log  = ['race_id' => $race_id, 'race_title' => $entry['race']['title'], 'note' => $note];
        if ($needs === 'yesno_tie') {
            $outcome = $request['Outcome'] ?? '';
            if (!in_array($outcome, ['pass', 'fail'], true)) {
                return $this->fault('Choose whether it passes or fails.', 'invalid', ['Choice' => 'Choose one.']);
            }
            $done['tie_resolved_outcome'] = $log['outcome'] = $outcome;
        } elseif ($needs === 'tie') {
            $winner = (int) ($request['WinnerChoiceId'] ?? 0);
            if (!in_array($winner, $entry['result']['tie'], true)) {
                return $this->fault('Choose one of the tied names.', 'invalid', ['Choice' => 'Choose one of the tied names.']);
            }
            $done['tie_resolved_winner_choice_id'] = $log['winner'] = $winner;
        } else {
            $out = (int) ($request['EliminatedChoiceId'] ?? 0);
            if (!in_array($out, $entry['result']['tie'], true)) {
                return $this->fault('Choose one of the tied names.', 'invalid', ['Choice' => 'Choose one of the tied names.']);
            }
            $list   = $entry['race']['eliminations'];
            $list[] = ['tied' => $entry['result']['tie'], 'eliminated' => $out, 'note' => $note];
            $done   = ['eliminations' => json_encode($list)];
            $log   += ['eliminated' => $out, 'round' => $entry['result']['tie_round']];
        }
        $this->transaction(function () use ($race_id, $event_id, $done, $log, $actor) {
            $this->update('voting_race', 'voting_race_id', $race_id, $done);
            $this->audit($event_id, 'tie_resolved', $log, $actor);
        });
        return Success($race_id);
    }

    /** Declare a winner without a majority (Resolution override), or call a runoff (runoff). */
    public function ResolveNoMajority($request)
    {
        $race_id  = (int) ($request['VotingRaceId'] ?? 0);
        $event_id = $this->event_id_for_race($race_id);
        [$actor, $event, $refusal] = $this->resultsFor($request, $event_id);
        if ($refusal) {
            return $refusal;
        }
        $entry = $this->tally($event_id)[$race_id];
        $needs = $entry['final']['needs'];
        $how   = $request['Resolution'] ?? '';
        $note  = self::text($request['Note'] ?? '', 2000);
        if (!in_array($needs, $how === 'runoff' ? ['majority', 'tie'] : ['majority'], true)) {
            return $this->fault('This race does not need that decision.', 'no_tie');
        }
        if (!in_array($how, ['override', 'runoff'], true)) {
            return $this->fault('Choose what happens next.', 'invalid');
        }
        if ($how === 'override' && $note === '') {
            return $this->fault('Say why.', 'invalid', ['Note' => 'Say why. This is published with the results.']);
        }
        $done = ['no_majority_resolution' => $how, 'no_majority_note' => $note, 'no_majority_resolved_at' => VotingClock::now(), 'no_majority_resolved_by_mundane_id' => $actor];
        $log  = ['race_id' => $race_id, 'race_title' => $entry['race']['title'], 'resolution' => $how, 'note' => $note];
        $running = array_column(VotingTally::running($entry['race']['choices']), 'id');
        if ($how === 'override') {
            $winner = (int) ($request['WinnerChoiceId'] ?? 0);
            if (!in_array($winner, $running, true)) {
                return $this->fault('Choose a candidate.', 'invalid', ['Choice' => 'Choose a candidate.']);
            }
            $done['no_majority_winner_choice_id'] = $log['winner'] = $winner;
        }
        $runoff_id = $this->transaction(function () use ($how, $entry, $event, $running, $race_id, $event_id, $done, $log, $actor) {
            if ($how === 'runoff') {
                $done['runoff_event_id'] = $this->createRunoff($event, $entry, $running, $actor);
            }
            $this->update('voting_race', 'voting_race_id', $race_id, $done);
            $this->audit($event_id, 'no_majority_resolved', $log, $actor);
            return $done['runoff_event_id'] ?? 0;
        });
        return Success(['runoff_event_id' => $runoff_id]);
    }

    /** A draft for the runoff: the tied names, or the top two, ready for its dates to be checked. */
    private function createRunoff(array $event, array $entry, array $running, int $actor): int
    {
        $race = $entry['race'];
        if (in_array($entry['result']['outcome'], self::TIES, true)) {
            $names = $entry['result']['tie'];
        } else {
            $counts = array_intersect_key($entry['result']['counts'], array_flip($running));
            arsort($counts);
            $second = array_values($counts)[1] ?? 0;
            $names  = array_keys(array_filter($counts, static fn ($n) => $n >= $second));
        }
        $now      = VotingClock::timestamp();
        $duration = strtotime($event['end_date'] . ' UTC') - strtotime($event['start_date'] . ' UTC');
        $start    = intdiv($now + 86400, 3600) * 3600;
        $runoff   = $this->insert('voting_event', [
            'event_type' => $event['event_type'], 'scope_type' => $event['scope_type'], 'scope_id' => (int) $event['scope_id'],
            'title' => mb_substr('Runoff: ' . $race['title'], 0, 255), 'description' => 'Runoff for ' . $race['title'] . ' from “' . $event['title'] . '”.',
            'start_date' => gmdate('Y-m-d H:i:s', $start), 'end_date' => gmdate('Y-m-d H:i:s', $start + max(86400, min($duration, 14 * 86400))),
            'allow_provisional' => (int) $event['allow_provisional'],
            'status' => 'draft', 'created_by_mundane_id' => $actor, 'created_at' => VotingClock::now(), 'runoff_from_race_id' => (int) $race['voting_race_id'],
        ]);
        $new_race = $this->insert('voting_race', [
            'voting_event_id' => $runoff, 'race_type' => $race['race_type'], 'voting_mode' => 'plurality', 'title' => $race['title'], 'rationale' => (string) $race['rationale'],
            'allow_none_of_above' => (int) $race['allow_none_of_above'], 'display_order' => 1,
        ]);
        $order = 0;
        foreach ($race['choices'] as $c) {
            if (in_array($c['id'], $names, true)) {
                $this->insert('voting_choice', ['voting_race_id' => $new_race, 'candidate_mundane_id' => $c['candidate_mundane_id'], 'label' => $c['label'], 'display_order' => ++$order]);
            }
        }
        $this->write('INSERT INTO ' . DB_PREFIX . "voting_runner (voting_event_id, mundane_id, created_at)
            SELECT $runoff, mundane_id, :now FROM " . DB_PREFIX . 'voting_runner WHERE voting_event_id = ' . (int) $event['voting_event_id'], [':now' => VotingClock::now()]);
        $this->audit($runoff, 'event_created', ['title' => 'Runoff: ' . $race['title'], 'runoff_from' => (int) $event['voting_event_id']], $actor);
        return $runoff;
    }

    /** Take back a decision on a race, any time before the results are published. */
    public function UndoResolution($request)
    {
        $race_id  = (int) ($request['VotingRaceId'] ?? 0);
        $event_id = $this->event_id_for_race($race_id);
        [$actor, , $refusal] = $this->resultsFor($request, $event_id);
        if ($refusal) {
            return $refusal;
        }
        $race   = $this->raceRow($race_id);
        $runoff = (int) $race['runoff_event_id'];
        if ($runoff) {
            $r = $this->eventRow($runoff);
            if ($r && $r['first_opened_at'] !== null) {
                return $this->fault('Voting in the runoff has already opened, so this decision stands.');
            }
        }
        $this->transaction(function () use ($race_id, $race, $event_id, $runoff, $actor) {
            if ($runoff) {
                $this->deleteDraft($runoff);
            }
            $this->update('voting_race', 'voting_race_id', $race_id, self::NO_RESOLUTION);
            $this->audit($event_id, 'resolution_undone', ['race_id' => $race_id, 'race_title' => $race['title']], $actor);
        });
        return Success($race_id);
    }

    /** Let the results stand although too few people voted (Override 1), or take that back (0). */
    public function OverrideQuorum($request)
    {
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        [$actor, , $refusal] = $this->resultsFor($request, $event_id);
        if ($refusal) {
            return $refusal;
        }
        $on   = !empty($request['Override']);
        $note = self::text($request['Note'] ?? '', 2000);
        if ($on && $note === '') {
            return $this->fault('Say why.', 'invalid', ['Note' => 'Say why the result should stand. This is published with the results.']);
        }
        $this->transaction(function () use ($event_id, $on, $note, $actor) {
            $this->update('voting_event', 'voting_event_id', $event_id, [
                'quorum_overridden_at' => $on ? VotingClock::now() : null, 'quorum_overridden_by_mundane_id' => $on ? $actor : null, 'quorum_override_note' => $on ? $note : null,
            ]);
            $this->audit($event_id, $on ? 'quorum_overridden' : 'resolution_undone', ['note' => $note, 'race_title' => 'quorum'], $actor);
        });
        return Success($event_id);
    }

    /** Races that still need a decision before the results can be published. */
    public static function undecided(array $tally): array
    {
        return array_filter($tally, static fn ($t) => $t['final']['needs'] !== '');
    }

    public function Publish($request)
    {
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        [$actor, $event, $refusal] = $this->resultsFor($request, $event_id);
        if ($refusal) {
            return $refusal;
        }
        $tally = $this->tally($event_id);
        if ($open = self::undecided($tally)) {
            return $this->fault('Decide these first: ' . implode(', ', array_map(static fn ($t) => $t['race']['title'], $open)) . '.', 'undecided');
        }
        $snapshot = json_encode(['tally' => array_values($tally)], JSON_INVALID_UTF8_SUBSTITUTE);
        $this->transaction(function () use ($event_id, $snapshot, $actor) {
            $this->update('voting_event', 'voting_event_id', $event_id, [
                'status' => 'published', 'published_at' => VotingClock::now(), 'published_by_mundane_id' => $actor, 'tally_snapshot' => $snapshot,
            ]);
            $this->audit($event_id, 'results_published', null, $actor);
            // Read it back: a status of "published" with no figures behind it is the one thing that must never be saved.
            $saved = $this->row('SELECT tally_snapshot FROM ' . DB_PREFIX . "voting_event WHERE voting_event_id = $event_id");
            if ($saved['tally_snapshot'] !== $snapshot) {
                throw new RuntimeException('Voting: the results were not saved in full.');
            }
        });
        return Success($event_id);
    }

    public function Unpublish($request)
    {
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        $actor = $this->actor($request);
        $event = $this->eventRow($event_id);
        // A named election manager's access ends at publication, so this is for officers.
        if (!$event || !$this->user_can_run_in_scope($actor, $event['scope_type'], (int) $event['scope_id'])) {
            return $this->denied();
        }
        if ($event['status'] !== 'published') {
            return $this->fault('These results are not published.');
        }
        if ($this->user_is_candidate_in_event($actor, $event_id)) {
            return $this->fault(self::NOT_A_CANDIDATE, 'candidate');
        }
        $this->transaction(function () use ($event_id, $actor) {
            $this->update('voting_event', 'voting_event_id', $event_id, ['status' => 'unpublished', 'published_at' => null, 'published_by_mundane_id' => null, 'tally_snapshot' => null]);
            $this->audit($event_id, 'results_unpublished', null, $actor);
        });
        return Success($event_id);
    }

    // ════════════════════════════════════════════════════════════════════
    //                        ELECTION MANAGERS
    // ════════════════════════════════════════════════════════════════════

    private function delegateChange($request, bool $add): array
    {
        $event_id = (int) ($request['VotingEventId'] ?? 0);
        $id    = (int) ($request['DelegateMundaneId'] ?? 0);
        $actor = $this->actor($request);
        $event = $this->eventRow($event_id);
        if (!$event || !$this->user_can_run_in_scope($actor, $event['scope_type'], (int) $event['scope_id'])) {
            return $this->denied('Only an officer can choose election managers.');
        }
        if (in_array($event['status'], ['published', 'cancelled'], true)) {
            return $this->fault('This event is finished.');
        }
        if ($add) {
            $p = $this->row('SELECT persona, username, active, suspended FROM ' . DB_PREFIX . "mundane WHERE mundane_id = $id");
            $problem = !$p ? 'Choose a player from the list.' : ((int) $p['active'] !== 1 || (int) $p['suspended'] === 1
                ? ($p['persona'] ?: $p['username']) . ' is not an active player in good standing.' : '');
            if ($problem) {
                return $this->fault($problem, 'invalid', ['Delegate' => $problem]);
            }
        }
        $has = (bool) $this->row('SELECT 1 AS ok FROM ' . DB_PREFIX . "voting_runner WHERE voting_event_id = $event_id AND mundane_id = $id");
        if ($has !== $add) {
            $this->transaction(function () use ($event_id, $id, $add, $actor) {
                if ($add) {
                    $this->insert('voting_runner', ['voting_event_id' => $event_id, 'mundane_id' => $id, 'created_at' => VotingClock::now()]);
                } else {
                    $this->write('DELETE FROM ' . DB_PREFIX . "voting_runner WHERE voting_event_id = $event_id AND mundane_id = $id");
                }
                $this->audit($event_id, $add ? 'runner_delegated' : 'runner_undelegated', ['delegate' => $id], $actor);
            });
        }
        return Success($id);
    }

    public function AddDelegate($request)
    {
        return $this->delegateChange($request, true);
    }

    public function RemoveDelegate($request)
    {
        return $this->delegateChange($request, false);
    }

    public function ListDelegates($voting_event_id)
    {
        return $this->rows('SELECT vr.mundane_id, COALESCE(NULLIF(m.persona, \'\'), m.username) AS name FROM ' . DB_PREFIX . 'voting_runner vr
            LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = vr.mundane_id WHERE vr.voting_event_id = ' . (int) $voting_event_id . ' ORDER BY name');
    }

    // ════════════════════════════════════════════════════════════════════
    //                        READING EVENTS
    // ════════════════════════════════════════════════════════════════════

    public function GetEvent($request)
    {
        $event = $this->eventRow((int) ($request['VotingEventId'] ?? 0));
        if (!$event) {
            return $this->fault('That election could not be found.', 'not_found');
        }
        $races = $this->racesWithChoices((int) $event['voting_event_id']);
        foreach ($races as $id => &$race) {
            $race['has_votes'] = $event['first_opened_at'] !== null && $this->ballotsIn($id) > 0;
        }
        unset($race);
        $event['races'] = array_values($races);
        $r = Success((int) $event['voting_event_id']);
        $r['Event'] = $event;
        return $r;
    }

    /** Published figures for anyone. */
    public function GetTallyPublic($request)
    {
        $event = $this->eventRow((int) ($request['VotingEventId'] ?? 0));
        if (!$event || $event['status'] !== 'published') {
            return $this->fault('These results are not published.', 'not_published');
        }
        $snapshot = json_decode((string) $this->row('SELECT tally_snapshot FROM ' . DB_PREFIX . 'voting_event WHERE voting_event_id = ' . (int) $event['voting_event_id'])['tally_snapshot'], true);
        if (!is_array($snapshot['tally'] ?? null)) {
            return $this->fault('These results could not be read.', 'not_published');
        }
        $r = Success((int) $event['voting_event_id']);
        $r['Event'] = $event;
        $r['Tally'] = $snapshot['tally'];
        return $r;
    }

    /** This event, for this logged-in member: may they vote, and what have they done so far. */
    public function voter_state($voting_event_id, $mundane_id)
    {
        $event_id = (int) $voting_event_id;
        $voter    = (int) $mundane_id;
        $event    = $this->eventRow($event_id);
        $as_of    = $event['closed_at'] !== null ? VotingClock::dateOf($event['closed_at']) : null;
        $elig     = $this->check_eligibility_live($voter, $event['scope_type'], $event['scope_id'], $as_of);
        $ballot   = $this->active_ballot_for_voter($event_id, $voter);
        return [
            'eligible'     => $elig['eligible'],
            'can_vote'     => $elig['eligible'] || ($elig['provisional_possible'] && (int) $event['allow_provisional'] === 1)
                || ($ballot && (int) $ballot['is_provisional'] === 0 && $elig['reason']['code'] !== 'suspended'),
            'will_be_held' => !$elig['eligible'] && !($ballot && (int) $ballot['is_provisional'] === 0) && $elig['provisional_possible'],
            'reason'       => $elig['reason'],
            'ballot'       => $ballot,
            'votes'        => $ballot ? $this->active_ballot_votes((int) $ballot['voting_ballot_id']) : [],
            'recorded'     => $ballot ? $this->describeBallot($event_id, (int) $ballot['voting_ballot_id']) : [],
            'pending'      => $ballot ? $this->pending_revote_race_ids($event_id, $voter) : [],
        ];
    }

    /** Events for a scope's voting page. Drafts are only listed for people who can manage them. */
    public function ListEventsForScope($request)
    {
        $scope_type = ($request['ScopeType'] ?? '') === 'park' ? 'park' : 'kingdom';
        $scope_id   = (int) ($request['ScopeId'] ?? 0);
        $viewer     = (int) ($request['ViewerId'] ?? 0);
        $officer    = $this->user_can_run_in_scope($viewer, $scope_type, $scope_id);
        $events = [];
        foreach ($this->rows('SELECT e.voting_event_id, e.event_type, e.title, e.start_date, e.end_date, e.closed_at, e.status, e.ready_at, e.reopened_at, e.published_at,
                (vr.mundane_id IS NOT NULL) AS is_delegate, (ab.voting_ballot_id IS NOT NULL) AS voted
            FROM ' . DB_PREFIX . 'voting_event e
            LEFT JOIN ' . DB_PREFIX . "voting_runner vr ON vr.voting_event_id = e.voting_event_id AND vr.mundane_id = $viewer
            LEFT JOIN " . DB_PREFIX . "voting_active_ballot ab ON ab.voting_event_id = e.voting_event_id AND ab.voter_mundane_id = $viewer
            WHERE e.scope_type = '$scope_type' AND e.scope_id = $scope_id ORDER BY e.end_date DESC, e.voting_event_id DESC") as $e) {
            $e['can_manage'] = $officer || ((int) $e['is_delegate'] === 1 && !in_array($e['status'], ['published', 'cancelled'], true));
            $paused = $e['status'] === 'draft' && $e['reopened_at'] !== null;
            if ($e['can_manage'] || $paused || !in_array($e['status'], ['draft'], true)) {
                $events[] = $e;
            }
        }
        $r = Success(count($events));
        $r['Events'] = $events;
        return $r;
    }

    /**
     * Votes open now for a member of this kingdom/park, with what the member
     * still has to do in each. $with_reasons also works out whether they may vote.
     */
    private function openVotes(int $mundane_id, int $kingdom_id, int $park_id, bool $with_reasons = false): array
    {
        $now  = VotingClock::now();
        $rows = $this->rows('SELECT e.voting_event_id, e.title, e.event_type, e.scope_type, e.scope_id, e.end_date, e.allow_provisional,
                b.voting_ballot_id, b.is_provisional
            FROM ' . DB_PREFIX . 'voting_event e
            LEFT JOIN ' . DB_PREFIX . "voting_active_ballot ab ON ab.voting_event_id = e.voting_event_id AND ab.voter_mundane_id = $mundane_id
            LEFT JOIN " . DB_PREFIX . "voting_ballot b ON b.voting_ballot_id = ab.voting_ballot_id
            WHERE e.status = 'open' AND e.end_date > :now
              AND ((e.scope_type = 'kingdom' AND e.scope_id = $kingdom_id) OR (e.scope_type = 'park' AND e.scope_id = $park_id))
            ORDER BY e.end_date", [':now' => $now]);
        $standing = [];
        foreach ($rows as &$e) {
            $id = (int) $e['voting_event_id'];
            $e['end_iso']   = VotingClock::iso($e['end_date']);
            $e['end_label'] = VotingClock::label($e['end_date']);
            $e['voted']     = $e['voting_ballot_id'] !== null ? 1 : 0;
            $e['held']      = (int) $e['is_provisional'];
            $e['pending']   = $e['voted'] ? count($this->pending_revote_race_ids($id, $mundane_id)) : 0;
            $e['withdrawn'] = $e['voted'] ? $this->rows('SELECT c.label, r.title AS race_title FROM ' . DB_PREFIX . 'voting_vote v
                JOIN ' . DB_PREFIX . 'voting_choice c ON c.voting_choice_id = v.voting_choice_id JOIN ' . DB_PREFIX . 'voting_race r ON r.voting_race_id = v.voting_race_id
                WHERE v.voting_ballot_id = ' . (int) $e['voting_ballot_id'] . ' AND c.withdrawn_at IS NOT NULL') : [];
            $e['blocked']   = '';
            if ($with_reasons && !$e['voted']) {
                $key = $e['scope_type'] . $e['scope_id'];
                $s   = $standing[$key] ??= $this->check_eligibility_live($mundane_id, $e['scope_type'], $e['scope_id']);
                if (!$s['eligible'] && !($s['provisional_possible'] && (int) $e['allow_provisional'])) {
                    $e['blocked'] = $s['reason']['text'];
                }
            }
            unset($e['voting_ballot_id'], $e['is_provisional'], $e['allow_provisional']);
        }
        return $rows;
    }

    /** Open votes for a player, wherever they belong. Backs the profile banner. */
    public function ActiveEventsForVoter($request)
    {
        $id = (int) ($request['MundaneId'] ?? 0);
        $p  = $this->row('SELECT kingdom_id, park_id FROM ' . DB_PREFIX . "mundane WHERE mundane_id = $id");
        $r  = Success();
        $r['Events'] = $p ? $this->openVotes($id, (int) $p['kingdom_id'], (int) $p['park_id'], true) : [];
        return $r;
    }

    /**
     * For the kingdom and park pages: is voting switched on here, and which
     * votes are open. A park page lists its kingdom's votes too.
     */
    public function scope_card($scope_type, $scope_id, $viewer_id)
    {
        $kingdom_id = $this->kingdomOf($scope_type, (int) $scope_id);
        $open = $this->openVotes((int) $viewer_id, $kingdom_id, $scope_type === 'park' ? (int) $scope_id : 0);
        $any  = $open || $this->row('SELECT 1 AS ok FROM ' . DB_PREFIX . "voting_event WHERE scope_type = :t AND scope_id = :i AND status IN ('open','closed','published') LIMIT 1", [':t' => $scope_type, ':i' => (int) $scope_id]);
        // Where voting is switched off and nothing has ever run, only officers see the way in: the page says how to get it turned on.
        return ['link' => $any || $this->voting_enabled($scope_type, $scope_id) || $this->user_can_run_in_scope((int) $viewer_id, $scope_type, (int) $scope_id), 'open' => $open];
    }

    /** The last election that opened here, to start a new one from. Null when there is none. */
    public function last_election($scope_type, $scope_id)
    {
        return $this->row('SELECT voting_event_id, title FROM ' . DB_PREFIX . "voting_event WHERE scope_type = :t AND scope_id = :i AND event_type = 'election'
            AND first_opened_at IS NOT NULL AND runoff_from_race_id IS NULL ORDER BY first_opened_at DESC, voting_event_id DESC LIMIT 1", [':t' => $scope_type, ':i' => (int) $scope_id]);
    }

    /**
     * Player search for the voting pages: active players of the scope's
     * kingdom, the park's own first. $members_only keeps a park to its own
     * members (paper ballots).
     */
    public function search_players_in_scope($scope_type, $scope_id, $q, $limit = 15, $members_only = false)
    {
        $scope_type = strtolower((string) $scope_type);
        $scope_id   = (int) $scope_id;
        $q = trim((string) $q);
        if (!in_array($scope_type, ['kingdom', 'park'], true) || mb_strlen($q) < 2) {
            return [];
        }
        $kingdom_id = $this->kingdomOf($scope_type, $scope_id);
        $park_id    = $scope_type === 'park' ? $scope_id : 0;
        $like       = addcslashes($q, '\\%_');
        $params     = [];
        foreach (['a', 'b', 'c', 'd'] as $k) {
            $params[':' . $k] = '%' . $like . '%';
        }
        $params[':start'] = $like . '%';
        return $this->rows('SELECT m.mundane_id, COALESCE(NULLIF(m.persona, \'\'), m.username) AS name, m.username, p.name AS park_name
            FROM ' . DB_PREFIX . 'mundane m LEFT JOIN ' . DB_PREFIX . "park p ON p.park_id = m.park_id
            WHERE m.suspended = 0 AND m.active = 1 AND m.kingdom_id = $kingdom_id" . ($members_only && $park_id ? " AND m.park_id = $park_id" : '') . "
              AND (m.persona LIKE :a OR m.given_name LIKE :b OR m.surname LIKE :c OR m.username LIKE :d)
            ORDER BY (m.park_id = $park_id) DESC, (m.persona LIKE :start) DESC, m.persona LIMIT " . (int) $limit, $params);
    }

    // ════════════════════════════════════════════════════════════════════
    //                        MERGED ACCOUNTS
    // ════════════════════════════════════════════════════════════════════

    /**
     * Two accounts are one person: move everything to the account being kept.
     * Where both voted in the same event only one ballot stays current — a
     * counted one over a held one, then the later. Called by Player::MergePlayer.
     */
    public function merge_player($from_id, $to_id)
    {
        $from = (int) $from_id;
        $to   = (int) $to_id;
        if ($from <= 0 || $to <= 0 || $from === $to) {
            return;
        }
        $this->transaction(function () use ($from, $to) {
            $both = $this->rows('SELECT a.voting_event_id, e.status, a.voting_ballot_id AS from_ballot, b.voting_ballot_id AS to_ballot,
                    fb.is_provisional AS from_held, tb.is_provisional AS to_held, fb.submitted_at AS from_at, tb.submitted_at AS to_at
                FROM ' . DB_PREFIX . 'voting_active_ballot a
                JOIN ' . DB_PREFIX . "voting_active_ballot b ON b.voting_event_id = a.voting_event_id AND b.voter_mundane_id = $to
                JOIN " . DB_PREFIX . 'voting_event e ON e.voting_event_id = a.voting_event_id
                JOIN ' . DB_PREFIX . 'voting_ballot fb ON fb.voting_ballot_id = a.voting_ballot_id
                JOIN ' . DB_PREFIX . "voting_ballot tb ON tb.voting_ballot_id = b.voting_ballot_id
                WHERE a.voter_mundane_id = $from");
            foreach ($both as $x) {
                $keep_from = [-(int) $x['from_held'], $x['from_at']] > [-(int) $x['to_held'], $x['to_at']];
                [$keep, $drop, $drop_voter] = $keep_from ? [$x['from_ballot'], $x['to_ballot'], $to] : [$x['to_ballot'], $x['from_ballot'], $from];
                $this->write('DELETE FROM ' . DB_PREFIX . 'voting_active_ballot WHERE voting_event_id = ' . (int) $x['voting_event_id'] . " AND voter_mundane_id = $drop_voter");
                $this->update('voting_ballot', 'voting_ballot_id', (int) $drop, ['superseded_by_ballot_id' => (int) $keep]);
            }
            $touched = array_column($this->rows('SELECT DISTINCT voting_event_id FROM ' . DB_PREFIX . "voting_ballot WHERE voter_mundane_id = $from"), 'voting_event_id');

            // Keyed on (event, player): move what fits, drop the duplicate that is left.
            foreach (['voting_active_ballot' => 'voter_mundane_id', 'voting_revote' => 'voter_mundane_id', 'voting_runner' => 'mundane_id', 'voting_eligibility_snapshot' => 'mundane_id'] as $table => $column) {
                $this->write('UPDATE IGNORE ' . DB_PREFIX . "$table SET $column = $to WHERE $column = $from");
                $this->write('DELETE FROM ' . DB_PREFIX . "$table WHERE $column = $from");
            }
            $columns = [
                'voting_ballot'  => ['voter_mundane_id', 'entered_by_runner_id', 'provisional_released_by_mundane_id'],
                'voting_choice'  => ['candidate_mundane_id', 'withdrawn_by_mundane_id'],
                'voting_audit'   => ['actor_mundane_id'],
                'voting_race'    => ['tie_resolved_by_mundane_id', 'no_majority_resolved_by_mundane_id'],
                'voting_event'   => ['created_by_mundane_id', 'published_by_mundane_id', 'reopened_by_mundane_id', 'quorum_overridden_by_mundane_id', 'ready_by_mundane_id', 'cancelled_by_mundane_id'],
                'voting_kingdom' => ['changed_by_mundane_id'],
            ];
            foreach ($columns as $table => $list) {
                foreach ($list as $column) {
                    $this->write('UPDATE ' . DB_PREFIX . "$table SET $column = $to WHERE $column = $from");
                }
            }
            foreach (['voter_mundane_id', 'candidate_mundane_id', 'delegate'] as $key) {
                $this->write('UPDATE ' . DB_PREFIX . "voting_audit SET detail = JSON_REPLACE(detail, '$.$key', $to) WHERE JSON_VALUE(detail, '$.$key') = '$from'");
            }
            $doubled = array_column($both, 'status', 'voting_event_id');
            foreach ($touched as $event_id) {
                $this->audit((int) $event_id, 'player_merged', ['voter_mundane_id' => $to, 'duplicate_ballot' => isset($doubled[$event_id]) ? 1 : 0]);
                if (($doubled[$event_id] ?? '') === 'closed') {
                    $this->refreshTurnout((int) $event_id);
                }
            }
        });
    }
}
