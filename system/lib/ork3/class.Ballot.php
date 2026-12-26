<?php

require_once __DIR__ . '/class.BallotStore.php';
require_once __DIR__ . '/class.BallotRules.php';
require_once __DIR__ . '/class.Corpora.php';

/**
 * Elections and Althings: set up, post, declare, open, vote, count, certify.
 *
 * draft -> posted -> open -> closed -> certified, or cancelled. The two middle
 * steps happen on schedule: load() moves a ballot along whenever anyone looks at
 * it, so nothing depends on a cron job.
 *
 * SECRECY. ork_ballot_roll says who voted; ork_ballot_cast says what was voted.
 * Nothing may join them: no shared key, no time finer than a day, no log entry
 * per vote, no error text naming a choice. Counts are withheld from everyone,
 * officers included, until voting has closed.
 *
 * A player on the ballot cannot run it, whatever authority they hold.
 */
class Ballot extends BallotStore
{
    private const LIVE = ['posted', 'open', 'closed', 'certified'];

    // -- who may do what -----------------------------------------------------------

    public function canCreate(int $uid, string $scopeType, int $scopeId): bool
    {
        return in_array($scopeType, ['kingdom', 'park'], true) && $this->hasAuthority($uid, $scopeType, $scopeId);
    }

    /** Players the vote is about: candidates, those ruled off it included, and anyone named in an item. */
    public function onBallot(int $ballotId): array
    {
        $ids = array_merge(
            array_column($this->rows('SELECT DISTINCT c.mundane_id FROM ' . DB_PREFIX . 'ballot_candidate c JOIN ' . DB_PREFIX . 'ballot_item i ON i.item_id = c.item_id
                                      WHERE i.ballot_id = :b AND c.status <> \'withdrawn\'', ['b' => $ballotId]), 'mundane_id'),
            array_column($this->rows('SELECT DISTINCT subject_id FROM ' . DB_PREFIX . 'ballot_item WHERE ballot_id = :b AND subject_id > 0', ['b' => $ballotId]), 'subject_id')
        );
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Officers with authority over the group run its ballots, except one who is on
     * the ballot; the duty then passes down the line of officers. Once the results
     * are certified nothing about them can change, so the conflict ends.
     *
     * @return array{manage: bool, conflict: bool, authority: bool, conductor: ?array{role: string, mundane_id: int, persona: string}}
     */
    public function standing(int $uid, array $b): array
    {
        $on        = $this->onBallot((int) $b['ballot_id']);
        $conductor = BallotRules::conductor($this->officers($b['scope_type'], (int) $b['scope_id']), $on);
        $authority = $this->hasAuthority($uid, $b['scope_type'], (int) $b['scope_id']);
        $conflict  = in_array($uid, $on, true) && $b['status'] !== 'certified';
        if ($conductor !== null) {
            $conductor['persona'] = $this->persona($conductor['mundane_id']);
        }
        return [
            'manage'    => $uid > 0 && !$conflict && ($authority || ($conductor !== null && $conductor['mundane_id'] === $uid)),
            'conflict'  => $authority && $conflict,
            'authority' => $authority,
            'conductor' => $conductor,
        ];
    }

    private function requireManage(int $uid, int $ballotId, array $statuses = []): array
    {
        $b = $this->load($ballotId) ?? throw new BallotRefusal('That ballot was not found.');
        $s = $this->standing($uid, $b);
        if (!$s['manage']) {
            throw BallotRefusal::notAllowed($s['conflict']
                ? 'You are on this ballot, so another officer runs it' . ($s['conductor'] ? ': ' . $s['conductor']['persona'] . ' (' . $s['conductor']['role'] . ').' : '.')
                : 'Only officers can manage this ballot.');
        }
        if ($statuses && !in_array($b['status'], $statuses, true)) {
            throw new BallotRefusal('That cannot be done while the ballot is ' . $b['status'] . '.');
        }
        return $b;
    }

    /**
     * Runs $work with the ballot held at whatever stage its schedule has reached, so
     * voting cannot open or close partway through a change.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function settled(int $ballotId, callable $work)
    {
        $this->load($ballotId);
        return $this->holding('ballot', 'ballot_id', $ballotId, $work);
    }

    private function log(int $ballotId, int $by, string $action, string $detail = ''): void
    {
        $this->insert('ballot_log', ['ballot_id' => $ballotId, 'by_id' => $by, 'action' => $action, 'detail' => self::orNull($detail, 500), 'created_at' => self::now()]);
    }

    public function logEntries(int $ballotId): array
    {
        $rows  = $this->rows('SELECT by_id, action, detail, created_at FROM ' . DB_PREFIX . 'ballot_log WHERE ballot_id = :b ORDER BY log_id DESC LIMIT 200', ['b' => $ballotId]);
        $names = $this->players(array_column($rows, 'by_id'));
        foreach ($rows as &$r) {
            $r['by'] = (int) $r['by_id'] === 0 ? 'Schedule' : ($names[(int) $r['by_id']]['persona'] ?? 'Former player');
        }
        return $rows;
    }

    // -- reading, and moving along on schedule ------------------------------------------

    private function raw(int $ballotId): ?array
    {
        $b = $this->row('SELECT * FROM ' . DB_PREFIX . 'ballot WHERE ballot_id = :b', ['b' => $ballotId]);
        if ($b !== null) {
            foreach (['ballot_id', 'scope_id', 'created_by'] as $k) {
                $b[$k] = (int) $b[$k];
            }
        }
        return $b;
    }

    /** The ballot, first moved to whatever stage its schedule has reached. */
    public function load(int $ballotId): ?array
    {
        $b = $this->raw($ballotId);
        if ($b === null) {
            return null;
        }
        $now = self::now();
        if ($b['status'] === 'posted') {
            if ($b['vote_open_at'] !== null && $b['vote_open_at'] <= $now && $this->hasVotes($ballotId)) {
                if ($this->waitingOn($b) === '') {
                    $this->open($ballotId);
                }
            } elseif (($b['vote_close_at'] ?? $b['meeting_at'] ?? $now . '~') <= $now && !$this->hasVotes($ballotId)) {
                $this->run('UPDATE ' . DB_PREFIX . 'ballot SET status = \'closed\' WHERE ballot_id = :b AND status = \'posted\'', ['b' => $ballotId]);
            }
            $b = $this->raw($ballotId);
        }
        if ($b['status'] === 'open' && $b['vote_close_at'] <= $now) {
            $closed = $this->atomically(function () use ($ballotId) {
                $cur = $this->row('SELECT status, vote_close_at FROM ' . DB_PREFIX . 'ballot WHERE ballot_id = :b FOR UPDATE', ['b' => $ballotId]);
                $due = $cur['status'] === 'open' && $cur['vote_close_at'] <= self::now(); // it may just have been extended
                if ($due) {
                    $this->patch('ballot', 'ballot_id', $ballotId, ['status' => 'closed', 'updated_at' => self::now()]);
                    $this->log($ballotId, 0, 'Voting closed');
                }
                return $due;
            });
            $b = $this->raw($ballotId);
            if ($closed) {
                $this->tellConductor($b, 'Voting has closed: ' . $b['title'] . '. Check the results, then certify and publish them.');
            }
        }
        return $b;
    }

    private function tellConductor(array $b, string $message, string $tab = ''): void
    {
        $c = $this->standing(0, $b)['conductor'];
        if ($c !== null) {
            $this->notify($c['mundane_id'], 'ballot', $message, 'Ballot/manage/' . $b['ballot_id'] . $tab);
        }
    }

    private function hasVotes(int $ballotId): bool
    {
        return $this->row('SELECT item_id FROM ' . DB_PREFIX . 'ballot_item WHERE ballot_id = :b AND item_type <> \'discussion\' LIMIT 1', ['b' => $ballotId]) !== null;
    }

    /** Candidates nobody has ruled on. Voting waits for them. */
    private function undecided(int $ballotId): int
    {
        $r = $this->row('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'ballot_candidate c JOIN ' . DB_PREFIX . 'ballot_item i ON i.item_id = c.item_id WHERE i.ballot_id = :b AND c.status = \'declared\'', ['b' => $ballotId]);
        return (int) $r['n'];
    }

    /** Why voting has not opened though its time has come, or ''. */
    public function waitingOn(array $b): string
    {
        $n = $this->undecided((int) $b['ballot_id']);
        if ($n > 0) {
            return $n . ' ' . ($n === 1 ? 'candidate is' : 'candidates are') . ' waiting for a decision on whether they qualify.';
        }
        if (!$this->rollIsAutomatic($b) && !$this->rollIds((int) $b['ballot_id'])) {
            return 'No voters have been added to the roll.';
        }
        if ($b['kind'] === 'election' && !array_filter($this->items($b), fn ($i) => $i['standing'])) {
            return 'No one is on the ballot for any office.';
        }
        return $b['vote_close_at'] !== null && $b['vote_close_at'] <= self::now() ? 'The closing time passed before voting could open, so it needs new dates.' : '';
    }

    /** Offices no one is standing for: the vote goes ahead without them. @return list<string> */
    public static function emptyOffices(array $items): array
    {
        return array_column(array_filter($items, fn ($i) => $i['item_type'] === 'office' && !$i['standing']), 'title');
    }

    private function open(int $ballotId): void
    {
        $opened = $this->atomically(function () use ($ballotId) {
            $b = $this->row('SELECT * FROM ' . DB_PREFIX . 'ballot WHERE ballot_id = :b FOR UPDATE', ['b' => $ballotId]);
            if ($b['status'] !== 'posted' || $b['vote_open_at'] === null || $b['vote_open_at'] > self::now() || $this->waitingOn($b) !== '') {
                return false; // changed since it was found due
            }
            $this->rebuildRoll($b);
            $now = self::now();
            $this->patch('ballot', 'ballot_id', $ballotId, ['status' => 'open', 'opened_at' => $now, 'updated_at' => $now]);
            $this->log($ballotId, 0, 'Voting opened', count($this->rollIds($ballotId)) . ' on the roll');
            return true;
        });
        if ($opened) {
            $b = $this->raw($ballotId);
            if ($b['vote_close_at'] > self::now()) {
                foreach ($this->rollIds($ballotId) as $id) {
                    $this->notify($id, 'ballot', 'Voting is open: ' . $b['title'] . '. It closes ' . date('M j \a\t g:i A T', strtotime($b['vote_close_at'])) . '.', 'Ballot/show/' . $ballotId);
                }
            }
        }
    }

    /** @return list<array<string, mixed>> items with candidates, options and vote format */
    public function items(array $b): array
    {
        $rows    = $this->rows('SELECT * FROM ' . DB_PREFIX . 'ballot_item WHERE ballot_id = :b ORDER BY sort_order, item_id', ['b' => $b['ballot_id']]);
        $cands   = $this->rows('SELECT c.* FROM ' . DB_PREFIX . 'ballot_candidate c JOIN ' . DB_PREFIX . 'ballot_item i ON i.item_id = c.item_id WHERE i.ballot_id = :b', ['b' => $b['ballot_id']]);
        $names   = $this->players(array_merge(array_column($cands, 'mundane_id'), array_column($rows, 'subject_id'), array_column($rows, 'tiebreak_by')));
        $offices = BallotRules::offices($this->kingdomOf($b['scope_type'], (int) $b['scope_id']), $b['scope_type']);
        $by      = [];
        foreach ($cands as $c) {
            $c['persona'] = $names[(int) $c['mundane_id']]['persona'] ?? 'Former player';
            $c['park']    = $names[(int) $c['mundane_id']]['park'] ?? '';
            foreach (['candidate_id', 'item_id', 'mundane_id', 'attested'] as $k) {
                $c[$k] = (int) $c[$k];
            }
            $by[$c['item_id']][] = $c;
        }
        $out = [];
        foreach ($rows as $r) {
            foreach (['item_id', 'ballot_id', 'subject_id', 'tiebreak_by', 'proposal_id'] as $k) {
                $r[$k] = (int) $r[$k];
            }
            $list = $by[$r['item_id']] ?? [];
            // Alphabetical, the same for every voter and under no officer's control.
            usort($list, fn ($x, $y) => strcasecmp($x['persona'], $y['persona']) ?: $x['candidate_id'] <=> $y['candidate_id']);
            $r['candidates'] = $list;
            $r['standing']   = array_values(array_filter($list, fn ($c) => $c['status'] === 'qualified'));
            $r['options']    = json_decode((string) $r['options_json'], true) ?: [];
            $r['snapshot']   = json_decode((string) $r['snapshot_json'], true) ?: null;
            $r['office']     = $offices[$r['office_key'] ?? ''] ?? null;
            $r['subject']    = $r['subject_id'] ? ($names[$r['subject_id']]['persona'] ?? 'Former player') : '';
            $r['tiebreaker'] = $r['tiebreak_by'] ? ($names[$r['tiebreak_by']]['persona'] ?? 'Former player') : '';
            $r['format']     = BallotRules::voteFormat($r['item_type'], count($r['standing']));
            unset($r['options_json'], $r['snapshot_json']);
            $out[] = $r;
        }
        return $out;
    }

    /** choice key => label, in ballot order, abstain last. Empty when there is nothing to vote on. */
    public static function choices(array $item): array
    {
        $out = [];
        if ($item['format'] === 'candidates') {
            foreach ($item['standing'] as $c) {
                $out[(string) $c['candidate_id']] = $c['persona'];
            }
        } elseif ($item['format'] === 'options') {
            foreach ($item['options'] as $i => $label) {
                $out['o' . $i] = $label;
            }
        } elseif ($item['format'] === 'yesno') {
            $out = ['yes' => 'Yes', 'no' => 'No'];
        }
        return $out ? $out + ['abstain' => 'Abstain'] : [];
    }

    private function item(int $itemId): array
    {
        $r = $this->row('SELECT ballot_id FROM ' . DB_PREFIX . 'ballot_item WHERE item_id = :i', ['i' => $itemId]) ?? throw new BallotRefusal('That item was not found.');
        foreach ($this->items($this->raw((int) $r['ballot_id'])) as $item) {
            if ($item['item_id'] === $itemId) {
                return $item;
            }
        }
        throw new BallotRefusal('That item was not found.');
    }

    /** @return list<array<string, mixed>> an org's ballots, as $uid may see them */
    public function listFor(string $scopeType, int $scopeId, int $uid): array
    {
        $officer = $this->hasAuthority($uid, $scopeType, $scopeId) || in_array($uid, $this->officers($scopeType, $scopeId), true);
        $ids     = $this->rows('SELECT ballot_id FROM ' . DB_PREFIX . 'ballot WHERE scope_type = :t AND scope_id = :s' . ($officer ? '' : ' AND status <> \'draft\'') . '
                                ORDER BY FIELD(status, \'open\', \'posted\', \'draft\', \'closed\', \'certified\', \'cancelled\'), COALESCE(vote_open_at, meeting_at, created_at) DESC LIMIT 100', ['t' => $scopeType, 's' => $scopeId]);
        return array_map(fn ($r) => $this->load((int) $r['ballot_id']), $ids);
    }

    /**
     * What a player can act on now: votes they have not cast, ballots they run that
     * wait on them, and offices they can declare for. Also moves due ballots along
     * for their kingdom and park.
     *
     * @return list<array<string, mixed>> ballot rows plus 'todo' => vote | run | declare
     */
    public function forPlayer(int $uid): array
    {
        $p = $uid > 0 ? $this->player($uid) : null;
        if ($p === null) {
            return [];
        }
        $now  = self::now();
        $mine = '((b.scope_type = \'kingdom\' AND b.scope_id = ' . $p['kingdom_id'] . ') OR (b.scope_type = \'park\' AND b.scope_id = ' . $p['park_id'] . '))';
        foreach ($this->rows('SELECT b.ballot_id FROM ' . DB_PREFIX . 'ballot b WHERE ' . $mine . ' AND ((b.status = \'posted\' AND b.vote_open_at <= :n) OR (b.status = \'open\' AND b.vote_close_at <= :m))', ['n' => $now, 'm' => $now]) as $r) {
            $this->load((int) $r['ballot_id']);
        }
        $run = array_filter($this->rows('SELECT b.* FROM ' . DB_PREFIX . 'ballot b WHERE ' . $mine . ' AND (b.status = \'closed\' OR (b.status = \'posted\' AND EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'ballot_candidate c
                             JOIN ' . DB_PREFIX . 'ballot_item i ON i.item_id = c.item_id WHERE i.ballot_id = b.ballot_id AND c.status = \'declared\'))) ORDER BY b.ballot_id'), fn ($b) => ($this->standing($uid, $b)['conductor']['mundane_id'] ?? 0) === $uid);
        $vote = $this->rows('SELECT b.* FROM ' . DB_PREFIX . 'ballot b JOIN ' . DB_PREFIX . 'ballot_roll r ON r.ballot_id = b.ballot_id AND r.mundane_id = :u
                             WHERE b.status = \'open\' AND b.vote_close_at > :n AND r.voted_method IS NULL AND ' . self::onRollSql('r') . ' ORDER BY b.vote_close_at', ['u' => $uid, 'n' => $now]);
        $declare = $this->rows('SELECT b.* FROM ' . DB_PREFIX . 'ballot b WHERE ' . $mine . ' AND b.kind = \'election\' AND b.status = \'posted\' AND b.declare_close_at > :n
                                AND (b.declare_open_at IS NULL OR b.declare_open_at <= :m) ORDER BY b.declare_close_at', ['n' => $now, 'm' => $now]);
        $out = [];
        foreach (['vote' => $vote, 'run' => $run, 'declare' => $declare] as $todo => $rows) {
            foreach ($rows as $r) {
                $out[] = $r + ['todo' => $todo, 'scope_name' => $this->scopeName($r['scope_type'], (int) $r['scope_id'])];
            }
        }
        return $out;
    }

    // -- setting up ------------------------------------------------------------------------

    public function create(int $uid, array $in): int
    {
        $type = (string) ($in['scope_type'] ?? '');
        $id   = (int) ($in['scope_id'] ?? 0);
        if (!$this->canCreate($uid, $type, $id)) {
            throw BallotRefusal::notAllowed('Only officers of this group can start a ballot.');
        }
        return $this->start($uid, $in);
    }

    /** create(), for someone already known to be allowed. */
    private function start(int $uid, array $in): int
    {
        $type = (string) $in['scope_type'];
        $id   = (int) $in['scope_id'];
        $kind = (string) ($in['kind'] ?? '');
        if (!in_array($kind, ['election', 'althing'], true)) {
            throw new BallotRefusal('Choose an election or an Althing.');
        }
        $kid     = $this->kingdomOf($type, $id);
        $offices = BallotRules::offices($kid, $type);
        $sets    = BallotRules::officeSets($kid, $type);
        $set     = $sets[$in['office_set'] ?? 'custom'] ?? $sets['custom'];
        $pick    = $set['offices'] ?: array_values(array_intersect((array) ($in['offices'] ?? []), array_keys($offices)));
        if ($kind === 'election' && !$pick) {
            throw new BallotRefusal('Choose at least one office.');
        }
        $title = self::clip($in['title'] ?? '', 160);
        $dates = BallotRules::suggestDates($kind, $type === 'park', BallotRules::forKingdom($kid), time());
        if ($title === '') { // by the month it is voted on
            $title = $kind === 'election' ? ($set['offices'] ? $set['label'] : 'Election') . ', ' . date('F Y', strtotime($dates['vote_open_at'])) : date('F Y', strtotime($dates['vote_open_at'])) . ' Althing';
        }
        return $this->atomically(function () use ($uid, $kind, $type, $id, $dates, $title, $pick, $offices) {
            $now = self::now();
            $bid = $this->insert('ballot', ['kind' => $kind, 'scope_type' => $type, 'scope_id' => $id, 'title' => $title, 'created_by' => $uid, 'created_at' => $now, 'updated_at' => $now]
                + $dates);
            if ($kind === 'election') {
                foreach ($pick as $n => $key) {
                    $this->insert('ballot_item', ['ballot_id' => $bid, 'sort_order' => $n, 'item_type' => 'office', 'title' => $offices[$key]['label'], 'office_key' => $key]);
                }
            }
            $this->log($bid, $uid, 'Created');
            return $bid;
        });
    }

    public function update(int $uid, int $ballotId, array $in): void
    {
        $this->settled($ballotId, function () use ($uid, $ballotId, $in) {
            $b   = $this->requireManage($uid, $ballotId, ['draft', 'posted']);
            $set = [];
            if (array_key_exists('title', $in)) {
                $set['title'] = self::clip($in['title'], 160);
            }
            foreach (['description_md' => 8000, 'meeting_place' => 200, 'override_note' => 500] as $f => $max) {
                if (array_key_exists($f, $in)) {
                    $set[$f] = self::orNull($in[$f], $max);
                }
            }
            if (array_key_exists('discussion_url', $in)) {
                $set['discussion_url'] = self::url($in['discussion_url']);
            }
            foreach (['declare_open_at', 'declare_close_at', 'meeting_at', 'vote_open_at', 'vote_close_at'] as $f) {
                if (array_key_exists($f, $in)) {
                    $set[$f] = self::moment($in[$f]);
                }
            }
            if (array_key_exists('emergency_basis', $in)) {
                $bases                  = $this->rules($b)['EmergencyBases'];
                $set['emergency_basis'] = isset($bases[$in['emergency_basis']]) ? $in['emergency_basis'] : null;
            }
            if ($b['status'] === 'posted') {
                $this->refuseUnfit(array_merge($b, $set));
                $changed = array_keys(array_filter($set, fn ($v, $k) => (string) $v !== (string) $b[$k], ARRAY_FILTER_USE_BOTH));
                if ($changed) {
                    $names = ['title' => 'title', 'description_md' => 'description', 'meeting_place' => 'place', 'override_note' => 'timing note', 'discussion_url' => 'discussion link', 'declare_open_at' => 'declarations open',
                        'declare_close_at' => 'declarations close', 'meeting_at' => 'meeting time', 'vote_open_at' => 'voting opens', 'vote_close_at' => 'voting closes', 'emergency_basis' => 'emergency basis'];
                    $this->log($ballotId, $uid, 'Changed after posting', implode(', ', array_map(fn ($c) => $names[$c], $changed)));
                }
            }
            $this->patch('ballot', 'ballot_id', $ballotId, $set + ['updated_at' => self::now()]);
        });
    }

    public function rules(array $b): array
    {
        return BallotRules::forKingdom($this->kingdomOf($b['scope_type'], (int) $b['scope_id']));
    }

    /** @return list<array{level: string, text: string, cite: string}> */
    public function checks(array $b): array
    {
        $kid = $this->kingdomOf($b['scope_type'], (int) $b['scope_id']);
        $items = $this->items($b);
        $out   = BallotRules::checkSchedule($b, $items, BallotRules::forKingdom($kid), time());
        $empty = $b['status'] === 'posted' && $b['declare_close_at'] <= self::now() && !$this->undecided((int) $b['ballot_id']) ? self::emptyOffices($items) : [];
        if ($b['kind'] === 'election' && $empty) {
            $out[] = ['level' => 'warn', 'text' => 'No one is on the ballot for ' . implode(', ', $empty) . '. Voting goes ahead without ' . (count($empty) === 1 ? 'it' : 'them') . ' unless you enter a candidate.', 'cite' => ''];
        }
        if ($this->hasVotes((int) $b['ballot_id']) && !$this->rollIsAutomatic($b) && !$this->rollIds((int) $b['ballot_id'])) {
            $out[] = ['level' => 'warn', 'text' => 'The ORK has no voting-eligibility rule for this kingdom, so add the voters on the Voters tab before voting opens.', 'cite' => ''];
        }
        return $out;
    }

    private function refuseUnfit(array $b): void
    {
        foreach ($this->checks($b) as $c) {
            if ($c['level'] === 'block') {
                throw new BallotRefusal($c['text']);
            }
            if ($c['level'] === 'warn' && $c['cite'] !== '' && trim((string) $b['override_note']) === '') {
                throw new BallotRefusal($c['text'] . ' (' . $c['cite'] . ') To go ahead anyway, ' . ($b['status'] === 'posted' ? 'first save a reason for the timing under Dates and details.' : 'say why.'));
            }
        }
    }

    public function post(int $uid, int $ballotId): void
    {
        $this->settled($ballotId, function () use ($uid, $ballotId) {
            $b = $this->requireManage($uid, $ballotId, ['draft']);
            $this->refuseUnfit($b);
            $now = self::now();
            $this->atomically(function () use ($b, $uid, $ballotId, $now) {
                $unused = $this->hasVotes($ballotId) ? [] : ['vote_open_at' => null]; // vote_close_at is when discussion ends
                $this->patch('ballot', 'ballot_id', $ballotId, ['status' => 'posted', 'posted_at' => $now, 'updated_at' => $now] + $unused);
                $this->log($ballotId, $uid, 'Posted', trim((string) $b['override_note']) !== '' ? 'Timing note: ' . $b['override_note'] : '');
            });
        });
    }

    public function extend(int $uid, int $ballotId, string $closeAt): void
    {
        $this->settled($ballotId, function () use ($uid, $ballotId, $closeAt) {
            $b  = $this->requireManage($uid, $ballotId, ['open']);
            $to = self::moment($closeAt);
            if ($to === null || $to <= $b['vote_close_at']) {
                throw new BallotRefusal('Voting can be extended but not cut short. Choose a later time.');
            }
            $this->patch('ballot', 'ballot_id', $ballotId, ['vote_close_at' => $to, 'updated_at' => self::now()]);
            $this->log($ballotId, $uid, 'Voting extended', 'to ' . date('M j, Y g:i A', strtotime($to)));
        });
    }

    /** A draft is deleted; anything already public is kept and marked cancelled. */
    public function cancel(int $uid, int $ballotId, string $why): void
    {
        $this->settled($ballotId, function () use ($uid, $ballotId, $why) {
            $b   = $this->requireManage($uid, $ballotId, ['draft', 'posted', 'open', 'closed']);
            $why = self::clip($why, 400);
            if ($b['status'] !== 'draft' && $why === '') {
                throw new BallotRefusal('Say why it is being cancelled.');
            }
            $this->atomically(function () use ($b, $uid, $ballotId, $why) {
                foreach ($this->rows('SELECT DISTINCT i.proposal_id FROM ' . DB_PREFIX . 'ballot_item i WHERE i.ballot_id = :b AND i.proposal_id > 0', ['b' => $ballotId]) as $r) {
                    $this->releaseProposal((int) $r['proposal_id'], $ballotId);
                }
                if ($b['status'] !== 'draft') {
                    $this->patch('ballot', 'ballot_id', $ballotId, ['status' => 'cancelled', 'updated_at' => self::now()]);
                    $this->log($ballotId, $uid, 'Cancelled', $why);
                    return;
                }
                $this->run('DELETE c FROM ' . DB_PREFIX . 'ballot_candidate c JOIN ' . DB_PREFIX . 'ballot_item i ON i.item_id = c.item_id WHERE i.ballot_id = :b', ['b' => $ballotId]);
                foreach (['ballot_item', 'ballot_roll', 'ballot_log', 'ballot'] as $t) {
                    $this->run('DELETE FROM ' . DB_PREFIX . $t . ' WHERE ballot_id = :b', ['b' => $ballotId]);
                }
            });
        });
    }

    // -- items ------------------------------------------------------------------------------

    /** The title of a ballot still under way that has this proposal, other than $exceptBallot, or ''. */
    private function agendaWith(int $proposalId, int $exceptBallot): string
    {
        $r = $this->row('SELECT b.title FROM ' . DB_PREFIX . 'ballot_item i JOIN ' . DB_PREFIX . 'ballot b ON b.ballot_id = i.ballot_id
                         WHERE i.proposal_id = :p AND b.ballot_id <> :b AND b.status IN (\'draft\', \'posted\', \'open\', \'closed\') LIMIT 1', ['p' => $proposalId, 'b' => $exceptBallot]);
        return (string) ($r['title'] ?? '');
    }

    /** A proposal leaves an agenda undecided: it can go on another, unless it is on one already. */
    private function releaseProposal(int $proposalId, int $fromBallot): void
    {
        $r = $this->row('SELECT status FROM ' . DB_PREFIX . 'corpora_proposal WHERE proposal_id = :p FOR UPDATE', ['p' => $proposalId]);
        if (($r['status'] ?? '') === 'scheduled' && $this->agendaWith($proposalId, $fromBallot) === '') {
            Ork3::$Lib->corpora->setVoteStatus($proposalId, 'finalized');
        }
    }

    /** Why a discussed item cannot be carried to a vote, or ''. */
    public function carryBlock(array $item): string
    {
        if (!$item['proposal_id']) {
            return '';
        }
        $r = $this->row('SELECT status FROM ' . DB_PREFIX . 'corpora_proposal WHERE proposal_id = :p', ['p' => $item['proposal_id']]);
        if (!in_array($r['status'] ?? '', ['finalized', 'scheduled'], true)) {
            return ['passed' => 'This proposal has passed.', 'failed' => 'This proposal was voted down.', 'withdrawn' => 'This proposal was withdrawn.'][$r['status'] ?? ''] ?? 'This proposal is being rewritten.';
        }
        $on = $this->agendaWith($item['proposal_id'], $item['ballot_id']);
        return $on === '' ? '' : 'It is on the agenda of ' . $on . '.';
    }

    /** Adds an item, or changes one when item_id is given. */
    public function saveItem(int $uid, int $ballotId, array $in): int
    {
        return $this->settled($ballotId, function () use ($uid, $ballotId, $in) {
            $b    = $this->requireManage($uid, $ballotId, ['draft', 'posted']);
            $kid  = $this->kingdomOf($b['scope_type'], $b['scope_id']);
            $old  = !empty($in['item_id']) ? $this->item((int) $in['item_id']) : null;
            if ($old !== null && $old['ballot_id'] !== $ballotId) {
                throw new BallotRefusal('That item is on another ballot.');
            }
            $type = $old['item_type'] ?? (string) ($in['item_type'] ?? '');
            if ($b['kind'] === 'election' ? $type !== 'office' : !in_array($type, ['corpora', 'motion', 'confidence', 'removal', 'poll', 'discussion'], true)) {
                throw new BallotRefusal('Choose what kind of item this is.');
            }
            $threshold = (string) ($in['threshold'] ?? ($type === 'poll' ? 'plurality' : 'majority'));
            $set       = [
                'title' => self::clip($in['title'] ?? '', 200), 'body_md' => self::orNull($in['body_md'] ?? '', 12000),
                'threshold' => in_array($threshold, ['majority', 'two_thirds', 'plurality'], true) ? $threshold : 'majority',
            ];
            if (in_array($type, ['corpora', 'motion', 'confidence', 'removal'], true) && $set['threshold'] === 'plurality') {
                $set['threshold'] = 'majority';
            }
            if ($type === 'office') {
                $key    = $old['office_key'] ?? (string) ($in['office_key'] ?? '');
                $office = BallotRules::offices($kid, $b['scope_type'])[$key] ?? throw new BallotRefusal('Choose an office.');
                if ($old === null && $this->row('SELECT item_id FROM ' . DB_PREFIX . 'ballot_item WHERE ballot_id = :b AND office_key = :o', ['b' => $ballotId, 'o' => $key]) !== null) {
                    throw new BallotRefusal($office['label'] . ' is already on this ballot.');
                }
                $set['office_key'] = $key;
                $set['title']      = $office['label'];
                if ($set['threshold'] === 'two_thirds') {
                    $set['threshold'] = 'majority';
                }
            }
            $proposal = $old !== null ? 0 : (int) (['corpora' => $in['proposal_id'] ?? 0, 'discussion' => $in['about_id'] ?? $in['proposal_id'] ?? 0][$type] ?? 0);
            if ($proposal && $b['scope_type'] !== 'kingdom') {
                throw new BallotRefusal('Only the kingdom\'s Althing can take up a proposal to change its corpora.');
            }
            if ($type === 'corpora' && !$proposal && !($old['proposal_id'] ?? 0)) {
                $set['snapshot_json'] = self::quotedChange($in);
            }
            if (in_array($type, ['confidence', 'removal'], true)) {
                $who = $this->player((int) ($in['subject_id'] ?? $old['subject_id'] ?? 0)) ?? throw new BallotRefusal('Choose the player this is about.');
                $set['subject_id'] = $who['mundane_id'];
                $key               = (string) ($in['office_key'] ?? $old['office_key'] ?? '');
                $office            = BallotRules::offices($kid, $b['scope_type'])[$key] ?? throw new BallotRefusal('Choose the office.');
                $set['office_key'] = $key;
                $set['title']      = $type === 'confidence' ? 'Confirm ' . $who['persona'] . ' as ' . $office['label'] : 'Remove ' . $who['persona'] . ' as ' . $office['label'];
            }
            if ($type === 'poll') {
                $options = array_values(array_filter(array_map(fn ($o) => self::clip($o, 200), (array) ($in['options'] ?? $old['options'] ?? [])), 'strlen'));
                if (count($options) < 2 || count($options) > 12 || count(array_unique($options)) !== count($options)) {
                    throw new BallotRefusal('Give two to twelve different choices.');
                }
                $set['options_json'] = json_encode($options, JSON_UNESCAPED_UNICODE);
            }
            return $this->atomically(function () use ($b, $uid, $ballotId, $kid, $old, $type, $set, $proposal) {
                if ($proposal) {
                    $snap                 = Ork3::$Lib->corpora->snapshot($kid, $proposal);
                    $set['proposal_id']   = $proposal;
                    $set['snapshot_json'] = json_encode($snap, JSON_UNESCAPED_UNICODE);
                    $set['title']         = self::clip($snap['title'], 200);
                    Ork3::$Lib->corpora->setVoteStatus($proposal, 'scheduled');
                } elseif (($old['proposal_id'] ?? 0) > 0) {
                    $set['title'] = $old['title'];
                }
                if ($set['title'] === '') {
                    throw new BallotRefusal('Give the item a title.');
                }
                if ($old !== null) {
                    $this->patch('ballot_item', 'item_id', $old['item_id'], $set);
                    $id = $old['item_id'];
                } else {
                    $n  = $this->row('SELECT COALESCE(MAX(sort_order), -1) + 1 AS n FROM ' . DB_PREFIX . 'ballot_item WHERE ballot_id = :b', ['b' => $ballotId]);
                    $id = $this->insert('ballot_item', $set + ['ballot_id' => $ballotId, 'item_type' => $type, 'sort_order' => (int) $n['n']]);
                }
                if ($b['status'] === 'posted') {
                    // An item added now has had notice only from now.
                    $this->refuseUnfit($old === null ? ['posted_at' => null] + $b : $b);
                    $this->log($ballotId, $uid, $old ? 'Item changed after posting' : 'Item added after posting', $set['title']);
                }
                return $id;
            });
        });
    }

    /**
     * A corpora change written straight onto the agenda. The corpora need not be on
     * file, and every part is optional: a title alone is a plain yes or no vote.
     */
    private static function quotedChange(array $in): ?string
    {
        $c = ['cite' => self::clip($in['cite'] ?? '', 80), 'original' => self::clip($in['original'] ?? '', 20000), 'text' => self::clip($in['text'] ?? '', 20000)];
        $c['op'] = $c['original'] === '' ? 'insert_after' : ($c['text'] === '' ? 'strike' : 'amend');
        $link    = self::url($in['link'] ?? '');
        $words   = $c['original'] !== '' || $c['text'] !== '';
        if (!$words && $c['cite'] === '' && $link === null) {
            return null;
        }
        return json_encode(['quoted' => $c, 'link' => $link, 'described' => $words ? CorporaOutline::describe([], [$c]) : []], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function removeItem(int $uid, int $itemId): void
    {
        $this->settled($this->item($itemId)['ballot_id'], function () use ($uid, $itemId) {
            $item = $this->item($itemId);
            $b    = $this->requireManage($uid, $item['ballot_id'], ['draft', 'posted']);
            $this->atomically(function () use ($uid, $b, $item, $itemId) {
                if ($item['proposal_id']) {
                    $this->releaseProposal($item['proposal_id'], $b['ballot_id']);
                }
                $this->run('DELETE FROM ' . DB_PREFIX . 'ballot_candidate WHERE item_id = :i', ['i' => $itemId]);
                $this->run('DELETE FROM ' . DB_PREFIX . 'ballot_item WHERE item_id = :i', ['i' => $itemId]);
                if ($b['status'] === 'posted') {
                    $this->refuseUnfit($b);
                    $this->log($b['ballot_id'], $uid, 'Item removed after posting', $item['title']);
                }
            });
        });
    }

    public function reorder(int $uid, int $ballotId, array $itemIds): void
    {
        $this->settled($ballotId, function () use ($uid, $ballotId, $itemIds) {
            $b = $this->requireManage($uid, $ballotId, ['draft', 'posted']);
            foreach (array_values(array_map('intval', $itemIds)) as $n => $id) {
                $this->run('UPDATE ' . DB_PREFIX . 'ballot_item SET sort_order = :n WHERE item_id = :i AND ballot_id = :b', ['n' => $n, 'i' => $id, 'b' => $b['ballot_id']]);
            }
        });
    }

    /** Puts a discussed item to the vote on the next Althing: an existing draft, or a new one. */
    public function carry(int $uid, int $itemId, int $toBallotId = 0): int
    {
        return $this->settled($this->item($itemId)['ballot_id'], function () use ($uid, $itemId, $toBallotId) {
            $item = $this->item($itemId);
            $b    = $this->requireManage($uid, $item['ballot_id'], ['posted', 'closed', 'certified']);
            if ($item['item_type'] !== 'discussion') {
                throw new BallotRefusal('Only a discussion item can be carried to a vote.');
            }
            if ($block = $this->carryBlock($item)) {
                throw new BallotRefusal($block);
            }
            return $this->atomically(function () use ($uid, $b, $item, $toBallotId) {
                if ($toBallotId) {
                    $this->hold($toBallotId, ['draft'], 'Choose a draft Althing of the same group.');
                    $to = $this->requireManage($uid, $toBallotId, ['draft']);
                    if ($to['kind'] !== 'althing' || $to['scope_type'] !== $b['scope_type'] || $to['scope_id'] !== $b['scope_id']) {
                        throw new BallotRefusal('Choose a draft Althing of the same group.');
                    }
                } else {
                    $from       = strtotime((string) ($b['vote_open_at'] ?? $b['vote_close_at'] ?? $b['meeting_at'] ?? self::now()));
                    $toBallotId = $this->start($uid, ['kind' => 'althing', 'scope_type' => $b['scope_type'], 'scope_id' => $b['scope_id'], 'title' => date('F Y', strtotime('first day of next month', $from)) . ' Althing']);
                }
                if ($this->row('SELECT item_id FROM ' . DB_PREFIX . 'ballot_item WHERE ballot_id = :b AND title = :t', ['b' => $toBallotId, 't' => $item['title']]) !== null) {
                    throw new BallotRefusal('That item is already on the Althing you chose.');
                }
                $raw = $this->row('SELECT * FROM ' . DB_PREFIX . 'ballot_item WHERE item_id = :i', ['i' => $item['item_id']]);
                $n   = $this->row('SELECT COALESCE(MAX(sort_order), -1) + 1 AS n FROM ' . DB_PREFIX . 'ballot_item WHERE ballot_id = :b', ['b' => $toBallotId]);
                if ($item['proposal_id']) {
                    // Voters read it as it stands now, not as it was discussed.
                    Ork3::$Lib->corpora->setVoteStatus($item['proposal_id'], 'finalized');
                    $snap                 = Ork3::$Lib->corpora->snapshot($b['scope_id'], $item['proposal_id']);
                    $raw['snapshot_json'] = json_encode($snap, JSON_UNESCAPED_UNICODE);
                    $raw['title']         = self::clip($snap['title'], 200);
                    Ork3::$Lib->corpora->setVoteStatus($item['proposal_id'], 'scheduled');
                }
                $this->insert('ballot_item', [
                    'ballot_id' => $toBallotId, 'sort_order' => (int) $n['n'], 'item_type' => $item['proposal_id'] ? 'corpora' : 'motion', 'title' => $raw['title'],
                    'body_md' => $raw['body_md'], 'proposal_id' => $raw['proposal_id'], 'snapshot_json' => $raw['snapshot_json'], 'threshold' => 'majority',
                ]);
                $this->log($b['ballot_id'], $uid, 'Carried to a vote', $item['title']);
                return $toBallotId;
            });
        });
    }

    // -- candidates --------------------------------------------------------------------------

    private function declaring(array $b): bool
    {
        $now = self::now();
        return $b['kind'] === 'election' && $b['status'] === 'posted' && ($b['declare_open_at'] ?? '') <= $now && $b['declare_close_at'] > $now;
    }

    /** A player declares for office, or edits their statement until voting opens. */
    public function declare(int $uid, int $itemId, string $statement, bool $attested): void
    {
        $this->settled($this->item($itemId)['ballot_id'], function () use ($uid, $itemId, $statement, $attested) {
            $item = $this->item($itemId);
            $b    = $this->load($item['ballot_id']);
            $mine = $this->row('SELECT * FROM ' . DB_PREFIX . 'ballot_candidate WHERE item_id = :i AND mundane_id = :m', ['i' => $itemId, 'm' => $uid]);
            if ($mine !== null && in_array($mine['status'], ['declared', 'qualified'], true) && $b['status'] === 'posted') {
                $this->patch('ballot_candidate', 'candidate_id', (int) $mine['candidate_id'], ['statement_md' => self::orNull($statement, 6000)]);
                return;
            }
            if ($item['item_type'] !== 'office' || !$this->declaring($b)) {
                throw new BallotRefusal('Declarations are not open.');
            }
            $this->requireResident($uid, $b);
            if (!$attested) {
                throw new BallotRefusal('Confirm that you meet the requirements for this office.');
            }
            if ($mine !== null && $mine['status'] === 'disqualified') {
                throw new BallotRefusal('You were found not to qualify: ' . $mine['decision_note'] . ' Talk to the officer running this election.');
            }
            $this->placeCandidate($itemId, $uid, $uid, $statement, true, $mine);
            $this->tellConductor($b, $this->persona($uid) . ' declared for ' . $item['title'] . '. Confirm whether they qualify.', '#candidates');
        });
    }

    /** An officer enters a declaration made in person, by the same deadline unless voting has not opened. */
    public function enterCandidate(int $uid, int $itemId, int $mundaneId, string $statement): void
    {
        $this->settled($this->item($itemId)['ballot_id'], function () use ($uid, $itemId, $mundaneId, $statement) {
            $item = $this->item($itemId);
            $b    = $this->requireManage($uid, $item['ballot_id'], ['draft', 'posted']);
            if ($item['item_type'] !== 'office') {
                throw new BallotRefusal('Candidates go on office elections.');
            }
            $this->requireResident($mundaneId, $b);
            $mine = $this->row('SELECT * FROM ' . DB_PREFIX . 'ballot_candidate WHERE item_id = :i AND mundane_id = :m', ['i' => $itemId, 'm' => $mundaneId]);
            if ($mine !== null && $mine['status'] !== 'withdrawn') {
                throw new BallotRefusal('They are already listed for this office.');
            }
            $this->placeCandidate($itemId, $mundaneId, $uid, $statement, false, $mine);
            $late = $b['declare_close_at'] !== null && $b['declare_close_at'] <= self::now();
            $this->log($b['ballot_id'], $uid, 'Candidate entered' . ($late ? ' after declarations closed' : ''), $this->persona($mundaneId) . ' for ' . $item['title']);
        });
    }

    private function ballotOf(int $candidateId): int
    {
        $r = $this->row('SELECT i.ballot_id FROM ' . DB_PREFIX . 'ballot_candidate c JOIN ' . DB_PREFIX . 'ballot_item i ON i.item_id = c.item_id WHERE c.candidate_id = :c', ['c' => $candidateId]);
        return (int) ($r['ballot_id'] ?? throw new BallotRefusal('That candidate was not found.'));
    }

    private function placeCandidate(int $itemId, int $mundaneId, int $by, string $statement, bool $attested, ?array $prior): void
    {
        $set = ['status' => 'declared', 'statement_md' => self::orNull($statement, 6000), 'attested' => (int) $attested, 'entered_by' => $by, 'declared_at' => self::now()];
        if ($prior !== null) {
            $this->patch('ballot_candidate', 'candidate_id', (int) $prior['candidate_id'], $set + ['decided_by' => 0, 'decided_at' => null, 'decision_note' => null]);
        } else {
            $this->insert('ballot_candidate', $set + ['item_id' => $itemId, 'mundane_id' => $mundaneId]);
        }
    }

    private function requireResident(int $mundaneId, array $b): void
    {
        $p = $this->player($mundaneId) ?? throw new BallotRefusal('Choose a player.');
        $home = $b['scope_type'] === 'park' ? $p['park_id'] : $p['kingdom_id'];
        if ($home !== $b['scope_id']) {
            throw new BallotRefusal($p['persona'] . ' is not a member of ' . $this->scopeName($b['scope_type'], $b['scope_id']) . '.');
        }
        if ($p['suspended']) {
            throw new BallotRefusal($p['persona'] . ' is suspended.');
        }
    }

    public function withdraw(int $uid, int $candidateId): void
    {
        $this->settled($this->ballotOf($candidateId), function () use ($uid, $candidateId) {
            $c = $this->row('SELECT c.*, i.ballot_id, i.title FROM ' . DB_PREFIX . 'ballot_candidate c JOIN ' . DB_PREFIX . 'ballot_item i ON i.item_id = c.item_id WHERE c.candidate_id = :c', ['c' => $candidateId]) ?? throw new BallotRefusal('That candidate was not found.');
            $b = $this->load((int) $c['ballot_id']);
            if ((int) $c['mundane_id'] !== $uid) {
                $this->requireManage($uid, (int) $c['ballot_id']);
            }
            if (!in_array($b['status'], ['draft', 'posted'], true)) {
                throw new BallotRefusal('Voting has begun, so the ballot can no longer change. Tell the officer running the election.');
            }
            if ($c['status'] === 'disqualified') {
                throw new BallotRefusal('This candidate was found not to qualify, and that decision stays on record.');
            }
            $this->patch('ballot_candidate', 'candidate_id', $candidateId, ['status' => 'withdrawn']);
            $this->log((int) $c['ballot_id'], $uid, 'Candidate withdrew', $this->persona((int) $c['mundane_id']) . ' for ' . $c['title']);
        });
    }

    public function decideCandidate(int $uid, int $candidateId, bool $qualified, string $note): void
    {
        $this->settled($this->ballotOf($candidateId), function () use ($uid, $candidateId, $qualified, $note) {
            $c = $this->row('SELECT c.*, i.ballot_id, i.title FROM ' . DB_PREFIX . 'ballot_candidate c JOIN ' . DB_PREFIX . 'ballot_item i ON i.item_id = c.item_id WHERE c.candidate_id = :c', ['c' => $candidateId]) ?? throw new BallotRefusal('That candidate was not found.');
            $b = $this->requireManage($uid, (int) $c['ballot_id'], ['draft', 'posted']);
            if ((int) $c['mundane_id'] === $uid) {
                throw BallotRefusal::notAllowed('Another officer decides whether you qualify.');
            }
            if ($c['status'] === 'withdrawn') {
                throw new BallotRefusal('They withdrew.');
            }
            $note  = self::clip($note, 300);
            $unmet = array_filter($this->candidateChecks($b, $this->item((int) $c['item_id']), $c), fn ($k) => $k['state'] === 'no');
            if ($note === '' && (!$qualified || $unmet)) {
                throw new BallotRefusal($qualified ? 'The ORK shows an unmet requirement. Say why they qualify.' : 'Say which requirement is not met.');
            }
            $this->patch('ballot_candidate', 'candidate_id', $candidateId, ['status' => $qualified ? 'qualified' : 'disqualified', 'decided_by' => $uid, 'decided_at' => self::now(), 'decision_note' => $note === '' ? null : $note]);
            $this->log((int) $c['ballot_id'], $uid, $qualified ? 'Candidate qualified' : 'Candidate did not qualify', $this->persona((int) $c['mundane_id']) . ' for ' . $c['title']);
            $this->notify((int) $c['mundane_id'], 'ballot', $qualified ? 'You are on the ballot for ' . $c['title'] . '.' : 'You did not qualify for ' . $c['title'] . ': ' . $note, 'Ballot/show/' . $c['ballot_id']);
        });
    }

    /** @return list<array{key: string, state: string, text: string, cite: string}> */
    public function candidateChecks(array $b, array $item, array $cand): array
    {
        $id    = (int) $cand['mundane_id'];
        $rules = $this->rules($b);
        $m     = $this->row('SELECT suspended, reeve_qualified_until, corpora_qualified_until FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :m', ['m' => $id]);
        if ($m === null) {
            return [];
        }
        $holds = $this->rows('SELECT o.role, o.park_id, COALESCE(p.name, k.name) AS org FROM ' . DB_PREFIX . 'officer o LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = o.park_id AND o.park_id > 0
                              LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = o.kingdom_id WHERE o.mundane_id = :m', ['m' => $id]);
        $kid  = $this->kingdomOf($b['scope_type'], $b['scope_id']);
        $asOf = substr((string) ($b['declare_close_at'] ?? self::now()), 0, 10);
        $out  = BallotRules::checkCandidate($rules, [
            'voter' => $rules['CandidateVoter'] ? $this->eligibility($b, $id)['eligible'] : null, 'reeve_until' => $m['reeve_qualified_until'], 'corpora_until' => $m['corpora_qualified_until'],
            'attested' => (bool) $cand['attested'], 'suspended' => (bool) $m['suspended'],
            'holds' => $rules['TwoTermLimit'] ? array_map(fn ($h) => $h['role'] . ' of ' . $h['org'], $holds) : [],
        ], $asOf);
        if (!empty($item['office']['class'])) {
            $ok    = ClassLevel::computeClassLevel($this->classCredits($id, $item['office']['class']))['Level'] >= 6;
            $out[] = ['key' => 'level', 'state' => $ok ? 'yes' : 'no', 'text' => '6th level ' . $item['office']['class'], 'cite' => $kid === 17 ? 'IV.2.6.c' : ''];
        }
        return $out;
    }

    // -- the roll ------------------------------------------------------------------------------

    private static function onRollSql(string $r): string
    {
        return '(' . $r . '.override = \'added\' OR (' . $r . '.override IS NULL AND ' . $r . '.eligible = 1))';
    }

    /** Whether the ORK can work out this kingdom's voters by itself. */
    public function rollIsAutomatic(array $b): bool
    {
        return in_array($this->kingdomOf($b['scope_type'], (int) $b['scope_id']), VotingRules::supportedKingdomIds(), true);
    }

    /** @return list<array<string, mixed>> report rows, 'ok' set for this ballot's kind of vote */
    private function eligibilityReport(array $b, int $mundaneId = 0): array
    {
        $req = ['KingdomId' => $this->kingdomOf($b['scope_type'], (int) $b['scope_id'])];
        if ($b['scope_type'] === 'park') {
            $req['ParkId'] = (int) $b['scope_id'];
        }
        if ($mundaneId) {
            $req['MundaneId'] = $mundaneId;
        }
        $r    = Ork3::$Lib->report->GetVotingEligible($req);
        $rows = [];
        foreach ($r['Players'] as $p) {
            $p['ok']     = (bool) ($b['scope_type'] === 'park' && isset($p['ProvinceEligible']) ? $p['ProvinceEligible'] : $p['VotingEligible']);
            $p['needed'] = (int) $r['AttendanceRequired'];
            $p['months'] = (int) $r['MonthsWindow'];
            $rows[]      = $p;
        }
        return $rows;
    }

    /** Whether one player may vote and, if not, what the ORK shows is missing. */
    public function eligibility(array $b, int $uid): array
    {
        if (!$this->rollIsAutomatic($b)) {
            return ['eligible' => null, 'missing' => []];
        }
        $p = $this->eligibilityReport($b, $uid)[0] ?? null;
        if ($p === null) {
            return ['eligible' => false, 'missing' => ['You are not an active member of ' . $this->scopeName($b['scope_type'], (int) $b['scope_id']) . '.']];
        }
        $missing = [];
        if ($p['Suspended']) {
            $missing[] = 'You are suspended.';
        }
        if (!$p['Waivered']) {
            $missing[] = 'No waiver is on file.';
        }
        if (!$p['DuesOk']) {
            $missing[] = 'Dues are not current.';
        }
        if (!$p['MembershipOk']) {
            $missing[] = 'You joined your park on ' . date('M j, Y', strtotime((string) $p['MemberSince'])) . ', which is too recent.';
        }
        $count = $b['scope_type'] === 'park' && isset($p['ParkAttCount']) ? $p['ParkAttCount'] : $p['AttCount'];
        if ($count < $p['needed']) {
            $missing[] = $count . ' of ' . $p['needed'] . ' sign-ins in the last ' . $p['months'] . ' months.';
        }
        return ['eligible' => $p['ok'], 'missing' => $p['ok'] ? [] : ($missing ?: ['The voting-eligibility report does not list you.'])];
    }

    /** Adds everyone the report finds eligible. Never removes or alters a row. */
    private function fillRoll(array $b): void
    {
        if (!$this->rollIsAutomatic($b)) {
            return;
        }
        $values = [];
        foreach ($this->eligibilityReport($b) as $p) {
            if ($p['ok']) {
                $values[] = '(' . (int) $b['ballot_id'] . ',' . (int) $p['MundaneId'] . ',' . (int) $p['ParkId'] . ',1)';
            }
        }
        foreach (array_chunk($values, 500) as $chunk) {
            $this->run('INSERT INTO ' . DB_PREFIX . 'ballot_roll (ballot_id, mundane_id, park_id, eligible) VALUES ' . implode(',', $chunk) . ' ON DUPLICATE KEY UPDATE eligible = 1');
        }
    }

    /** The roll as the report stands now, keeping officers' corrections. Only before anyone has voted. */
    private function rebuildRoll(array $b): void
    {
        if ($this->rollIsAutomatic($b)) {
            $this->run('DELETE FROM ' . DB_PREFIX . 'ballot_roll WHERE ballot_id = :b AND override IS NULL', ['b' => $b['ballot_id']]);
            $this->fillRoll($b);
        }
    }

    /** Before voting opens the list is rebuilt; once open it can only grow, or a vote already cast would be forgotten. */
    public function refreshRoll(int $uid, int $ballotId): int
    {
        return $this->settled($ballotId, function () use ($uid, $ballotId) {
            $b = $this->requireManage($uid, $ballotId, ['draft', 'posted', 'open']);
            if (!$this->rollIsAutomatic($b)) {
                throw new BallotRefusal('The ORK has no voting-eligibility rule for this kingdom.');
            }
            return $this->atomically(function () use ($b, $ballotId) {
                if ($b['status'] === 'open') {
                    $this->fillRoll($b);
                } else {
                    $this->rebuildRoll($b);
                }
                return count($this->rollIds($ballotId));
            });
        });
    }

    /** For a kingdom with no eligibility rule: start from members who signed in within six months. */
    public function seedRoll(int $uid, int $ballotId): int
    {
        return $this->settled($ballotId, function () use ($uid, $ballotId) {
            $b = $this->requireManage($uid, $ballotId, ['draft', 'posted']);
            if ($this->rollIsAutomatic($b)) {
                throw new BallotRefusal('The ORK works out the voters for this kingdom.');
            }
            $this->run('INSERT IGNORE INTO ' . DB_PREFIX . 'ballot_roll (ballot_id, mundane_id, park_id, eligible, override, override_note, override_by)
                        SELECT ' . $ballotId . ', m.mundane_id, m.park_id, 0, \'added\', \'Active member\', ' . $uid . ' FROM ' . DB_PREFIX . 'mundane m
                        WHERE m.' . ($b['scope_type'] === 'park' ? 'park_id' : 'kingdom_id') . ' = :s AND m.active = 1 AND m.suspended = 0 AND m.is_legend = 0
                        AND EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'attendance a WHERE a.mundane_id = m.mundane_id AND a.date >= :d)', ['s' => $b['scope_id'], 'd' => date('Y-m-d', strtotime('-6 months'))]);
            $n = count($this->rollIds($ballotId));
            $this->log($ballotId, $uid, 'Roll started from active members', $n . ' on the roll');
            return $n;
        });
    }

    /** @return list<int> */
    private function rollIds(int $ballotId): array
    {
        return array_map('intval', array_column($this->rows('SELECT mundane_id FROM ' . DB_PREFIX . 'ballot_roll r WHERE r.ballot_id = :b AND ' . self::onRollSql('r'), ['b' => $ballotId]), 'mundane_id'));
    }

    /** Officer's correction to the roll, with a reason that is kept. */
    public function overrideRoll(int $uid, int $ballotId, int $mundaneId, string $to, string $note): void
    {
        $this->settled($ballotId, function () use ($uid, $ballotId, $mundaneId, $to, $note) {
            $b    = $this->requireManage($uid, $ballotId, ['draft', 'posted', 'open']);
            $note = self::clip($note, 300);
            $p    = $this->player($mundaneId) ?? throw new BallotRefusal('Choose a player.');
            if (!in_array($to, ['added', 'removed', 'clear'], true)) {
                throw new BallotRefusal('Choose whether to add or remove them.');
            }
            if ($to !== 'clear' && $note === '') {
                throw new BallotRefusal('Say why. The reason is kept with the roll.');
            }
            $this->atomically(function () use ($uid, $b, $ballotId, $mundaneId, $to, $note, $p) {
                $r = $this->row('SELECT * FROM ' . DB_PREFIX . 'ballot_roll WHERE ballot_id = :b AND mundane_id = :m FOR UPDATE', ['b' => $ballotId, 'm' => $mundaneId]);
                if (($r['voted_method'] ?? null) !== null) {
                    throw new BallotRefusal($p['persona'] . ' has already voted, and a secret ballot cannot be taken back.');
                }
                if ($to === 'added' && ($b['scope_type'] === 'park' ? $p['park_id'] : $p['kingdom_id']) !== $b['scope_id']) {
                    throw new BallotRefusal($p['persona'] . ' is not a member of ' . $this->scopeName($b['scope_type'], $b['scope_id']) . '.');
                }
                $set = ['override' => $to === 'clear' ? null : $to, 'override_note' => $to === 'clear' ? null : $note, 'override_by' => $to === 'clear' ? 0 : $uid];
                if ($r === null) {
                    $this->insert('ballot_roll', $set + ['ballot_id' => $ballotId, 'mundane_id' => $mundaneId, 'park_id' => $p['park_id'], 'eligible' => 0]);
                } else {
                    $this->run('UPDATE ' . DB_PREFIX . 'ballot_roll SET override = :override, override_note = :override_note, override_by = :override_by WHERE ballot_id = ' . $ballotId . ' AND mundane_id = ' . $mundaneId, $set);
                }
                $this->log($ballotId, $uid, ['added' => 'Added to the roll', 'removed' => 'Removed from the roll', 'clear' => 'Roll correction undone'][$to], $p['persona'] . ($note !== '' ? ': ' . $note : ''));
            });
        });
    }

    /** The roll by park, with who has voted. For the officers running the vote. */
    public function roll(int $uid, int $ballotId): array
    {
        $this->requireManage($uid, $ballotId);
        $rows  = $this->rows('SELECT r.*, ' . self::onRollSql('r') . ' AS on_roll, m.persona, p.name AS park FROM ' . DB_PREFIX . 'ballot_roll r
                              LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = r.mundane_id LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = r.park_id
                              WHERE r.ballot_id = :b ORDER BY p.name, m.persona', ['b' => $ballotId]);
        $by    = $this->players(array_column($rows, 'override_by'));
        $parks = [];
        foreach ($rows as &$r) {
            $r = [
                'mundane_id' => (int) $r['mundane_id'], 'persona' => trim((string) $r['persona']) ?: 'Player ' . $r['mundane_id'], 'park' => (string) $r['park'], 'on_roll' => (bool) $r['on_roll'],
                'override' => $r['override'], 'note' => (string) $r['override_note'], 'by' => $by[(int) $r['override_by']]['persona'] ?? '', 'voted' => $r['voted_method'],
            ];
            if ($r['on_roll']) {
                $parks[$r['park']] ??= ['park' => $r['park'], 'voters' => 0, 'voted' => 0];
                $parks[$r['park']]['voters']++;
                $parks[$r['park']]['voted'] += $r['voted'] ? 1 : 0;
            }
        }
        return ['rows' => $rows, 'parks' => array_values($parks)];
    }

    /** @return array{voters: int, voted: int, paper: int} */
    public function turnout(int $ballotId): array
    {
        $r = $this->row('SELECT SUM(' . self::onRollSql('r') . ') AS voters, SUM(voted_method IS NOT NULL) AS voted, SUM(voted_method = \'paper\') AS paper FROM ' . DB_PREFIX . 'ballot_roll r WHERE r.ballot_id = :b', ['b' => $ballotId]);
        return ['voters' => (int) $r['voters'], 'voted' => (int) $r['voted'], 'paper' => (int) $r['paper']];
    }

    // -- class guilds ----------------------------------------------------------------------------

    private function classCredits(int $mundaneId, string $class): float
    {
        $r = $this->row('SELECT (SELECT COALESCE(SUM(a.credits), 0) FROM ' . DB_PREFIX . 'attendance a WHERE a.mundane_id = :m AND a.class_id = c.class_id)
                              + (SELECT COALESCE(SUM(b.credits), 0) FROM ' . DB_PREFIX . 'bonus_credit b WHERE b.mundane_id = :n AND b.class_id = c.class_id AND b.revoked_at IS NULL)
                              + (SELECT COALESCE(SUM(r.reconciled), 0) FROM ' . DB_PREFIX . 'class_reconciliation r WHERE r.mundane_id = :o AND r.class_id = c.class_id) AS n
                         FROM ' . DB_PREFIX . 'class c WHERE c.name = :c', ['m' => $mundaneId, 'n' => $mundaneId, 'o' => $mundaneId, 'c' => $class]);
        return (float) ($r['n'] ?? 0);
    }

    /** In a class guild: a credit in the class in the last 12 months, or 6th level (KCG IV.2.5). */
    public function inGuild(int $mundaneId, string $class): bool
    {
        $recent = $this->row('SELECT a.attendance_id FROM ' . DB_PREFIX . 'attendance a JOIN ' . DB_PREFIX . 'class c ON c.class_id = a.class_id
                              WHERE a.mundane_id = :m AND c.name = :c AND a.credits > 0 AND a.date >= :d LIMIT 1', ['m' => $mundaneId, 'c' => $class, 'd' => date('Y-m-d', strtotime('-12 months'))]);
        return $recent !== null || ClassLevel::computeClassLevel($this->classCredits($mundaneId, $class))['Level'] >= 6;
    }

    /** The items $uid votes on: everything with a choice, less other classes' guild contests. */
    private function itemsFor(int $uid, array $b): array
    {
        return array_values(array_filter($this->items($b), fn ($i) => $i['format'] !== 'none' && (empty($i['office']['class']) || $this->inGuild($uid, $i['office']['class']))));
    }

    // -- voting ------------------------------------------------------------------------------------

    /**
     * Where $uid stands: can | voted | not_eligible | guest | not_open.
     *
     * @return array{state: string, method: ?string, missing: list<string>, item_ids: list<int>}
     */
    public function voterState(int $uid, array $b): array
    {
        $out = ['state' => 'not_open', 'method' => null, 'missing' => [], 'item_ids' => []];
        if (!in_array($b['status'], ['posted', 'open', 'closed', 'certified'], true)) {
            return $out;
        }
        if ($uid <= 0) {
            return ['state' => 'guest'] + $out;
        }
        $r = $this->row('SELECT r.*, ' . self::onRollSql('r') . ' AS on_roll FROM ' . DB_PREFIX . 'ballot_roll r WHERE r.ballot_id = :b AND r.mundane_id = :m', ['b' => $b['ballot_id'], 'm' => $uid]);
        if (($r['voted_method'] ?? null) !== null) {
            return ['state' => 'voted', 'method' => $r['voted_method']] + $out;
        }
        if (in_array($b['status'], ['closed', 'certified'], true)) {
            return $out;
        }
        $ok = $r !== null && (bool) $r['on_roll'];
        if (!$ok && ($r['override'] ?? null) === 'removed') {
            return ['state' => 'not_eligible', 'missing' => ['An officer took you off the roll: ' . $r['override_note']]] + $out;
        }
        if (!$ok) {
            $e  = $this->eligibility($b, $uid);
            $ok = $e['eligible'] === true;
            if (!$ok) {
                return ['state' => 'not_eligible', 'missing' => $e['eligible'] === null ? ['You are not on the roll of voters.'] : $e['missing']] + $out;
            }
        }
        if ($b['status'] !== 'open') {
            return ['state' => 'eligible'] + $out;
        }
        return ['state' => 'can', 'item_ids' => array_column($this->itemsFor($uid, $b), 'item_id')] + $out;
    }

    /**
     * Records one voter's whole ballot. Anything left blank is an abstention, so
     * every item's votes add up to the number of voters.
     *
     * @param array<string|int, string> $choices item_id => choice
     */
    public function cast(int $uid, int $ballotId, array $choices): void
    {
        $b = $this->load($ballotId) ?? throw new BallotRefusal('That ballot was not found.');
        if ($b['status'] !== 'open') {
            throw new BallotRefusal($b['status'] === 'posted' ? 'Voting has not opened yet.' : 'Voting has closed.');
        }
        $state = $this->voterState($uid, $b);
        if ($state['state'] === 'voted') {
            throw new BallotRefusal($state['method'] === 'paper' ? 'You are marked as having voted on paper.' : 'You have already voted.');
        }
        if ($state['state'] !== 'can') {
            throw BallotRefusal::notAllowed('You are not eligible to vote. ' . implode(' ', $state['missing']));
        }
        $votes = [];
        foreach ($this->itemsFor($uid, $b) as $item) {
            $pick = (string) ($choices[$item['item_id']] ?? '');
            $pick = $pick === '' ? 'abstain' : $pick;
            if (!array_key_exists($pick, self::choices($item))) {
                throw new BallotRefusal('Choose one of the listed answers for ' . $item['title'] . '.');
            }
            $votes[$item['item_id']] = $pick;
        }
        if (!$votes) {
            throw new BallotRefusal('There is nothing on this ballot for you to vote on.');
        }
        $park = (int) ($this->player($uid)['park_id'] ?? 0);

        $this->atomically(function () use ($uid, $ballotId, $votes, $park) {
            $lock = $this->row('SELECT status, vote_close_at FROM ' . DB_PREFIX . 'ballot WHERE ballot_id = :b LOCK IN SHARE MODE', ['b' => $ballotId]);
            if ($lock['status'] !== 'open' || $lock['vote_close_at'] <= self::now()) {
                throw new BallotRefusal('Voting has closed.');
            }
            // Someone who became eligible after voting opened is not on the roll yet.
            $this->run('INSERT IGNORE INTO ' . DB_PREFIX . 'ballot_roll (ballot_id, mundane_id, park_id, eligible) VALUES (' . $ballotId . ', ' . $uid . ', ' . $park . ', 1)');
            $r = $this->row('SELECT voted_method, override FROM ' . DB_PREFIX . 'ballot_roll WHERE ballot_id = :b AND mundane_id = :m FOR UPDATE', ['b' => $ballotId, 'm' => $uid]);
            if ($r['voted_method'] !== null || $r['override'] === 'removed') {
                throw new BallotRefusal('You have already voted.');
            }
            $this->run('UPDATE ' . DB_PREFIX . 'ballot_roll SET eligible = 1, voted_method = \'online\', voted_on = :d WHERE ballot_id = ' . $ballotId . ' AND mundane_id = ' . $uid, ['d' => date('Y-m-d')]);
            $values = [];
            $params = [];
            foreach ($votes as $itemId => $pick) {
                $n               = count($values);
                $values[]        = '(\'' . bin2hex(random_bytes(16)) . '\', ' . (int) $itemId . ', :c' . $n . ')';
                $params['c' . $n] = $pick;
            }
            $this->run('INSERT INTO ' . DB_PREFIX . 'ballot_cast (cast_id, item_id, choice) VALUES ' . implode(', ', $values), $params);
        });
    }

    /** Holds the ballot for the rest of the transaction. Call it first, so everything read after it is settled. */
    private function hold(int $ballotId, array $statuses, string $refusal): void
    {
        $lock = $this->row('SELECT status FROM ' . DB_PREFIX . 'ballot WHERE ballot_id = :b FOR UPDATE', ['b' => $ballotId]);
        if (!in_array($lock['status'] ?? '', $statuses, true)) {
            throw new BallotRefusal($refusal);
        }
    }

    /**
     * Marks a voter as voting on paper at the table, which closes online voting to them.
     * Counts already entered were of other ballots, so they must be entered again.
     */
    public function paperVoter(int $uid, int $ballotId, int $mundaneId, bool $voted): void
    {
        $b = $this->requireManage($uid, $ballotId, ['open', 'closed']);
        $cleared = $this->atomically(function () use ($ballotId, $mundaneId, $voted) {
            $this->hold($ballotId, ['open', 'closed'], 'It has already been certified.');
            $r = $this->row('SELECT voted_method, ' . self::onRollSql('r') . ' AS on_roll FROM ' . DB_PREFIX . 'ballot_roll r WHERE r.ballot_id = :b AND r.mundane_id = :m FOR UPDATE', ['b' => $ballotId, 'm' => $mundaneId]);
            if ($r === null || !$r['on_roll']) {
                throw new BallotRefusal('They are not on the roll. Add them first.');
            }
            if ($r['voted_method'] === 'online') {
                throw new BallotRefusal('They have already voted online.');
            }
            if (($r['voted_method'] === 'paper') === $voted) {
                return false;
            }
            $this->run('UPDATE ' . DB_PREFIX . 'ballot_roll SET voted_method = :v, voted_on = :d WHERE ballot_id = ' . $ballotId . ' AND mundane_id = ' . $mundaneId, ['v' => $voted ? 'paper' : null, 'd' => $voted ? date('Y-m-d') : null]);
            $items = 'item_id IN (SELECT item_id FROM ' . DB_PREFIX . 'ballot_item WHERE ballot_id = :b)';
            if ($this->paperBlock($ballotId) !== '' || $this->row('SELECT item_id FROM ' . DB_PREFIX . 'ballot_paper WHERE ' . $items . ' LIMIT 1', ['b' => $ballotId]) === null) {
                return false; // the counts are missing or wrong already, and certifying waits for them
            }
            $this->run('DELETE FROM ' . DB_PREFIX . 'ballot_paper WHERE ' . $items, ['b' => $ballotId]);
            $this->forgetTies($ballotId);
            return true;
        });
        $this->log($ballotId, $uid, $voted ? 'Marked as voting on paper' : 'Paper vote unmarked', $this->persona($mundaneId) . ($cleared ? '. The paper counts were cleared, to be entered again.' : ''));
    }

    /** A tie broken on the old counts may no longer be a tie, or not the same one. */
    private function forgetTies(int $ballotId): void
    {
        $this->run('UPDATE ' . DB_PREFIX . 'ballot_item SET winner_choice = NULL, tiebreak_by = NULL, tiebreak_note = NULL WHERE ballot_id = :b', ['b' => $ballotId]);
    }

    /** @param array<string|int, array<string, int>> $counts item => choice => votes */
    public function savePaperCounts(int $uid, int $ballotId, array $counts): void
    {
        $b = $this->requireManage($uid, $ballotId, ['closed']);
        $this->atomically(function () use ($uid, $b, $ballotId, $counts) {
            $this->hold($ballotId, ['closed'], 'It has already been certified.');
            $paper = $this->turnout($ballotId)['paper'];
            foreach ($this->items($b) as $item) {
                $given = $counts[$item['item_id']] ?? null;
                if (!is_array($given) || $item['format'] === 'none') {
                    continue;
                }
                $rows = [];
                foreach (array_keys(self::choices($item)) as $key) {
                    $n = $given[$key] ?? 0;
                    if (!is_numeric($n) || $n < 0 || (int) $n != $n) {
                        throw new BallotRefusal('Counts must be whole numbers.');
                    }
                    $rows[$key] = (int) $n;
                }
                if (array_sum($rows) > $paper) {
                    throw new BallotRefusal($item['title'] . ' has ' . array_sum($rows) . ' paper votes, but only ' . $paper . ($paper === 1 ? ' person is' : ' people are') . ' marked as voting on paper.');
                }
                $this->run('DELETE FROM ' . DB_PREFIX . 'ballot_paper WHERE item_id = :i', ['i' => $item['item_id']]);
                foreach ($rows as $key => $n) {
                    $this->insert('ballot_paper', ['item_id' => $item['item_id'], 'choice' => $key, 'votes' => $n, 'entered_by' => $uid]);
                }
            }
            $this->forgetTies($ballotId);
            $this->log($ballotId, $uid, 'Paper counts entered');
        });
    }

    // -- counting ---------------------------------------------------------------------------------------

    /**
     * Counts and the result for each item, or null while voting could still change
     * them. $uid sees uncertified counts only if they run the ballot.
     *
     * @return array<int, array<string, mixed>>|null item_id => result
     */
    public function results(array $b, bool $manager): ?array
    {
        return $b['status'] === 'certified' || ($manager && $b['status'] === 'closed') ? $this->tally($b) : null;
    }

    /**
     * Counts so far while voting is open, for the officer running it, so they can help
     * when something goes wrong. That is the Prime Minister of the group that is voting,
     * or the next officer in line when they are on the ballot. Null for anyone else.
     */
    public function progress(int $uid, array $b): ?array
    {
        if ($b['status'] !== 'open' || $uid <= 0) {
            return null;
        }
        $s    = $this->standing($uid, $b);
        $runs = $s['conductor'] !== null ? $s['conductor']['mundane_id'] === $uid : $s['manage']; // no officer in line: whoever has authority
        return $runs ? $this->tally($b) : null;
    }

    private function tally(array $b): array
    {
        $id    = $b['ballot_id'];
        $votes = [];
        foreach ($this->rows('SELECT c.item_id, c.choice, COUNT(*) AS n FROM ' . DB_PREFIX . 'ballot_cast c JOIN ' . DB_PREFIX . 'ballot_item i ON i.item_id = c.item_id WHERE i.ballot_id = :b GROUP BY c.item_id, c.choice', ['b' => $id]) as $r) {
            $votes[(int) $r['item_id']][$r['choice']] = (int) $r['n'];
        }
        $paper = [];
        foreach ($this->rows('SELECT p.item_id, p.choice, p.votes FROM ' . DB_PREFIX . 'ballot_paper p JOIN ' . DB_PREFIX . 'ballot_item i ON i.item_id = p.item_id WHERE i.ballot_id = :b', ['b' => $id]) as $r) {
            $paper[(int) $r['item_id']][$r['choice']] = (int) $r['votes'];
        }
        $out      = [];
        $officers = $this->officers($b['scope_type'], $b['scope_id']);
        foreach ($this->items($b) as $item) {
            $choices = self::choices($item);
            if (!$choices) {
                continue;
            }
            $i      = $item['item_id'];
            $counts = [];
            foreach (array_keys($choices) as $key) {
                $counts[$key] = ($votes[$i][$key] ?? 0) + ($paper[$i][$key] ?? 0);
            }
            $r = BallotRules::decide($item['format'], $item['threshold'], $counts);
            if ($r['outcome'] === 'tied') {
                $subjects       = array_merge([$item['subject_id']], array_column($item['standing'], 'mundane_id'));
                $r['breaker']   = BallotRules::tieBreaker($officers, $subjects);
                if ($r['breaker']) {
                    $r['breaker']['persona'] = $this->persona($r['breaker']['mundane_id']);
                }
                if ($item['winner_choice'] !== null) {
                    $r['winner']  = $item['winner_choice'];
                    $r['outcome'] = $item['format'] === 'yesno' ? ($item['winner_choice'] === 'yes' ? 'passed' : 'failed') : 'elected';
                    $r['broken']  = true;
                }
            }
            $r['label']  = $choices[$r['winner'] ?? ''] ?? '';
            $r['counts'] = $counts;
            $r['paper']  = $paper[$i] ?? [];
            $out[$i]     = $r;
        }
        return $out;
    }

    /** The officer who breaks ties decides; whoever runs the ballot may record a decision made in person. */
    public function breakTie(int $uid, int $itemId, string $choice, string $note): void
    {
        $item = $this->item($itemId);
        $b    = $this->load($item['ballot_id']);
        $this->atomically(function () use ($uid, $itemId, $choice, $note, $item, $b) {
            $this->hold($item['ballot_id'], ['closed'], 'There is no tie to break here.');
            $r       = $this->results($b, true)[$itemId] ?? null;
            $breaker = $r['breaker'] ?? null;
            if ($r === null || !isset($r['leaders']) || !in_array($choice, $r['leaders'], true) || ($r['outcome'] !== 'tied' && empty($r['broken']))) {
                throw new BallotRefusal('There is no tie to break here.');
            }
            if ($wait = $this->paperBlock($item['ballot_id'])) {
                throw new BallotRefusal($wait);
            }
            $note = self::clip($note, 300);
            $by   = $breaker['mundane_id'] ?? $uid;
            if ($uid !== $by || $breaker === null) {
                $this->requireManage($uid, $item['ballot_id'], ['closed']);
                if ($note === '') {
                    throw new BallotRefusal('Say who decided and when.');
                }
            }
            $this->patch('ballot_item', 'item_id', $itemId, ['winner_choice' => $choice, 'tiebreak_by' => $by, 'tiebreak_note' => $note === '' ? null : $note]);
            $this->log($item['ballot_id'], $uid, 'Tie broken', $item['title'] . ': ' . (self::choices($item)[$choice] ?? $choice));
        });
    }

    /** Why the paper counts cannot be relied on yet, or '' when they can (or there are none). */
    public function paperBlock(int $ballotId): string
    {
        $paper = $this->turnout($ballotId)['paper'];
        $most  = $this->row('SELECT MAX(n) AS n FROM (SELECT SUM(p.votes) AS n FROM ' . DB_PREFIX . 'ballot_paper p JOIN ' . DB_PREFIX . 'ballot_item i ON i.item_id = p.item_id WHERE i.ballot_id = :b GROUP BY p.item_id) t', ['b' => $ballotId])['n'] ?? null;
        if ($paper > 0 && $most === null) {
            return $paper . ' ' . ($paper === 1 ? 'person' : 'people') . ' voted on paper. Enter the paper counts.';
        }
        if ((int) $most > $paper) {
            return 'There are more paper votes than people marked as voting on paper. Correct the paper counts.';
        }
        return '';
    }

    /** What must be settled before certifying. */
    public function certifyBlocks(array $b): array
    {
        $out     = [];
        $results = $this->results($b, true) ?? [];
        $paper   = $this->paperBlock($b['ballot_id']);
        if ($paper !== '') {
            $out[] = $paper;
        }
        foreach ($this->items($b) as $item) {
            $r = $results[$item['item_id']] ?? null;
            if (($r['outcome'] ?? '') === 'tied') {
                $out[] = $item['title'] . ' is tied.' . ($r['breaker'] ? ' ' . $r['breaker']['persona'] . ' (' . $r['breaker']['role'] . ') breaks it.' : '');
            }
        }
        return $out;
    }

    public function certify(int $uid, int $ballotId): void
    {
        $b = $this->requireManage($uid, $ballotId, ['closed']);
        $passed = [];
        $this->atomically(function () use ($uid, $b, $ballotId, &$passed) {
            $this->hold($ballotId, ['closed'], 'It has already been certified.');
            if ($blocks = $this->certifyBlocks($b)) {
                throw new BallotRefusal($blocks[0]);
            }
            $results = $this->results($b, true) ?? [];
            foreach ($this->items($b) as $item) {
                $r = $results[$item['item_id']] ?? null;
                if ($item['item_type'] === 'corpora' && ($r['outcome'] ?? '') === 'passed') {
                    $passed[] = (int) $item['proposal_id'];
                }
                if ($r !== null) {
                    $this->patch('ballot_item', 'item_id', $item['item_id'], ['outcome' => $r['outcome'], 'winner_choice' => $r['winner'], 'counts_json' => json_encode($r['counts'])]);
                }
                if ($item['proposal_id'] && $item['item_type'] === 'corpora') {
                    Ork3::$Lib->corpora->setVoteStatus($item['proposal_id'], ($r['outcome'] ?? '') === 'passed' ? 'passed' : 'failed');
                } elseif ($item['proposal_id']) {
                    $this->releaseProposal($item['proposal_id'], $ballotId);
                }
            }
            $now = self::now();
            $this->patch('ballot', 'ballot_id', $ballotId, ['status' => 'certified', 'certified_at' => $now, 'updated_at' => $now]);
            $this->log($ballotId, $uid, 'Certified');
        });
        Ork3::$Lib->dangeraudit->audit(__METHOD__, ['by_whom_id' => $uid, 'BallotId' => $ballotId], ucfirst($b['scope_type']), $b['scope_id'], null, ['Title' => $b['title']]);
        if ($passed) {
            $write = array_intersect($passed, array_map('intval', array_column(Ork3::$Lib->corpora->awaitingIncorporation($b['scope_id']), 'proposal_id')));
            if ($write) {
                Ork3::$Lib->corpora->announcePassed($b['scope_id'], count($write));
            }
        }
    }

    /** A new draft election between the leaders of an item that reached no majority. */
    public function runoff(int $uid, int $itemId): int
    {
        $item = $this->item($itemId);
        $b    = $this->requireManage($uid, $item['ballot_id'], ['certified']);
        if ($item['outcome'] !== 'runoff' || $item['item_type'] !== 'office') {
            throw new BallotRefusal('This item does not need a run-off.');
        }
        $leaders = $this->results($b, true)[$itemId]['leaders'];
        return $this->atomically(function () use ($uid, $b, $item, $leaders) {
            $now = self::now();
            $bid = $this->start($uid, ['kind' => 'election', 'scope_type' => $b['scope_type'], 'scope_id' => $b['scope_id'], 'title' => 'Run-off: ' . $item['title'], 'offices' => [$item['office_key']]]);
            $set = BallotRules::suggestDates('election', $b['scope_type'] === 'park', $this->rules($b), time(), true);
            $this->patch('ballot', 'ballot_id', $bid, ['declare_close_at' => $now] + $set);
            $new = $this->row('SELECT item_id FROM ' . DB_PREFIX . 'ballot_item WHERE ballot_id = :b', ['b' => $bid]);
            foreach ($item['standing'] as $c) {
                if (in_array((string) $c['candidate_id'], $leaders, true)) {
                    $this->insert('ballot_candidate', ['item_id' => $new['item_id'], 'mundane_id' => $c['mundane_id'], 'status' => 'qualified', 'statement_md' => $c['statement_md'], 'attested' => $c['attested'],
                        'entered_by' => $uid, 'declared_at' => $now, 'decided_by' => $uid, 'decided_at' => $now, 'decision_note' => 'Run-off from ' . $b['title']]);
                }
            }
            $this->log($b['ballot_id'], $uid, 'Run-off started', $item['title']);
            return $bid;
        });
    }

    /** The player a certified item puts in office and the ORK role to seat them in, or null. */
    public static function seating(array $item): ?array
    {
        $role = $item['office']['seat'] ?? null;
        $id   = 0;
        $name = '';
        if ($item['item_type'] === 'office' && in_array($item['outcome'], ['elected', 'passed'], true)) {
            foreach ($item['standing'] as $c) {
                if ($item['outcome'] === 'passed' || (string) $c['candidate_id'] === (string) $item['winner_choice']) {
                    [$id, $name] = [$c['mundane_id'], $c['persona']];
                    break;
                }
            }
        } elseif ($item['item_type'] === 'confidence' && $item['outcome'] === 'passed') {
            $id = $item['subject_id'];
        }
        return $role !== null && $id ? ['role' => $role, 'mundane_id' => $id, 'persona' => $name] : null;
    }

    /** Makes the winner the officer of record. Done when they take office, not when they win. */
    public function seat(int $uid, int $itemId, string $token): void
    {
        $item = $this->item($itemId);
        $b    = $this->requireManage($uid, $item['ballot_id'], ['certified']);
        $seat = self::seating($item);
        if ($seat === null || $item['seated_at'] !== null) {
            throw new BallotRefusal('There is no one to seat here.');
        }
        $req = ['Token' => $token, 'KingdomId' => $this->kingdomOf($b['scope_type'], $b['scope_id']), 'MundaneId' => $seat['mundane_id'], 'Role' => $seat['role']];
        $r   = $b['scope_type'] === 'park' ? Ork3::$Lib->park->SetOfficer($req + ['ParkId' => $b['scope_id']]) : Ork3::$Lib->kingdom->SetOfficer($req);
        if (($this->officers($b['scope_type'], $b['scope_id'])[$seat['role']] ?? 0) !== $seat['mundane_id']) {
            throw new BallotRefusal(trim('The officer was not changed. ' . ($r['Detail'] ?? '')));
        }
        $this->patch('ballot_item', 'item_id', $itemId, ['seated_at' => self::now()]);
        $this->log($b['ballot_id'], $uid, 'Seated', $this->persona($seat['mundane_id']) . ' as ' . $seat['role']);
    }

    /** Why two player records cannot be merged yet, or ''. Two secret votes cannot be told apart to take one back. */
    public function mergeBlock(int $from, int $to): string
    {
        $r = $this->row('SELECT b.title FROM ' . DB_PREFIX . 'ballot_roll f JOIN ' . DB_PREFIX . 'ballot_roll t ON t.ballot_id = f.ballot_id AND t.mundane_id = ' . $to . ' AND t.voted_method IS NOT NULL
                         JOIN ' . DB_PREFIX . 'ballot b ON b.ballot_id = f.ballot_id AND b.status IN (\'open\', \'closed\') WHERE f.mundane_id = ' . $from . ' AND f.voted_method IS NOT NULL LIMIT 1');
        return $r === null ? '' : 'Both records have voted in "' . $r['title'] . '", and a secret vote cannot be taken back. Merge them once that ballot is certified or cancelled, and tell the officer running it.';
    }

    /** Everything a merge of two player records must move. */
    public function mergePlayers(int $from, int $to): void
    {
        $this->atomically(function () use ($from, $to) {
            if ($why = $this->mergeBlock($from, $to)) {
                throw new BallotRefusal($why);
            }
            $this->run('UPDATE ' . DB_PREFIX . 'ballot_roll t JOIN ' . DB_PREFIX . 'ballot_roll f ON f.ballot_id = t.ballot_id AND f.mundane_id = ' . $from . '
                        SET t.voted_method = COALESCE(t.voted_method, f.voted_method), t.voted_on = COALESCE(t.voted_on, f.voted_on), t.eligible = GREATEST(t.eligible, f.eligible) WHERE t.mundane_id = ' . $to);
            // An officer's correction goes with them, but nobody who has voted comes off the roll.
            $this->run('UPDATE ' . DB_PREFIX . 'ballot_roll t JOIN ' . DB_PREFIX . 'ballot_roll f ON f.ballot_id = t.ballot_id AND f.mundane_id = ' . $from . '
                        SET t.override = f.override, t.override_note = f.override_note, t.override_by = f.override_by
                        WHERE t.mundane_id = ' . $to . ' AND t.override IS NULL AND (f.override = \'added\' OR (f.override = \'removed\' AND t.voted_method IS NULL))');
            // Standing twice for one office becomes standing once. After voting opens both stay as they were voted on.
            $twice = 'JOIN ' . DB_PREFIX . 'ballot_candidate f ON f.item_id = t.item_id AND f.mundane_id = ' . $from . '
                      JOIN ' . DB_PREFIX . 'ballot_item i ON i.item_id = t.item_id JOIN ' . DB_PREFIX . 'ballot b ON b.ballot_id = i.ballot_id AND b.status IN (\'draft\', \'posted\')';
            $rank  = fn (string $a) => 'FIELD(' . $a . '.status, \'withdrawn\', \'disqualified\', \'declared\', \'qualified\')';
            $this->run('DELETE t FROM ' . DB_PREFIX . 'ballot_candidate t ' . $twice . ' WHERE t.mundane_id = ' . $to . ' AND ' . $rank('f') . ' > ' . $rank('t'));
            $this->run('DELETE f FROM ' . DB_PREFIX . 'ballot_candidate t ' . $twice . ' WHERE t.mundane_id = ' . $to);
            foreach (['ballot_roll', 'ballot_candidate', 'corpora_committee'] as $t) {
                $this->run('UPDATE IGNORE ' . DB_PREFIX . $t . ' SET mundane_id = ' . $to . ' WHERE mundane_id = ' . $from);
            }
            foreach (['ballot_roll', 'corpora_committee'] as $t) {
                $this->run('DELETE FROM ' . DB_PREFIX . $t . ' WHERE mundane_id = ' . $from);
            }
            $this->run('UPDATE ' . DB_PREFIX . 'ballot_item SET subject_id = ' . $to . ' WHERE subject_id = ' . $from);
            $this->run('UPDATE ' . DB_PREFIX . 'corpora_proposal SET author_id = ' . $to . ' WHERE author_id = ' . $from);
            $this->run('UPDATE ' . DB_PREFIX . 'corpora_change SET by_id = ' . $to . ' WHERE by_id = ' . $from);
            $this->run('UPDATE ' . DB_PREFIX . 'corpora_review SET mundane_id = ' . $to . ' WHERE mundane_id = ' . $from);
        });
    }
}
