<?php

/**
 * Voting pages: the list for a kingdom or park, the ballot builder, the ballot,
 * the manager's page, the results and the history. Changes go through
 * Controller_VotingAjax; these pages only read.
 */
class Controller_Voting extends Controller
{
    private int $uid;

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Voting');
        $this->load_model('Park');
        $this->load_model('Kingdom');
        $this->uid = (int) ($this->session->user_id ?? 0);
        $this->data['VotingCsrf'] = $this->_csrfToken();
        $this->data['viewer_id']  = $this->uid;
        $this->data['is_admin']   = $this->Voting->user_is_admin($this->uid);
        // Opens and closes anything that is due, so no page shows a stale state.
        $this->Voting->cycle_event_status();
    }

    private function show(string $name): void
    {
        $this->template = '../revised-frontend/Voting_' . $name . '.tpl';
    }

    private function message(string $title, string $text): void
    {
        $this->data['page_title']    = htmlspecialchars($title);
        $this->data['message_title'] = $title;
        $this->data['message_text']  = $text;
        $this->show('message');
    }

    private function go(string $route): void
    {
        header('Location: ' . UIR . $route);
        exit;
    }

    /** Name, link and voting page of a kingdom or park. */
    private function scope(string $type, int $id): array
    {
        if ($type === 'kingdom') {
            $name = $this->Kingdom->get_kingdom_name($id) ?: 'Kingdom #' . $id;
            $home = 'Kingdom/index/' . $id;
        } else {
            $info = $this->Park->get_park_info($id);
            $name = $info['ParkInfo']['ParkName'] ?? 'Park #' . $id;
            $home = 'Park/index/' . $id;
        }
        return ['type' => $type, 'id' => $id, 'name' => $name, 'home' => UIR . $home, 'list' => UIR . 'Voting/index/' . ucfirst($type) . '_' . $id];
    }

    /** How many can vote and by what rule. The full count is a heavy report, so it is kept for a few minutes. */
    private function electorate(string $type, int $id): array
    {
        $key    = $type . '_' . $id;
        $cached = Ork3::$Lib->ghettocache->get('Voting.electorate', $key, 300);
        if (is_array($cached)) {
            return $cached;
        }
        $roll = $this->Voting->compute_eligible_roll($type, $id);
        $out  = ['count' => $roll['count'], 'summary' => $roll['summary'], 'caveats' => $roll['caveats']];
        Ork3::$Lib->ghettocache->cache('Voting.electorate', $key, $out);
        return $out;
    }

    /** Load an event and put the shared bits on the page. Null (and a message page) when it is missing. */
    private function load($voting_event_id): ?array
    {
        $event = $this->Voting->get_event((int) $voting_event_id);
        if (!$event) {
            $this->message('Not found', 'That election or althing could not be found. The link may be wrong, or it may have been deleted.');
            return null;
        }
        $this->data['event']      = $event;
        $this->data['event_id']   = (int) $event['voting_event_id'];
        $this->data['scope']      = $this->scope($event['scope_type'], (int) $event['scope_id']);
        $this->data['page_title'] = htmlspecialchars($event['title']); // the theme prints it as it is
        $this->data['can_manage'] = $this->uid > 0 && $this->Voting->user_is_runner_of_event($this->uid, (int) $event['voting_event_id'], $event);
        return $event;
    }

    // ─────────────────────── The list ───────────────────────

    public function index($scope = null)
    {
        $parsed = Model_Voting::parse_scope($scope);
        if ($parsed === null) {
            $this->message('Not found', 'Open a kingdom or park page and choose Elections & Althings from there.');
            return;
        }
        $this->data['scope']      = $this->scope($parsed['type'], $parsed['id']);
        $this->data['page_title'] = 'Elections &amp; Althings: ' . htmlspecialchars($this->data['scope']['name']);
        $this->data['events']     = $this->Voting->list_for_scope($parsed['type'], $parsed['id'], $this->uid);
        $this->data['enabled']    = $this->Voting->voting_enabled($parsed['type'], $parsed['id']);
        $this->data['can_run']    = $this->Voting->user_can_run_in_scope($this->uid, $parsed['type'], $parsed['id']);
        $this->show('index');
    }

    // ─────────────────────── Create and build ───────────────────────

    public function create($scope = null)
    {
        $this->require_login('Voting/create/' . $scope);
        $parsed = Model_Voting::parse_scope($scope);
        if ($parsed === null || !$this->Voting->user_can_run_in_scope($this->uid, $parsed['type'], $parsed['id'])) {
            $this->message('Officers only', 'Only an officer of this kingdom or park can create an election here.');
            return;
        }
        $this->data['scope']      = $this->scope($parsed['type'], $parsed['id']);
        $this->data['page_title'] = 'New election or althing';
        if (!$this->Voting->voting_enabled($parsed['type'], $parsed['id'])) {
            $this->message('Online voting is not turned on here yet', 'An ORK administrator turns it on for each kingdom. Ask one to switch it on from this kingdom\'s Elections & Althings page.');
            return;
        }

        $fields = ['EventType', 'Title', 'Description', 'StartDate', 'EndDate', 'AllowProvisional', 'HideResultsFromCandidateRunners', 'QuorumType', 'QuorumValue'];
        $this->data['form']   = ['EventType' => 'election', 'AllowProvisional' => 1, 'HideResultsFromCandidateRunners' => 1, 'QuorumType' => 'none'];
        $this->data['errors'] = [];
        $this->data['Error']  = '';
        if (($_POST['Action'] ?? '') === 'create_event') {
            // Whatever was typed goes back into the form if anything is wrong.
            $form = [];
            foreach ($fields as $f) {
                $form[$f] = is_string($_POST[$f] ?? null) ? $_POST[$f] : '';
            }
            $this->data['form'] = $form;
            if (!hash_equals($this->_csrfToken(), (string) ($_POST['csrf_token'] ?? ''))) {
                $this->data['Error'] = 'This page had been open too long. Nothing was lost: check the form and press Create again.';
            } else {
                $r = $this->Voting->CreateEvent(['Token' => $this->session->token, 'ScopeType' => $parsed['type'], 'ScopeId' => $parsed['id']] + $form);
                if (($r['Status'] ?? 1) == 0) {
                    $this->go('Voting/edit/' . (int) $r['Detail']);
                }
                $this->data['Error']  = $r['Error'];
                $this->data['errors'] = $r['Fields'] ?? [];
            }
        }
        $this->data['electorate'] = $this->electorate($parsed['type'], $parsed['id']);
        $this->show('create');
    }

    public function edit($voting_event_id = null)
    {
        $this->require_login('Voting/edit/' . (int) $voting_event_id);
        if (!($event = $this->load($voting_event_id))) {
            return;
        }
        if (!$this->data['can_manage']) {
            $this->go('Voting/event/' . (int) $voting_event_id);
        }
        if ($event['status'] !== 'draft') {
            $this->go('Voting/runner/' . (int) $voting_event_id);
        }
        $id = (int) $voting_event_id;
        $this->data['paused']      = $event['reopened_at'] !== null;
        $this->data['problems']    = $this->Voting->open_problems($id);
        $this->data['resume']      = $this->data['paused'] ? $this->Voting->PreviewResume($id) : null;
        $this->data['counts']      = $this->Voting->ballot_counts($id);
        $this->data['electorate']  = $this->electorate($event['scope_type'], (int) $event['scope_id']);
        $this->data['delegates']   = $this->Voting->ListDelegates($id);
        $this->data['can_delegate'] = $this->Voting->user_can_run_in_scope($this->uid, $event['scope_type'], (int) $event['scope_id']);
        $this->show('edit');
    }

    // ─────────────────────── The ballot ───────────────────────

    public function event($voting_event_id = null)
    {
        $this->data['ShowWhatsNew'] = false; // nothing should cover a ballot
        if (!($event = $this->load($voting_event_id))) {
            return;
        }
        $id = (int) $voting_event_id;
        $logged_in = $this->require_login('Voting/event/' . $id, fn () => [
            'kicker'  => $this->data['scope']['name'],
            'heading' => $event['status'] === 'draft' ? 'Log in to continue' : $event['title'],
            'lines'   => $event['status'] === 'open' ? ['Voting is open until ' . VotingClock::label($event['end_date']) . '.', 'Log in to see the ballot.'] : [],
            'button'  => $event['status'] === 'open' ? 'Log in to vote' : 'Log in to continue',
        ]);
        if (!$logged_in) {
            $this->data['page_title'] = htmlspecialchars($event['title']);
            return;
        }
        if ($event['status'] === 'published') {
            $this->go('Voting/results/' . $id);
        }
        $this->data['voter'] = $this->Voting->voter_state($id, $this->uid);
        $this->show('event');
    }

    // ─────────────────────── The manager's page ───────────────────────

    public function runner($voting_event_id = null)
    {
        $this->require_login('Voting/runner/' . (int) $voting_event_id);
        if (!($event = $this->load($voting_event_id))) {
            return;
        }
        $id = (int) $voting_event_id;
        if (!$this->data['can_manage']) {
            $this->go('Voting/event/' . $id);
        }
        if ($event['status'] === 'draft') {
            $this->go('Voting/edit/' . $id);
        }
        $is_candidate = $this->Voting->user_is_candidate_in_event($this->uid, $id);
        $reviewed     = $event['provisional_reviewed_at'] !== null;
        $counted      = in_array($event['status'], ['closed', 'unpublished', 'published'], true) && $reviewed;
        $hidden       = $is_candidate && (int) $event['hide_results_from_candidate_runners'] === 1 && $event['status'] !== 'published';

        $this->data['is_candidate']   = $is_candidate;
        $this->data['results_hidden'] = $hidden;
        $this->data['reviewed']       = $reviewed;
        $this->data['counts']         = $this->Voting->ballot_counts($id);
        $this->data['eligible_count'] = $event['electorate_frozen_at'] !== null
            ? (int) $event['eligible_count'] : $this->electorate($event['scope_type'], (int) $event['scope_id'])['count'];
        $this->data['held']           = !$reviewed && in_array($event['status'], ['open', 'closed'], true) ? $this->Voting->provisional_ballots($id) : [];
        $this->data['paper']          = $this->Voting->external_ballots_roster($id);
        $this->data['tally']          = $counted && !$hidden ? $this->Voting->tally($id) : null;
        $this->data['delegates']      = $this->Voting->ListDelegates($id);
        $this->data['can_delegate']   = $this->Voting->user_can_run_in_scope($this->uid, $event['scope_type'], (int) $event['scope_id']);
        $this->show('runner');
    }

    // ─────────────────────── Results and history ───────────────────────

    public function results($voting_event_id = null)
    {
        if (!($event = $this->load($voting_event_id))) {
            return;
        }
        $id = (int) $voting_event_id;
        if ($event['status'] === 'open') {
            $this->go('Voting/event/' . $id);
        }
        if ($event['status'] !== 'published') {
            if ($event['status'] === 'cancelled') {
                $this->message($event['title'], 'This was cancelled. ' . $event['cancel_reason']);
            } elseif ($event['status'] === 'draft') {
                $this->message('No results yet', 'Voting has not finished.');
            } else {
                $this->message($event['title'], 'Voting has closed. The results are being checked and will appear here when they are published.');
            }
            return;
        }
        $r = $this->Voting->published_results($id);
        if (!$r) {
            $this->message($event['title'], 'These results could not be read. Please tell an ORK administrator.');
            return;
        }
        $this->data['tally'] = $r['tally'];
        $ballot = $this->uid ? $this->Voting->active_ballot_for_voter($id, $this->uid) : null;
        $this->data['my_ballot'] = $ballot ? $this->Voting->describeBallot($id, (int) $ballot['voting_ballot_id']) : null;
        $this->data['my_ballot_row'] = $ballot;
        $this->show('results');
    }

    public function audit($voting_event_id = null)
    {
        $this->require_login('Voting/audit/' . (int) $voting_event_id);
        if (!$this->load($voting_event_id)) {
            return;
        }
        if (!$this->data['can_manage']) {
            $this->go('Voting/event/' . (int) $voting_event_id);
        }
        $this->data['rows'] = $this->Voting->audit_log((int) $voting_event_id, 1000, !$this->data['is_admin']);
        $this->show('audit');
    }
}
