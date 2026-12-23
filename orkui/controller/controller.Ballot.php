<?php

/**
 * Elections and Althings pages. Every change goes through Controller_BallotAjax.
 *
 * Route=Ballot/index/{Kingdom|Park}/{id}   a group's elections and Althings
 * Route=Ballot/show/{id}                   read, declare, vote, results
 * Route=Ballot/manage/{id}                 the officers' side
 * Route=Ballot/proposals/{kingdom}         corpora proposals
 * Route=Ballot/proposal/{id}               one proposal: read, write, review
 * Route=Ballot/corpora/{kingdom}[/{doc}]   the corpora, its versions, the committee
 */
class Controller_Ballot extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Ballot');
        $this->data['Csrf'] = $this->Ballot->csrf_token();
        $this->data['Uid']  = $this->uid();
    }

    private function uid(): int
    {
        return isset($this->session->user_id) ? (int) $this->session->user_id : 0;
    }

    private function titled(string $title): void
    {
        $this->data['page_title'] = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    }

    /** @return array{type: string, id: int, name: string, kingdom_id: int, url: string} */
    private function org(string $type, int $id): array
    {
        $b = $this->Ballot->ballot();
        return ['type' => $type, 'id' => $id, 'name' => $b->scopeName($type, $id), 'kingdom_id' => $b->kingdomOf($type, $id), 'url' => UIR . ucfirst($type) . '/profile/' . $id];
    }

    private function missing(string $what): void
    {
        $this->titled('Not found');
        $this->data['Error'] = $what . ' was not found.';
    }

    public function index($scope = null)
    {
        $parts = explode('/', trim((string) $scope, '/'));
        $type  = strtolower($parts[0] ?? '');
        $id    = (int) ($parts[1] ?? 0);
        if (!in_array($type, ['kingdom', 'park'], true) || $id <= 0) {
            $p = $this->uid() ? $this->Ballot->ballot()->player($this->uid()) : null;
            if ($p === null) {
                $this->missing('That group');
                return;
            }
            $type = 'kingdom';
            $id   = $p['kingdom_id'];
        }
        $org = $this->org($type, $id);
        if ($org['name'] === '') {
            $this->missing('That group');
            return;
        }
        $b = $this->Ballot->ballot();
        $this->titled('Elections and Althings: ' . $org['name']);
        $this->data['Org']        = $org;
        $this->data['Ballots']    = $b->listFor($type, $id, $this->uid());
        $this->data['CanCreate']  = $b->canCreate($this->uid(), $type, $id);
        $this->data['Offices']    = BallotRules::offices($org['kingdom_id'], $type);
        $this->data['OfficeSets'] = BallotRules::officeSets($org['kingdom_id'], $type);
        $this->data['Rules']      = BallotRules::forKingdom($org['kingdom_id']);
        $todo                     = [];
        foreach ($b->forPlayer($this->uid()) as $t) {
            $todo[(int) $t['ballot_id']] = $t['todo'];
        }
        $this->data['Todo'] = $todo;
    }

    /** Loads a ballot $uid may see, or sets the error and returns null. */
    private function ballotFor($id): ?array
    {
        $b   = $this->Ballot->ballot();
        $row = $b->load((int) $id);
        if ($row !== null) {
            $standing = $b->standing($this->uid(), $row);
            if ($row['status'] !== 'draft' || $standing['manage']) {
                $this->titled($row['title']);
                $this->data['Ballot']   = $row;
                $this->data['Standing'] = $standing;
                $this->data['Org']      = $this->org($row['scope_type'], $row['scope_id']);
                $this->data['Items']    = $b->items($row);
                $this->data['Rules']    = $b->rules($row);
                return $row;
            }
        }
        $this->missing('That ballot');
        return null;
    }

    public function show($id = null)
    {
        $row = $this->ballotFor($id);
        if ($row === null) {
            return;
        }
        $b   = $this->Ballot->ballot();
        $now = date('Y-m-d H:i:s');
        $uid = $this->uid();
        $this->data['Voter']     = $b->voterState($uid, $row);
        $this->data['Turnout']   = $b->turnout($row['ballot_id']);
        $this->data['Waiting']   = $row['status'] === 'posted' && $row['vote_open_at'] !== null && $row['vote_open_at'] <= $now ? $b->waitingOn($row) : '';
        $this->data['Declaring'] = $row['kind'] === 'election' && $row['status'] === 'posted' && (string) $row['declare_open_at'] <= $now && $row['declare_close_at'] > $now;
        $this->data['Results']   = $b->results($row, false);
        $this->data['Cancelled'] = $row['status'] === 'cancelled' ? (string) ($b->logEntries($row['ballot_id'])[0]['detail'] ?? '') : '';
        $me                      = $uid ? $b->player($uid) : null;
        $this->data['IsMember']  = $me !== null && ($row['scope_type'] === 'park' ? $me['park_id'] : $me['kingdom_id']) === $row['scope_id'];

        // The officer who breaks a tie may not run the ballot, so they decide it here.
        $ties = [];
        foreach ($row['status'] === 'closed' ? ($b->results($row, true) ?? []) : [] as $itemId => $r) {
            if ($r['outcome'] === 'tied' && ($r['breaker']['mundane_id'] ?? 0) === $uid && $uid > 0) {
                $ties[$itemId] = $r;
            }
        }
        $this->data['MyTies'] = $ties && $b->paperBlock($row['ballot_id']) === '' ? $ties : [];
        $checks               = [];
        foreach ($this->data['Items'] as $item) {
            foreach ($item['candidates'] as $c) {
                if ($c['mundane_id'] === $uid && in_array($row['status'], ['posted', 'open'], true)) {
                    $checks[$item['item_id']] = $b->candidateChecks($row, $item, $c);
                }
            }
        }
        $this->data['MyChecks'] = $checks;
    }

    public function manage($id = null)
    {
        if (!$this->require_login('Ballot/manage/' . (int) $id)) {
            return;
        }
        $row = $this->ballotFor($id);
        if ($row === null) {
            return;
        }
        $s = $this->data['Standing'];
        if (!$s['manage']) {
            $who = $s['conductor'] ? $s['conductor']['persona'] . ' (' . $s['conductor']['role'] . ')' : 'another officer';
            $this->no_authorization('', $s['conflict'] ? 'You are on this ballot, so ' . $who . ' runs it.' : 'Only officers can manage this ballot.');
            return;
        }
        $b      = $this->Ballot->ballot();
        $uid    = $this->uid();
        $kid    = $this->data['Org']['kingdom_id'];
        $checks = [];
        foreach ($this->data['Items'] as $item) {
            foreach ($item['candidates'] as $c) {
                $checks[$c['candidate_id']] = $b->candidateChecks($row, $item, $c);
            }
        }
        $setup = in_array($row['status'], ['draft', 'posted'], true);
        $this->titled('Manage: ' . $row['title']);
        $this->data['Checks']        = $setup ? $b->checks($row) : [];
        $this->data['CandChecks']    = $checks;
        $this->data['Roll']          = $b->roll($uid, $row['ballot_id']);
        $this->data['AutoRoll']      = $b->rollIsAutomatic($row);
        $this->data['Turnout']       = $b->turnout($row['ballot_id']);
        $this->data['Results']       = $b->results($row, true);
        $this->data['CertifyBlocks'] = $row['status'] === 'closed' ? $b->certifyBlocks($row) : [];
        $this->data['PaperBlock']    = $row['status'] === 'closed' ? $b->paperBlock($row['ballot_id']) : '';
        $this->data['Log']           = $b->logEntries($row['ballot_id']);
        $this->data['Offices']       = BallotRules::offices($kid, $row['scope_type']);
        $this->data['Waiting']       = $row['status'] === 'posted' ? $b->waitingOn($row) : '';
        $this->data['Proposals']     = $row['scope_type'] === 'kingdom' && $row['kind'] === 'althing' && $setup
            ? array_values(array_filter($this->Ballot->corpora()->proposals($kid, $uid), fn ($p) => $p['status'] === 'finalized')) : [];
        $this->data['DraftAlthings'] = array_values(array_filter($b->listFor($row['scope_type'], $row['scope_id'], $uid), fn ($x) => $x['kind'] === 'althing' && $x['status'] === 'draft' && $x['ballot_id'] !== $row['ballot_id']));
    }

    public function proposals($kingdom = null)
    {
        $org = $this->org('kingdom', (int) $kingdom);
        if ($org['name'] === '') {
            $this->missing('That kingdom');
            return;
        }
        $c = $this->Ballot->corpora();
        $this->titled('Corpora proposals: ' . $org['name']);
        $this->data['Org']        = $org;
        $this->data['Proposals']  = $c->proposals($org['id'], $this->uid());
        $this->data['CanPropose'] = $c->canPropose($this->uid(), $org['id']);
        $this->data['Document']   = $c->currentDocument($org['id']);
        $this->data['CanRun']     = $c->canRun($this->uid(), $org['id']);
    }

    public function proposal($id = null)
    {
        $p = $this->Ballot->corpora()->proposal((int) $id, $this->uid());
        if ($p === null) {
            $this->missing('That proposal');
            return;
        }
        $this->titled($p['title'] !== '' ? $p['title'] : 'New proposal');
        $this->data['Org']      = $this->org('kingdom', (int) $p['kingdom_id']);
        $this->data['Proposal'] = $p;
        $this->data['Markdown'] = Corpora::asMarkdown($p);
    }

    public function corpora($p = null)
    {
        $parts = explode('/', trim((string) $p, '/'));
        $org   = $this->org('kingdom', (int) $parts[0]);
        if ($org['name'] === '') {
            $this->missing('That kingdom');
            return;
        }
        $c   = $this->Ballot->corpora();
        $run = $c->canRun($this->uid(), $org['id']);
        $doc = isset($parts[1]) ? $c->document((int) $parts[1]) : $c->currentDocument($org['id']);
        if (isset($parts[1]) && ($doc === null || (int) $doc['kingdom_id'] !== $org['id'] || ($doc['status'] === 'draft' && !$run))) {
            $this->missing('That version');
            return;
        }
        $this->titled('Corpora: ' . $org['name']);
        $this->data['Org']        = $org;
        $this->data['Document']   = $doc;
        $this->data['Documents']  = array_values(array_filter($c->documents($org['id']), fn ($d) => $run || $d['status'] !== 'draft'));
        $this->data['Committee']  = $c->committee($org['id']);
        $this->data['CanRun']     = $run;
        $this->data['CanPropose'] = $c->canPropose($this->uid(), $org['id']);
        $this->data['Awaiting']   = $run ? $c->awaitingIncorporation($org['id']) : [];
    }
}
