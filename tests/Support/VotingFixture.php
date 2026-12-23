<?php

declare(strict_types=1);

/**
 * A kingdom of its own with voting switched on, two officers, and members who
 * can and cannot vote. Everything is removed by cleanup().
 */
final class VotingFixture
{
    public readonly Voting $voting;
    public readonly PDO $pdo;
    public readonly int $kingdomId;
    public readonly int $parkId;
    /** @var array{mundane_id:int, token:string} */
    public readonly array $officer;
    /** @var array{mundane_id:int, token:string} */
    public readonly array $regent;
    private ReportsFixture $people;
    /** @var list<int> */
    private array $players = [];

    public function __construct()
    {
        $this->people = ReportsFixture::create();
        $this->pdo    = $this->people->pdo();
        $this->voting = new Voting();
        $this->pdo->exec("SET SESSION sql_mode = ''");
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "kingdom (name, abbreviation, active) VALUES ('Voting Test Kingdom', 'VTK', 'Active')");
        $this->kingdomId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "park (kingdom_id, name, abbreviation, active) VALUES ({$this->kingdomId}, 'Voting Test Park', 'VTP', 'Active')");
        $this->parkId = (int) $this->pdo->lastInsertId();
        $this->enable();
        $this->officer = $this->voter('officer');
        $this->regent  = $this->voter('regent');
        foreach ([$this->officer, $this->regent] as $o) {
            $this->people->insertScopedAuth($o['mundane_id'], 0, $this->kingdomId, 'edit');
        }
    }

    public function enable(bool $on = true): void
    {
        $this->pdo->exec('REPLACE INTO ' . DB_PREFIX . "voting_kingdom VALUES ({$this->kingdomId}, " . (int) $on . ', 1, UTC_TIMESTAMP())');
    }

    /** @return array{mundane_id:int, token:string} */
    public function voter(string $name = 'voter', bool $dues = true, int $weeks = 8): array
    {
        $p = $this->people->createPlayer($this->parkId, $name);
        $this->people->makeVotingReady($p['mundane_id']);
        for ($i = 0; $i < $weeks; $i++) {
            $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "attendance (mundane_id, class_id, date, date_year, date_month, date_week3, date_week6, park_id, kingdom_id, credits, entered_at)
                SELECT {$p['mundane_id']}, 1, d, YEAR(d), MONTH(d), WEEK(d, 3), WEEK(d, 6), {$this->parkId}, {$this->kingdomId}, 1, NOW() FROM (SELECT CURDATE() - INTERVAL " . ($i * 7 + 1) . ' DAY AS d) x');
        }
        if ($dues) {
            $this->payDues($p['mundane_id']);
        }
        $this->players[] = $p['mundane_id'];
        return ['mundane_id' => $p['mundane_id'], 'token' => $p['token']];
    }

    public function payDues(int $mundaneId): void
    {
        $this->people->insertDues($mundaneId, $this->parkId, $this->kingdomId);
    }

    public function admin(): array
    {
        $a = $this->voter('admin');
        $this->people->insertScopedAuth($a['mundane_id'], 0, 0, 'admin');
        return $a;
    }

    public function reset(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
    }

    /** Call Voting as someone. */
    public function as(array $who, string $method, array $request = []): array
    {
        $this->reset();
        return $this->voting->$method($request + ['Token' => $who['token']]);
    }

    /** A draft event; $races is title => [mode, [candidate mundane ids]]. Returns [event id, title => [race id, [choice ids]]]. */
    public function event(array $races, array $fields = []): array
    {
        $hour = static fn (int $h) => VotingClock::toInput(gmdate('Y-m-d H:i:s', VotingClock::timestamp() + $h * 3600));
        $r = $this->as($this->officer, 'CreateEvent', $fields + [
            'ScopeType' => 'kingdom', 'ScopeId' => $this->kingdomId, 'EventType' => 'election', 'Title' => 'Test election',
            'StartDate' => $hour(-1), 'EndDate' => $hour(48), 'AllowProvisional' => 1, 'HideResultsFromCandidateRunners' => 1,
        ]);
        $event = (int) self::ok($r);
        $out = [];
        foreach ($races as $title => [$mode, $candidates]) {
            $type = $mode === 'yesno' ? 'yesno' : 'position';
            $race = (int) self::ok($this->as($this->officer, 'AddRace', ['VotingEventId' => $event, 'RaceType' => $type, 'Title' => $title, 'VotingMode' => $mode, 'AllowAbstain' => 1, 'AllowNoneOfAbove' => 1]));
            $choices = [];
            foreach ($candidates as $c) {
                $choices[] = (int) self::ok($this->as($this->officer, 'AddCandidate', ['VotingRaceId' => $race, 'CandidateMundaneId' => $c]));
            }
            if ($type === 'yesno') {
                $q = $this->pdo->query('SELECT voting_choice_id FROM ' . DB_PREFIX . "voting_choice WHERE voting_race_id = $race ORDER BY label = 'Yes' DESC");
                $choices = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
            }
            $out[$title] = [$race, $choices];
        }
        return [$event, $out];
    }

    public function open(int $event): void
    {
        self::ok($this->as($this->officer, 'OpenEvent', ['VotingEventId' => $event]));
    }

    public function close(int $event): void
    {
        self::ok($this->as($this->officer, 'CloseEvent', ['VotingEventId' => $event]));
    }

    /** $votes is race id => list of choice ids (best first), 'nota' or 'abstain'. */
    public static function votes(array $votes): array
    {
        $out = [];
        foreach ($votes as $race => $v) {
            $out[] = ['VotingRaceId' => $race] + ($v === 'nota' ? ['IsNoneOfAbove' => 1] : ($v === 'abstain' ? ['IsAbstain' => 1] : ['ChoiceIds' => $v]));
        }
        return $out;
    }

    public function cast(array $who, int $event, array $votes, array $more = []): array
    {
        return $this->as($who, 'CastBallot', $more + ['VotingEventId' => $event, 'VoterMundaneId' => $who['mundane_id'], 'Votes' => self::votes($votes)]);
    }

    public static function ok(array $r): mixed
    {
        if ((int) $r['Status'] !== 0) {
            throw new RuntimeException('Refused: ' . json_encode($r));
        }
        return $r['Detail'];
    }

    public function cleanup(): void
    {
        $this->reset();
        VotingClock::freeze(null);
        $in = implode(',', array_merge([0], $this->players));
        foreach ($this->pdo->query('SELECT voting_event_id FROM ' . DB_PREFIX . "voting_event WHERE scope_type = 'kingdom' AND scope_id = {$this->kingdomId}")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $this->pdo->exec('DELETE v FROM ' . DB_PREFIX . 'voting_vote v JOIN ' . DB_PREFIX . "voting_ballot b USING (voting_ballot_id) WHERE b.voting_event_id = $id");
            $this->pdo->exec('DELETE c FROM ' . DB_PREFIX . 'voting_choice c JOIN ' . DB_PREFIX . "voting_race r USING (voting_race_id) WHERE r.voting_event_id = $id");
            foreach (['active_ballot', 'ballot', 'revote', 'race', 'audit', 'runner', 'eligibility_snapshot', 'event'] as $t) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "voting_$t WHERE voting_event_id = $id");
            }
        }
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "attendance WHERE mundane_id IN ($in)");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "authorization WHERE mundane_id IN ($in)");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "voting_kingdom WHERE kingdom_id = {$this->kingdomId}");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "park WHERE park_id = {$this->parkId}");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "kingdom WHERE kingdom_id = {$this->kingdomId}");
        $this->people->cleanup();
    }
}
