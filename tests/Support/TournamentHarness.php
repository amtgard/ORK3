<?php

declare(strict_types=1);

/**
 * Shared set-up and helpers for the tournament integration tests (ork_test only).
 *
 * Each test gets its own tournament (and any extra ones it asks for) run by a fresh ORK
 * admin; tearDown removes every row those tournaments own. Fighters are alias-only
 * entrants named S01, S02, ... in seed order unless a test links players.
 *
 * Outcomes are decided by pick(): a fixed, seeded function of the two fighters, so a
 * failing run can be replayed exactly. Nothing here reads the engine's own rules.
 */
trait TournamentHarness
{
    private LegendFixture $fixture;
    private int $park = 0;
    private int $kingdom = 0;
    private string $token = '';
    private int $tournament = 0;
    /** @var list<int> */
    private array $extraTournaments = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture    = LegendFixture::create();
        $this->park       = $this->fixture->firstParkId();
        $this->kingdom    = $this->fixture->kingdomIdForPark($this->park);
        $this->token      = $this->fixture->addSession($this->fixture->addOrkAdmin($this->park));
        $this->tournament = $this->fixture->addTournament($this->kingdom, $this->park, date('Y-m-d H:i:s', strtotime('+2 days')));
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $pdo = $this->fixture->pdo();
            foreach (array_merge([$this->tournament], $this->extraTournaments) as $tid) {
                $tid = (int) $tid;
                $pdo->exec('DELETE FROM ' . DB_PREFIX . 'point_score WHERE bracket_id IN (SELECT bracket_id FROM ' . DB_PREFIX . 'bracket WHERE tournament_id = ' . $tid . ')');
                $pdo->exec('DELETE ptm FROM ' . DB_PREFIX . 'participant_team_members ptm JOIN ' . DB_PREFIX . 'participant_teams pt ON pt.team_id = ptm.team_id WHERE pt.tournament_id = ' . $tid);
                $pdo->exec('DELETE FROM ' . DB_PREFIX . 'participant_team_members WHERE tournament_id = ' . $tid);
                foreach (['participant_teams', 'match', 'tournament_event', 'tournament_seq', 'tournament_reeve', 'bracket'] as $table) {
                    $pdo->exec('DELETE FROM ' . DB_PREFIX . $table . ' WHERE tournament_id = ' . $tid);
                }
            }
            $this->fixture->cleanup();
        }
    }

    /** A second tournament in the same park, cleaned up with the first. */
    private function anotherTournament(): int
    {
        $t = $this->fixture->addTournament($this->kingdom, $this->park, date('Y-m-d H:i:s', strtotime('+2 days')));
        $this->extraTournaments[] = $t;

        return $t;
    }

    /** @param array<string, mixed> $req */
    private function call(string $method, array $req): array
    {
        return (new Tournament())->$method($req + ['Token' => $this->token, 'TournamentId' => $this->tournament]);
    }

    /** @param array<string, mixed> $req */
    private function ok(string $method, array $req): array
    {
        $r = $this->call($method, $req);
        $this->assertSame(0, (int) $r['Status'], $method . ': ' . json_encode($r));

        return $r;
    }

    /** @param array<string, mixed> $req */
    private function refused(string $method, array $req, string $needle = ''): array
    {
        $r = $this->call($method, $req);
        $this->assertNotSame(0, (int) $r['Status'], $method . ' should be refused: ' . json_encode($r));
        if ($needle !== '') {
            $this->assertStringContainsString($needle, self::text($r));
        }

        return $r;
    }

    private static function text(array $r): string
    {
        return (is_string($r['Detail'] ?? null) ? $r['Detail'] : '') . ' ' . (string) ($r['Error'] ?? '');
    }

    /** @param array<string, mixed> $extra */
    private function addBracket(string $method, array $extra = [], ?int $tournament = null): int
    {
        $req = $extra + [
            'Style' => 'Single Sword', 'StyleNote' => '', 'Method' => $method, 'Rings' => 1,
            'Participants' => 'individual', 'Seeding' => 'manual', 'DurationMinutes' => 0, 'BestOf' => 1,
        ];
        if ($tournament !== null) {
            $req['TournamentId'] = $tournament;
        }

        return (int) $this->ok('AddBracket', $req)['Detail'];
    }

    /**
     * A bracket of $n alias-only fighters seeded 1..$n in that order.
     *
     * @param array<string, mixed> $extra
     * @return array{0: int, 1: array<int, int>} bracket id, seed => participant id
     */
    private function seeded(string $method, int $n, array $extra = [], bool $generate = true): array
    {
        $b = $this->addBracket($method, $extra);
        $p = [];
        for ($i = 1; $i <= $n; $i++) {
            $p[$i] = (int) $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => sprintf('S%02d', $i), 'MundaneId' => 0])['Detail']['ParticipantId'];
        }
        if ($p) {
            $this->ok('ReorderSeeds', ['BracketId' => $b, 'Order' => array_values($p)]);
        }
        if ($generate) {
            $this->ok('GenerateMatches', ['BracketId' => $b]);
        }

        return [$b, $p];
    }

    /** @return list<array<string, mixed>> */
    private function matchList(int $bracket): array
    {
        return (new Tournament())->GetMatches(['BracketId' => $bracket])['Detail'];
    }

    private static function isOpen(array $m): bool
    {
        return (string) $m['Result'] === '' && !(int) $m['Voided'] && (int) $m['Participant1Id'] > 0 && (int) $m['Participant2Id'] > 0;
    }

    /** @return list<array<string, mixed>> */
    private function openMatches(int $bracket): array
    {
        return array_values(array_filter($this->matchList($bracket), [self::class, 'isOpen']));
    }

    private function findMatch(int $bracket, string $side, int $round, int $num): ?array
    {
        foreach ($this->matchList($bracket) as $m) {
            if ($m['BracketSide'] === $side && (int) $m['Round'] === $round && (int) $m['Match'] === $num) {
                return $m;
            }
        }

        return null;
    }

    /** The (non-void) match holding both fighters, in any round. */
    private function between(int $bracket, int $a, int $b, string $side = ''): ?array
    {
        foreach ($this->matchList($bracket) as $m) {
            $pair = [(int) $m['Participant1Id'], (int) $m['Participant2Id']];
            if (!$m['Voided'] && in_array($a, $pair, true) && in_array($b, $pair, true) && ($side === '' || $m['BracketSide'] === $side)) {
                return $m;
            }
        }

        return null;
    }

    /** The open match of $side holding both fighters. */
    private function open(int $bracket, int $a, int $b, string $side): ?array
    {
        foreach ($this->matchList($bracket) as $m) {
            $pair = [(int) $m['Participant1Id'], (int) $m['Participant2Id']];
            if ($m['BracketSide'] === $side && (string) $m['Result'] === '' && !(int) $m['Voided'] && in_array($a, $pair, true) && in_array($b, $pair, true)) {
                return $m;
            }
        }

        return null;
    }

    private function post(array $m, string $result): array
    {
        return $this->call('PostMatchResult', [
            'MatchId' => $m['MatchId'], 'Result' => $result,
            'Participant1Id' => $m['Participant1Id'], 'Participant2Id' => $m['Participant2Id'],
        ]);
    }

    private function win(array $m, int $winner): void
    {
        $this->assertContains($winner, [(int) $m['Participant1Id'], (int) $m['Participant2Id']]);
        $r = $this->post($m, ((int) $m['Participant1Id'] === $winner) ? '1-wins' : '2-wins');
        $this->assertSame(0, (int) $r['Status'], 'win: ' . json_encode($r));
    }

    /** Plays every open two-sided match except those $skip accepts, the lower participant id winning. */
    private function playOut(int $bracket, ?callable $skip = null): void
    {
        for ($guard = 0; $guard < 500; $guard++) {
            $next = null;
            foreach ($this->openMatches($bracket) as $m) {
                if ($skip === null || !$skip($m)) {
                    $next = $m;
                    break;
                }
            }
            if ($next === null) {
                return;
            }
            // Through post(), not win(): a test may override win() with one that asserts nothing.
            $r = $this->post($next, (int) $next['Participant1Id'] < (int) $next['Participant2Id'] ? '1-wins' : '2-wins');
            $this->assertSame(0, (int) $r['Status'], json_encode($r));
        }
    }

    /** @return array<int, array<string, mixed>> participant id => standings row */
    private function standings(int $bracket): array
    {
        $out = [];
        foreach ((new Tournament())->GetStandings(['BracketId' => $bracket])['Detail'] as $row) {
            $out[(int) $row['ParticipantId']] = $row;
        }

        return $out;
    }

    private function bracketStatus(int $bracket): string
    {
        return (string) $this->fixture->value('bracket', 'status', 'bracket_id = ' . $bracket);
    }

    private function setStatus(int $bracket, int $pid, string $status, string $mode = ''): array
    {
        return $this->call('UpdateParticipantStatus', ['BracketId' => $bracket, 'ParticipantId' => $pid, 'Status' => $status, 'Mode' => $mode]);
    }

    /** A fixed, replayable coin: true with probability $percent/100 for this salt. */
    private static function coin(string $salt, int $percent): bool
    {
        return (crc32($salt) % 100) < $percent;
    }

    /**
     * Seeded winner of a pairing: the better seed (lower number in $seedOf) wins unless the
     * coin for this run, round and pair says upset (30%).
     *
     * @param array<int, int> $seedOf participant id => seed
     */
    private static function pick(string $run, array $seedOf, int $a, int $b, string $where): int
    {
        [$hi, $lo] = ($seedOf[$a] ?? PHP_INT_MAX) <= ($seedOf[$b] ?? PHP_INT_MAX) ? [$a, $b] : [$b, $a];

        // Salted by seeds, not participant ids, so a run replays the same on any database.
        return self::coin("$run|$where|" . ($seedOf[$hi] ?? 0) . '-' . ($seedOf[$lo] ?? 0), 30) ? $lo : $hi;
    }

    /**
     * Competition ranks from a score per fighter, higher first (ties share).
     *
     * @param array<int, mixed> $score participant id => comparable score (array or scalar)
     * @return array<int, int> participant id => rank
     */
    private static function competitionRanks(array $score): array
    {
        $ids = array_keys($score);
        $rank = [];
        foreach ($ids as $x) {
            $above = 0;
            foreach ($ids as $y) {
                if ($y !== $x && ($score[$y] <=> $score[$x]) > 0) {
                    $above++;
                }
            }
            $rank[$x] = $above + 1;
        }

        return $rank;
    }
}
