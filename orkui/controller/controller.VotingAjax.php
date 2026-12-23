<?php

/**
 * JSON actions for the voting pages.
 *
 * Replies: {status: 0, …} on success, or {status: 1, error, code, fields}.
 *   code    what the page should do next: confirm_required, decision_required,
 *           withdrawn, ballot_changed, login, token, … ('' when it is just a message)
 *   fields  field name => message, shown beside that field
 *
 * Permissions are checked by the library on every change; nothing here trusts
 * the page to have hidden a button.
 */
class Controller_VotingAjax extends Controller
{
    private const EVENT_FIELDS = ['Title', 'Description', 'StartDate', 'EndDate', 'AllowProvisional', 'QuorumType', 'QuorumValue', 'VotingMode', 'AllowNoneOfAbove'];
    /** Anything not listed must be a POST with the X-CSRF-Token header. Do not add an action that changes something. */
    private const READ_ONLY = ['banner', 'candidate_search', 'voter_search', 'eligibility_roster', 'external_ballot_form'];

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Voting');
        header('Content-Type: application/json');
        if ($this->uid() === 0) {
            $this->fail('You have been logged out. Log in again in another tab, then come back and retry. Nothing on this page has been lost.', 'login');
        }
        if (in_array(strtolower((string) $call), self::READ_ONLY, true)) {
            return;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            $this->fail('This action must be submitted as POST.');
        }
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!is_string($sent) || !hash_equals($this->_csrfToken(), $sent)) {
            http_response_code(419);
            // voting.js picks up the new token by re-reading its own page, then tries once more.
            $this->fail('This page had been open too long. Reload it and try again.', 'token');
        }
    }

    private function uid(): int
    {
        return (int) ($this->session->user_id ?? 0);
    }

    private function fail(string $message, string $code = '', array $fields = [])
    {
        echo json_encode(['status' => 1, 'error' => $message, 'code' => $code, 'fields' => (object) $fields]);
        exit;
    }

    private function ok(array $payload = [])
    {
        echo json_encode(['status' => 0] + $payload, JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /**
     * Pass the named fields to a library method and reply with its answer.
     * Values come straight from $_POST: the request object strips anything that
     * looks like a tag, which would eat "<" out of a question or a note. They
     * are escaped where they are shown.
     */
    private function run(string $method, array $ids, array $fields = [])
    {
        $request = ['Token' => $this->session->token] + $ids;
        foreach ($fields as $f) {
            if (array_key_exists($f, $_POST) && is_string($_POST[$f])) {
                $request[$f] = $_POST[$f];
            }
        }
        $this->reply($this->Voting->$method($request));
    }

    private function reply($r)
    {
        if (!is_array($r) || ($r['Status'] ?? 1) != 0) {
            $this->fail((string) ($r['Error'] ?? '') ?: 'That did not work. Please try again.', (string) ($r['Code'] ?? ''), $r['Fields'] ?? []);
        }
        $this->ok(['detail' => $r['Detail'] ?? null]);
    }

    // ── Building the ballot ──

    public function edit_event($id = null)
    {
        $this->run('UpdateEvent', ['VotingEventId' => (int) $id], self::EVENT_FIELDS);
    }

    /** Dates, settings and the ballot in one go; $scope is "Kingdom_3" or "Park_5". */
    public function create_event($scope = null)
    {
        $parsed = Model_Voting::parse_scope($scope);
        if (!$parsed) {
            $this->fail('That kingdom or park could not be found.');
        }
        $items = is_array($_POST['Items'] ?? null) ? array_slice($_POST['Items'], 0, 100, true) : [];
        $this->run('CreateEvent', ['ScopeType' => $parsed['type'], 'ScopeId' => $parsed['id'], 'Items' => $items], [...self::EVENT_FIELDS, 'EventType']);
    }

    public function add_race($id = null)
    {
        $this->run('AddRace', ['VotingEventId' => (int) $id], ['RaceType', 'Title', 'Rationale', 'Candidates', 'Typed', 'Options']);
    }

    public function edit_race($id = null)
    {
        $this->run('EditRace', ['VotingRaceId' => (int) $id], ['Title', 'Rationale', 'VotingMode', 'AllowNoneOfAbove']);
    }

    public function remove_race($id = null)
    {
        $this->run('RemoveRace', ['VotingRaceId' => (int) $id], ['Confirm']);
    }

    public function add_candidate($id = null)
    {
        $this->run('AddCandidate', ['VotingRaceId' => (int) $id], ['CandidateMundaneId']);
    }

    public function add_option($id = null)
    {
        $this->run('AddOption', ['VotingRaceId' => (int) $id], ['Label']);
    }

    public function edit_choice($id = null)
    {
        $this->run('EditChoice', ['VotingChoiceId' => (int) $id], ['Label']);
    }

    public function remove_choice($id = null)
    {
        $this->run('RemoveChoice', ['VotingChoiceId' => (int) $id]);
    }

    public function restore_choice($id = null)
    {
        $this->run('RestoreChoice', ['VotingChoiceId' => (int) $id]);
    }

    // ── Opening, pausing, closing ──

    public function mark_ready($id = null)
    {
        $this->run('MarkReady', ['VotingEventId' => (int) $id], ['Ready']);
    }

    public function open_event($id = null)
    {
        $this->run('OpenEvent', ['VotingEventId' => (int) $id]);
    }

    public function reopen_event($id = null)
    {
        $this->run('ReopenEvent', ['VotingEventId' => (int) $id], ['Confirm']);
    }

    public function resume_event($id = null)
    {
        $this->run('ResumeEvent', ['VotingEventId' => (int) $id], ['Decision', 'Confirm']);
    }

    public function close_event($id = null)
    {
        $this->run('CloseEvent', ['VotingEventId' => (int) $id]);
    }

    public function cancel_event($id = null)
    {
        $this->run('CancelEvent', ['VotingEventId' => (int) $id], ['Reason']);
    }

    public function delete_event($id = null)
    {
        $this->run('DeleteEvent', ['VotingEventId' => (int) $id]);
    }

    // ── Results ──

    public function decide_provisional($id = null)
    {
        $this->run('DecideProvisional', ['VotingBallotId' => (int) $id], ['Count', 'Reason']);
    }

    public function finish_review($id = null)
    {
        $this->run('FinishProvisionalReview', ['VotingEventId' => (int) $id]);
    }

    public function resolve_tie($id = null)
    {
        $this->run('ResolveTie', ['VotingRaceId' => (int) $id], ['WinnerChoiceId', 'EliminatedChoiceId', 'Outcome', 'Note']);
    }

    public function resolve_no_majority($id = null)
    {
        $this->run('ResolveNoMajority', ['VotingRaceId' => (int) $id], ['Resolution', 'WinnerChoiceId', 'Note']);
    }

    public function undo_resolution($id = null)
    {
        $this->run('UndoResolution', ['VotingRaceId' => (int) $id]);
    }

    public function override_quorum($id = null)
    {
        $this->run('OverrideQuorum', ['VotingEventId' => (int) $id], ['Override', 'Note']);
    }

    public function publish($id = null)
    {
        $this->run('Publish', ['VotingEventId' => (int) $id]);
    }

    public function unpublish($id = null)
    {
        $this->run('Unpublish', ['VotingEventId' => (int) $id]);
    }

    // ── People ──

    public function add_delegate($id = null)
    {
        $this->run('AddDelegate', ['VotingEventId' => (int) $id], ['DelegateMundaneId']);
    }

    public function remove_delegate($id = null)
    {
        $this->run('RemoveDelegate', ['VotingEventId' => (int) $id], ['DelegateMundaneId']);
    }

    public function set_kingdom_voting($id = null)
    {
        $this->run('SetKingdomVoting', ['KingdomId' => (int) $id], ['Enabled']);
    }

    public function view_ballot($id = null)
    {
        $this->run('AdminViewBallot', ['VotingEventId' => (int) $id], ['VoterMundaneId', 'Reason']);
    }

    // ── Casting ──

    private function votes()
    {
        $votes = json_decode((string) ($_POST['Votes'] ?? ''), true);
        if (!is_array($votes)) {
            $this->fail('Your choices could not be read. Nothing was sent. Reload the page and try again.', 'invalid');
        }
        return $votes;
    }

    public function cast($id = null)
    {
        $r = $this->Voting->CastBallot([
            'Token' => $this->session->token, 'VotingEventId' => (int) $id,
            'Votes' => $this->votes(), 'BallotVersion' => (string) ($_POST['BallotVersion'] ?? ''),
        ]);
        if (($r['Status'] ?? 1) == 0) {
            $r['Detail']['when']     = VotingClock::label($r['Detail']['submitted_at']);
            $r['Detail']['when_iso'] = VotingClock::iso($r['Detail']['submitted_at']);
        }
        $this->reply($r);
    }

    public function external_ballot($id = null)
    {
        $request = ['Token' => $this->session->token, 'VotingEventId' => (int) $id, 'IsPaper' => 1, 'Votes' => $this->votes()];
        foreach (['VoterMundaneId', 'Reason', 'OverwriteConfirm', 'AttestEligibility', 'BallotVersion'] as $f) {
            $request[$f] = $_POST[$f] ?? '';
        }
        $this->reply($this->Voting->CastBallot($request));
    }

    /** The same ballot the voter sees, as HTML, for typing in a paper one. */
    public function external_ballot_form($id = null)
    {
        $event = $this->Voting->get_event((int) $id);
        if (!$event || !$this->Voting->user_is_runner_of_event($this->uid(), (int) $id, $event)) {
            $this->fail('You do not have permission to do that.');
        }
        if ($event['status'] !== 'open') {
            $this->fail('Voting is not open.', 'closed');
        }
        $voter = (int) ($_GET['VoterMundaneId'] ?? 0);
        $about = $this->Voting->paper_voter((int) $id, $voter);
        if ($about['problem'] !== '') {
            $this->fail($about['problem'], 'invalid', ['Voter' => $about['problem']]);
        }
        // An earlier paper ballot is shown for correcting; how someone voted online never is.
        $votes = [];
        if ($about['voted'] === 'paper') {
            $votes = $this->Voting->active_ballot_votes((int) $this->Voting->active_ballot_for_voter((int) $id, $voter)['voting_ballot_id']);
        }
        ob_start();
        $dir = DIR_TEMPLATE . 'revised-frontend/';
        foreach ($event['races'] as $i => $race) {
            $vote   = $votes[(int) $race['voting_race_id']] ?? null;
            $prefix = 'paper';
            $number = $i + 1;
            include $dir . '_voting_ballot_race.tpl';
        }
        $this->ok(['about' => $about, 'html' => ob_get_clean(), 'version' => Voting::ballotVersion($event['races'])]);
    }

    public function ack_paper_notice($id = null)
    {
        $this->Voting->ack_paper_notice($this->uid(), (int) $id);
        $this->ok();
    }

    // ── Reading ──

    /** Open votes and paper-ballot notices for your own profile page. */
    public function banner($mundane_id = null)
    {
        if ((int) $mundane_id !== $this->uid()) {
            $this->fail('You can only see your own votes.');
        }
        try {
            $this->Voting->reevaluate_provisional_for_player($this->uid());
        } catch (Throwable $e) {
            error_log('VotingAjax::banner: ' . $e->getMessage());
        }
        $this->ok(['events' => $this->Voting->active_for_voter($this->uid()), 'notices' => $this->Voting->paper_replacement_notices($this->uid())]);
    }

    private function searchReply(array $rows)
    {
        $this->ok(['results' => array_map(static fn ($r) => [
            'id' => (int) $r['mundane_id'], 'name' => (string) $r['name'], 'about' => trim((string) $r['park_name']) . ' · ' . $r['username'],
        ], $rows)]);
    }

    /** Players who could be a candidate or an election manager here. */
    public function candidate_search($scope = null)
    {
        $parsed = Model_Voting::parse_scope($scope);
        if (!$parsed || !$this->Voting->user_can_manage_voting_in_scope($this->uid(), $parsed['type'], $parsed['id'])) {
            $this->fail('You do not have permission to do that.');
        }
        $this->searchReply($this->Voting->search_players_in_scope($parsed['type'], $parsed['id'], (string) ($_GET['q'] ?? '')));
    }

    /** Members who could hand in a paper ballot for this event. */
    public function voter_search($id = null)
    {
        $event = $this->Voting->get_event((int) $id);
        if (!$event || !$this->Voting->user_is_runner_of_event($this->uid(), (int) $id, $event)) {
            $this->fail('You do not have permission to do that.');
        }
        $this->searchReply($this->Voting->search_players_in_scope($event['scope_type'], (int) $event['scope_id'], (string) ($_GET['q'] ?? ''), 15, true));
    }

    /** Everyone who can vote in a kingdom or park today, by name. */
    public function eligibility_roster($scope = null)
    {
        $parsed = Model_Voting::parse_scope($scope);
        if (!$parsed || !$this->Voting->user_can_manage_voting_in_scope($this->uid(), $parsed['type'], $parsed['id'])) {
            $this->fail('You do not have permission to do that.');
        }
        $roll = $this->Voting->compute_eligible_roll($parsed['type'], $parsed['id']);
        $this->ok(['count' => $roll['count'], 'players' => array_map(static fn ($p) => ['name' => $p['Persona'], 'park' => $p['ParkName']], $roll['players'])]);
    }
}
