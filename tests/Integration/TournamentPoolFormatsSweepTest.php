<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/TournamentHarness.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Round robin and Swiss across field sizes, played through the real library with seeded
 * outcomes (30% upsets, 10% ties), corrections, withdrawals, a late entrant and an early end.
 *
 * Oracle, from tournament practice:
 *  - round robin: every pair meets exactly once; n-1 rounds (even) or n rounds (odd) with
 *    nobody twice in a round and, in an odd field, each fighter sitting out exactly one
 *    round (a bye that scores nothing); 3/1/0 points; places by points, then fewest losses,
 *    then tiebreaker match points (the module's published order; head-to-head not used);
 *    level fighters share the place. A forfeit withdrawal loses every match left; an
 *    annulled one is struck from everyone's record and unplaced.
 *  - Swiss: every active fighter once per round (a pairing or the bye), at most one bye per
 *    round and only when the field is odd, no second bye while a fighter has had none, no
 *    rematch whenever the round could have been paired without one; places by points,
 *    Buchholz, Sonneborn-Berger, head-to-head (only when the whole tied group met), fought
 *    wins, then tiebreaker points.
 */
final class TournamentPoolFormatsSweepTest extends TestCase
{
    use TournamentHarness;

    private const P1 = ['1-wins', '2-forfeits', '2-is-disqualified'];
    private const P2 = ['2-wins', '1-forfeits', '1-is-disqualified'];

    // ── Round robin ────────────────────────────────────────────────────────

    /** @return array<string, array{int, string}> */
    public static function roundRobinSizes(): array
    {
        return [
            '2 fighters' => [2, ''], '3 fighters' => [3, ''], '4 fighters' => [4, ''],
            '5 fighters, forfeit withdrawal' => [5, 'forfeit'], '6 fighters, annulled withdrawal' => [6, 'annul'],
            '7 fighters, forfeit withdrawal' => [7, 'forfeit'], '8 fighters' => [8, ''],
            '9 fighters, annulled withdrawal' => [9, 'annul'], '16 fighters, forfeit withdrawal' => [16, 'forfeit'],
            '17 fighters' => [17, ''],
        ];
    }

    #[DataProvider('roundRobinSizes')]
    public function testRoundRobinScheduleStandingsAndTiebreakers(int $n, string $withdrawMode): void
    {
        $run = "rr$n";
        [$b, $p] = $this->seeded('round-robin', $n);
        $seedOf = array_flip($p);

        // Schedule.
        $rows = $this->matchList($b);
        $pairs = [];
        $inRound = [];
        foreach ($rows as $m) {
            $a = (int) $m['Participant1Id'];
            $c = (int) $m['Participant2Id'];
            $r = (int) $m['Round'];
            foreach (array_filter([$a, $c]) as $x) {
                $this->assertArrayNotHasKey($x, $inRound[$r] ?? [], "fighter $x twice in round $r");
                $inRound[$r][$x] = $c > 0 && $a > 0;
            }
            if ($a > 0 && $c > 0) {
                $k = min($a, $c) . '-' . max($a, $c);
                $this->assertArrayNotHasKey($k, $pairs, 'every pair meets once');
                $pairs[$k] = true;
            } else {
                $this->assertSame('', (string) $m['Result'], 'a round robin bye scores nothing');
            }
        }
        $this->assertCount(intdiv($n * ($n - 1), 2), $pairs, 'every pair meets');
        $this->assertCount($n % 2 === 0 ? $n - 1 : $n, $inRound, 'rounds');
        if ($n % 2 === 1) {
            foreach ($p as $pid) {
                $sat = count(array_filter($inRound, fn ($round) => ($round[$pid] ?? false) === false));
                $this->assertSame(1, $sat, 'in an odd field each fighter sits out one round');
            }
        }

        // Play, with one correction and (if asked) one withdrawal halfway.
        $mine = [];
        $posted = 0;
        $withdrawn = 0;
        for ($guard = 0; $guard < 3; $guard++) {
            $again = false;
            foreach ($this->openMatches($b) as $m) {
                $result = $this->decide($run, $seedOf, $m, true);
                $this->assertSame(0, (int) $this->post($m, $result)['Status']);
                $posted++;
                if ($posted === 2) {
                    $this->ok('ResetMatch', ['MatchId' => $m['MatchId']]);
                    $result = $result === 'tie' ? '1-wins' : ($result === '1-wins' ? '2-wins' : 'tie');
                    $this->assertSame(0, (int) $this->post($m, $result)['Status'], 'corrected result');
                }
                $mine[(int) $m['MatchId']] = $result;
                if ($withdrawMode !== '' && $withdrawn === 0 && $posted === intdiv(count($pairs), 2)) {
                    $withdrawn = $p[2];
                    $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $withdrawn, 'Status' => 'withdrawn', 'Mode' => $withdrawMode]);
                    $again = true;
                    break;
                }
            }
            if (!$again) {
                break;
            }
        }
        $this->assertSame('complete', $this->bracketStatus($b));

        // Tiebreakers for a tie at the top, until it is broken (or three rounds, then joint winners).
        for ($tb = 0; $tb < 3; $tb++) {
            $expect = $this->roundRobinOracle($b, $mine, $withdrawn, $withdrawMode);
            if (count(array_filter($expect['rank'], fn ($r) => $r === 1)) < 2) {
                break;
            }
            $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
            $this->assertSame('active', $this->bracketStatus($b));
            foreach ($this->openMatches($b) as $m) {
                $this->assertSame('tiebreaker', $m['BracketSide']);
                $result = $this->decide("$run-tb$tb", $seedOf, $m, false);
                $this->assertSame(0, (int) $this->post($m, $result)['Status']);
                $mine[(int) $m['MatchId']] = $result;
            }
            $this->assertSame('complete', $this->bracketStatus($b));
        }
        $expect = $this->roundRobinOracle($b, $mine, $withdrawn, $withdrawMode);
        if (count(array_filter($expect['rank'], fn ($r) => $r === 1)) >= 2) {
            $this->ok('DeclineRoundRobinTiebreaker', ['BracketId' => $b]);
        } else {
            $this->ok('CompleteBracket', ['BracketId' => $b]);
        }
        $this->assertSame('finalized', $this->bracketStatus($b));

        $got = $this->standings($b);
        foreach ($p as $pid) {
            $row = $got[$pid];
            $this->assertSame($expect['placed'][$pid], $row['Placed'], "fighter $pid placed");
            if ($expect['placed'][$pid]) {
                $this->assertSame($expect['rank'][$pid], (int) $row['Rank'], "fighter $pid rank");
                $this->assertSame($expect['rec'][$pid], [(int) $row['Wins'], (int) $row['Losses'], (int) $row['Ties'], (int) $row['Points'], (int) $row['TiebreakPoints']], "fighter $pid record W/L/T/Pts/TB");
            }
        }
    }

    public function testRoundRobinCircularTieSettleAndRefuseRules(): void
    {
        // A beats B, B beats C, C beats A; all three beat D: a three-way tie for first.
        [$b, $p] = $this->seeded('round-robin', 4);
        [$a, $bb, $c, $d] = [$p[1], $p[2], $p[3], $p[4]];
        $beats = ["$a-$bb", "$bb-$c", "$c-$a", "$a-$d", "$bb-$d", "$c-$d"];
        $this->playBeats($b, $beats, 'winners');
        $this->assertSame('complete', $this->bracketStatus($b));
        $s = $this->standings($b);
        $this->assertSame([1, 1, 1, 4], [$s[$a]['Rank'], $s[$bb]['Rank'], $s[$c]['Rank'], $s[$d]['Rank']]);

        // First tiebreaker goes round in a circle too: still level, a second one may be run.
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->assertCount(3, $this->openMatches($b), 'a mini round robin among the three');
        $this->playBeats($b, ["$a-$bb", "$bb-$c", "$c-$a"], 'tiebreaker');
        $s = $this->standings($b);
        $this->assertSame([1, 1, 1], [$s[$a]['Rank'], $s[$bb]['Rank'], $s[$c]['Rank']], 'circular again: still level');
        $this->assertSame([3, 3, 3], [$s[$a]['TiebreakPoints'], $s[$bb]['TiebreakPoints'], $s[$c]['TiebreakPoints']]);
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->playBeats($b, ["$bb-$a", "$bb-$c", "$c-$a"], 'tiebreaker');
        $s = $this->standings($b);
        $this->assertSame([1, 2, 3, 4], [$s[$bb]['Rank'], $s[$c]['Rank'], $s[$a]['Rank'], $s[$d]['Rank']], 'B 9, C 6, A 3 tiebreaker points');
        $this->assertSame([2, 1], [$s[$a]['Wins'], $s[$a]['Losses']], 'tiebreakers never change the record');

        // Finished: a status change is refused until the bracket is reopened.
        $this->refused('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $d, 'Status' => 'withdrawn', 'Mode' => 'forfeit'], 'Reopen');
        $this->ok('ReopenBracket', ['BracketId' => $b]);
        // D lost everything already: a forfeit changes nobody's tie, so it is allowed.
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $d, 'Status' => 'withdrawn', 'Mode' => 'forfeit']);
        $this->assertSame('complete', $this->bracketStatus($b), 'nothing left to play: complete again');
        $this->ok('ReopenBracket', ['BracketId' => $b]);
        // Annulling C's matches changes the tie the fought tiebreakers settled: refused, and
        // the message says how to go on.
        $r = $this->refused('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $c, 'Status' => 'withdrawn', 'Mode' => 'annul']);
        $this->assertMatchesRegularExpression('/tiebreaker/i', self::text($r));
        $this->assertMatchesRegularExpression('/reset/i', self::text($r), 'the refusal names the way forward');
        $s = $this->standings($b);
        $this->assertSame(1, $s[$bb]['Rank'], 'nothing changed');
        $this->assertSame('active', (string) $this->fixture->value('participant', 'status', 'participant_id = ' . $c));
    }

    // ── Swiss ──────────────────────────────────────────────────────────────

    /** @return array<string, array{int, int, string}> */
    public static function swissSizes(): array
    {
        return [
            '2 fighters' => [2, 1, ''], '3 fighters' => [3, 2, ''], '4 fighters' => [4, 2, ''],
            '5 fighters, late entrant' => [5, 3, 'late'], '6 fighters, withdrawal' => [6, 3, 'withdraw'],
            '7 fighters, withdrawal' => [7, 3, 'withdraw'], '8 fighters, late entrant' => [8, 3, 'late'],
            '9 fighters, ended early' => [9, 4, 'end'], '16 fighters, late entrant' => [16, 4, 'late'],
            '17 fighters, withdrawal and early end' => [17, 5, 'withdraw end'], '33 fighters, withdrawal' => [33, 5, 'withdraw'],
            '64 fighters' => [64, 6, ''],
        ];
    }

    #[DataProvider('swissSizes')]
    public function testSwissPairingsByesAndStandings(int $n, int $rounds, string $twists): void
    {
        $run = "sw$n";
        [$b, $p] = $this->seeded('swiss', $n, ['Rings' => $rounds]);
        $seedOf = array_flip($p);
        $mine = [];
        $withdrawn = 0;
        $late = 0;
        $ended = 0;
        $posted = 0;
        $active = array_fill_keys($p, true);
        $checked = [];
        for ($guard = 0; $guard < 40 * $rounds; $guard++) {
            $rows = $this->matchList($b);
            $cur = $this->currentRound($rows);
            if ($cur > 1 && !isset($checked[$cur]) && $this->roundUnfought($rows, $cur)) {
                // A freshly paired round: twists happen here, before anyone fights.
                if ($cur === 2 && str_contains($twists, 'late') && !$late) {
                    $r = $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => 'Late', 'MundaneId' => 0]);
                    $late = (int) $r['Detail']['ParticipantId'];
                    $seedOf[$late] = count($seedOf) + 1;
                    $active[$late] = true;
                    $this->assertStringContainsString('round 2', (string) ($r['Detail']['Note'] ?? ''), 'the note says where they join');
                    continue;
                }
                if ($cur === 2 && str_contains($twists, 'withdraw') && !$withdrawn) {
                    $withdrawn = $p[1];
                    $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $withdrawn, 'Status' => 'withdrawn', 'Mode' => '']);
                    unset($active[$withdrawn]);
                    continue;
                }
                $checked[$cur] = true;
            }
            if ($cur === 3 && str_contains($twists, 'end') && !$ended && $this->roundUnfought($rows, 3)) {
                $e = $this->ok('EndSwissAfterRound', ['BracketId' => $b]);
                $ended = 2;
                $this->assertSame(2, (int) $e['Detail']['Round']);
                continue;
            }
            $open = array_values(array_filter($rows, [self::class, 'isOpen']));
            if (!$open) {
                break;
            }
            $m = $open[0];
            $result = $this->decide($run, $seedOf, $m, true);
            $this->assertSame(0, (int) $this->post($m, $result)['Status'], 'post');
            $posted++;
            if ($posted === 2) {
                $this->ok('ResetMatch', ['MatchId' => $m['MatchId']]);
                $result = $result === 'tie' ? '2-wins' : ($result === '1-wins' ? 'tie' : '1-wins');
                $this->assertSame(0, (int) $this->post($m, $result)['Status'], 'corrected result');
            }
            $mine[(int) $m['MatchId']] = $result;
        }
        $lastRound = $ended ?: $rounds;
        $this->assertSame('complete', $this->bracketStatus($b));
        $rows = $this->matchList($b);
        $this->assertSame($lastRound, max(array_map(fn ($m) => (int) $m['Round'], array_filter($rows, fn ($m) => $m['BracketSide'] === 'winners'))), 'rounds played');
        if ($ended) {
            $this->assertSame($lastRound, (int) $this->fixture->value('bracket', 'rings', "bracket_id = $b"));
        }

        // Round by round.
        $met = [];
        $byes = [];
        foreach (range(1, $lastRound) as $r) {
            $in = [];
            $pairs = [];
            $bye = [];
            foreach ($rows as $m) {
                if ($m['BracketSide'] !== 'winners' || (int) $m['Round'] !== $r || (int) $m['Voided']) {
                    continue;
                }
                $a = (int) $m['Participant1Id'];
                $c = (int) $m['Participant2Id'];
                foreach (array_filter([$a, $c]) as $x) {
                    $this->assertArrayNotHasKey($x, $in, "fighter $x twice in round $r");
                    $in[$x] = true;
                }
                if ($a > 0 && $c > 0) {
                    $pairs[] = [$a, $c];
                    if (isset($mine[(int) $m['MatchId']])) {
                        $this->assertSame($mine[(int) $m['MatchId']], (string) $m['Result'], 'the result I recorded stands');
                    } else {
                        $this->assertSame(1, (int) $m['AutoResolved']);
                        $this->assertContains($withdrawn, [$a, $c], 'only the withdrawn fighter loses by walkover');
                    }
                } elseif ($a > 0 || $c > 0) {
                    $bye[] = max($a, $c);
                    $this->assertSame('1-wins', (string) $m['Result'], 'a Swiss bye is a win');
                }
            }
            // Who should be in this round: every active fighter (the late entrant from round 2,
            // the withdrawn one only before round 2).
            $want = array_keys($active);
            if ($withdrawn && $r === 1) {
                $want[] = $withdrawn;
            }
            if ($late && $r === 1) {
                $want = array_values(array_diff($want, [$late]));
            }
            sort($want);
            $have = array_keys($in);
            sort($have);
            $this->assertSame($want, $have, "round $r holds every active fighter once");
            $this->assertCount(count($want) % 2, $bye, "round $r: a bye only for an odd field");
            foreach ($bye as $x) {
                $noBye = array_filter($want, fn ($y) => empty($byes[$y]) && !($late === $y));
                if (!empty($byes[$x])) {
                    $this->assertSame([], array_values($noBye), "round $r: a second bye while someone has had none");
                }
                $byes[$x] = true;
            }
            if ($late && $r === 1) {
                $byes[$late] = true; // a missed round counts as a bye had (module rule)
            }
            if ($r > 1) {
                $rematches = array_filter($pairs, fn ($q) => isset($met[min($q) . '-' . max($q)]));
                if ($rematches) {
                    $players = array_merge(...$pairs);
                    $this->assertFalse(self::pairableWithoutRematch($players, $met), "round $r has a rematch it could have avoided");
                }
            }
            foreach ($pairs as $q) {
                $met[min($q) . '-' . max($q)] = true;
            }
        }

        // Standings.
        $this->assertSwissStandings($b, $rows);
    }

    // ── helpers ────────────────────────────────────────────────────────────

    /** Seeded result for an open match: a tie (10%, when allowed) or the picked winner. */
    private function decide(string $run, array $seedOf, array $m, bool $ties): string
    {
        $a = (int) $m['Participant1Id'];
        $c = (int) $m['Participant2Id'];
        $where = $m['BracketSide'] . $m['Round'];
        if ($ties && self::coin("$run|tie|$where|" . ($seedOf[$a] ?? 0) . '-' . ($seedOf[$c] ?? 0), 10)) {
            return 'tie';
        }

        return self::pick($run, $seedOf, $a, $c, $where) === $a ? '1-wins' : '2-wins';
    }

    /** @param list<string> $beats "winner-loser" participant ids */
    private function playBeats(int $b, array $beats, string $side): void
    {
        foreach ($beats as $wl) {
            [$w, $l] = array_map('intval', explode('-', $wl));
            $hit = false;
            foreach ($this->openMatches($b) as $m) {
                $pair = [(int) $m['Participant1Id'], (int) $m['Participant2Id']];
                if ($m['BracketSide'] === $side && in_array($w, $pair, true) && in_array($l, $pair, true)) {
                    $this->win($m, $w);
                    $hit = true;
                    break;
                }
            }
            $this->assertTrue($hit, "no open $side match for $wl");
        }
    }

    /**
     * Expected round robin standings from my own record of every result.
     *
     * @param array<int, string> $mine match id => result I posted
     * @return array{rank: array<int, int>, placed: array<int, bool>, rec: array<int, list<int>>}
     */
    private function roundRobinOracle(int $b, array $mine, int $withdrawn, string $mode): array
    {
        $rec = [];
        $ids = array_map(fn ($r) => (int) $r['ParticipantId'], (new Tournament())->GetParticipants(['BracketId' => $b, 'TournamentId' => $this->tournament])['Detail']);
        foreach ($ids as $pid) {
            $rec[$pid] = ['w' => 0, 'l' => 0, 't' => 0, 'pts' => 0, 'tb' => 0];
        }
        foreach ($this->matchList($b) as $m) {
            $a = (int) $m['Participant1Id'];
            $c = (int) $m['Participant2Id'];
            if ($a <= 0 || $c <= 0) {
                continue;
            }
            $mid = (int) $m['MatchId'];
            if ($mode === 'annul' && in_array($withdrawn, [$a, $c], true)) {
                $this->assertSame(1, (int) $m['Voided'], 'an annulled fighter\'s matches are struck');
                continue;
            }
            if (isset($mine[$mid])) {
                $res = $mine[$mid];
            } elseif ((string) $m['Result'] === '') {
                continue;
            } else {
                // Not mine: a forfeit the withdrawn fighter loses.
                $this->assertContains($withdrawn, [$a, $c], 'only the withdrawn fighter forfeits');
                $res = $a === $withdrawn ? '2-wins' : '1-wins';
                $this->assertSame($res === '1-wins' ? 'P1' : 'P2', in_array($m['Result'], self::P1, true) ? 'P1' : 'P2', 'the forfeit goes to the opponent');
            }
            [$pa, $pc] = $res === 'tie' ? [1, 1] : ($res === '1-wins' ? [3, 0] : [0, 3]);
            if ($m['BracketSide'] === 'tiebreaker') {
                $rec[$a]['tb'] += $pa;
                $rec[$c]['tb'] += $pc;
                continue;
            }
            foreach ([[$a, $pa], [$c, $pc]] as [$x, $px]) {
                $rec[$x]['pts'] += $px;
                $rec[$x][$px === 3 ? 'w' : ($px === 1 ? 't' : 'l')]++;
            }
        }
        $placed = [];
        $key = [];
        foreach ($rec as $pid => $r) {
            $placed[$pid] = !($mode === 'annul' && $pid === $withdrawn);
            if ($placed[$pid]) {
                $key[$pid] = [$r['pts'], -$r['l'], $r['tb']];
            }
        }

        return [
            'rank' => self::competitionRanks($key),
            'placed' => $placed,
            'rec' => array_map(fn ($r) => [$r['w'], $r['l'], $r['t'], $r['pts'], $r['tb']], $rec),
        ];
    }

    private function currentRound(array $rows): int
    {
        $max = 0;
        foreach ($rows as $m) {
            if ($m['BracketSide'] === 'winners' && !(int) $m['Voided'] && ((int) $m['Participant1Id'] > 0 || (int) $m['Participant2Id'] > 0)) {
                $max = max($max, (int) $m['Round']);
            }
        }

        return $max;
    }

    private function roundUnfought(array $rows, int $round): bool
    {
        $any = false;
        foreach ($rows as $m) {
            if ($m['BracketSide'] === 'winners' && (int) $m['Round'] === $round && (int) $m['Participant1Id'] > 0 && (int) $m['Participant2Id'] > 0 && !(int) $m['Voided']) {
                $any = true;
                if ((string) $m['Result'] !== '') {
                    return false;
                }
            }
        }

        return $any;
    }

    /** Whether these fighters can all be paired with nobody meeting a past opponent. */
    private static function pairableWithoutRematch(array $players, array $met): bool
    {
        if (!$players) {
            return true;
        }
        $x = array_shift($players);
        foreach ($players as $i => $y) {
            if (isset($met[min($x, $y) . '-' . max($x, $y)])) {
                continue;
            }
            $rest = $players;
            unset($rest[$i]);
            if (self::pairableWithoutRematch(array_values($rest), $met)) {
                return true;
            }
        }

        return false;
    }

    /** Swiss standings recomputed from the results on the board. */
    private function assertSwissStandings(int $b, array $rows): void
    {
        $pts = [];
        $opps = [];
        $beaten = [];
        $drawn = [];
        $fw = [];
        $tb = [];
        $h2h = [];
        $met = [];
        $got = $this->standings($b);
        foreach (array_keys($got) as $pid) {
            $pts[$pid] = $fw[$pid] = $tb[$pid] = 0;
            $opps[$pid] = $beaten[$pid] = $drawn[$pid] = [];
        }
        foreach ($rows as $m) {
            $a = (int) $m['Participant1Id'];
            $c = (int) $m['Participant2Id'];
            $res = (string) $m['Result'];
            if ((int) $m['Voided'] || $res === '') {
                continue;
            }
            if ($a <= 0 || $c <= 0) {
                $pts[max($a, $c)] += 3; // a bye
                continue;
            }
            [$pa, $pc] = $res === 'tie' ? [1, 1] : (in_array($res, self::P1, true) ? [3, 0] : [0, 3]);
            if ($m['BracketSide'] === 'tiebreaker') {
                $tb[$a] += $pa;
                $tb[$c] += $pc;
                continue;
            }
            foreach ([[$a, $c, $pa], [$c, $a, $pc]] as [$x, $y, $px]) {
                $pts[$x] += $px;
                $opps[$x][] = $y;
                $h2h[$x][$y] = ($h2h[$x][$y] ?? 0) + $px;
                $met[$x][$y] = true;
                if ($px === 3) {
                    $beaten[$x][] = $y;
                    $fw[$x] += (int) $m['AutoResolved'] === 0 ? 1 : 0;
                } elseif ($px === 1) {
                    $drawn[$x][] = $y;
                }
            }
        }
        $key = [];
        foreach ($pts as $pid => $v) {
            $buch = array_sum(array_map(fn ($o) => $pts[$o], $opps[$pid]));
            $sb = array_sum(array_map(fn ($o) => $pts[$o], $beaten[$pid])) + array_sum(array_map(fn ($o) => $pts[$o] / 2, $drawn[$pid]));
            $key[$pid] = [$v, $buch, $sb];
            $this->assertSame($v, (int) $got[$pid]['Points'], "fighter $pid points");
            $this->assertSame($buch, (int) $got[$pid]['Buchholz'], "fighter $pid Buchholz");
            $this->assertEquals($sb, $got[$pid]['SonnebornBerger'], "fighter $pid Sonneborn-Berger");
        }
        // Head-to-head inside a group level on the first three, only if all of them met.
        $groups = [];
        foreach ($key as $pid => $k) {
            $groups[json_encode($k)][] = $pid;
        }
        $full = [];
        foreach ($groups as $ids) {
            $all = true;
            foreach ($ids as $x) {
                foreach ($ids as $y) {
                    if ($x !== $y && empty($met[$x][$y])) {
                        $all = false;
                    }
                }
            }
            foreach ($ids as $x) {
                $h = 0;
                if ($all && count($ids) > 1) {
                    foreach ($ids as $y) {
                        $h += $x !== $y ? ($h2h[$x][$y] ?? 0) : 0;
                    }
                }
                $full[$x] = array_merge($key[$x], [$h, $fw[$x], $tb[$x]]);
            }
        }
        $expect = self::competitionRanks($full);
        foreach ($expect as $pid => $rank) {
            $this->assertSame($rank, (int) $got[$pid]['Rank'], "fighter $pid rank");
            $this->assertTrue($got[$pid]['Placed']);
        }
    }
}
