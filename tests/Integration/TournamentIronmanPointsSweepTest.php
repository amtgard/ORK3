<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/TournamentHarness.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ironman and Points across field sizes, through the real library, against an oracle
 * written from the owner's rules (plan, Task 2c):
 *  - Ironman: king of the hill per ring. A win by the ring's holder extends their current
 *    streak; a win by anyone else gives them the ring with a streak of 1 and ends the old
 *    holder's current streak; a withdrawal ends the current streak and empties the ring; the
 *    best streak is never lowered by either. A returning fighter does not get the ring back.
 *    Undo and change winner act on the log, and everything is replayed from the corrected
 *    log. No losses exist. Places: total wins, then best streak; level on both share.
 *  - Points: a fighter's total is the sum of their round scores; places by total, level
 *    totals share; placed only if active or withdrawn with at least one score (a withdrawal
 *    keeps the score and locks the cells); disqualified and never-scored fighters unplaced.
 */
final class TournamentIronmanPointsSweepTest extends TestCase
{
    use TournamentHarness;

    // ── Ironman ────────────────────────────────────────────────────────────

    /** @return array<string, array{int, int}> */
    public static function ironmanSizes(): array
    {
        $out = [];
        foreach ([2 => 1, 3 => 1, 4 => 1, 5 => 2, 6 => 1, 7 => 2, 8 => 2, 9 => 3, 16 => 2, 17 => 3, 33 => 4, 64 => 8] as $n => $rings) {
            $out["$n fighters, $rings ring" . ($rings > 1 ? 's' : '')] = [$n, $rings];
        }

        return $out;
    }

    #[DataProvider('ironmanSizes')]
    public function testIronmanStreaksAndPlacesFollowTheOwnersRules(int $n, int $rings): void
    {
        $run = "im$n";
        [$b, $p] = $this->seeded('ironman', $n, ['Rings' => $rings]);
        $seedOf = array_flip($p);
        $fights = max(8, 3 * $n);
        // The log as the oracle sees it: ['fight', ring, winner, matchId] | ['out', pid] | ['back', pid].
        $log = [];
        $status = array_fill_keys($p, 'active');
        $wd = 0;
        $undone = false;
        $changed = false;
        for ($i = 1; $i <= $fights; $i++) {
            $ring = 1 + (crc32("$run|ring|$i") % $rings);
            $holders = self::holders($log);
            $holder = $holders[$ring] ?? 0;
            $busy = array_flip(array_values(array_diff_key($holders, [$ring => true])));
            $free = array_values(array_filter($p, fn ($x) => $status[$x] === 'active' && !isset($busy[$x]) && $x !== $holder));
            if ($holder && self::coin("$run|keep|$i", 60)) {
                $winner = $holder;
            } elseif ($free) {
                $winner = $free[crc32("$run|who|$i") % count($free)];
            } else {
                continue;
            }
            $d = $this->screenWin($b, $ring, $winner);
            $this->assertSame($holder && $holder !== $winner ? $holder : 0, (int) $d['DethronedId'], "fight $i: the ring's holder as the oracle has it");
            $log[] = ['fight', $ring, $winner, (int) $d['FightId']];

            if ($i === intdiv($fights, 3) && $holder && $n >= 3) {
                // (Two fighters: one leaving ends the ironman, which needs two active fighters.)
                // The holder of this ring withdraws: current streak ends, ring empties.
                $wd = $holders[$ring];
                $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $wd, 'Status' => 'withdrawn', 'Mode' => '']);
                $status[$wd] = 'withdrawn';
                $log[] = ['out', $wd];
            }
            if ($wd && $i === intdiv(2 * $fights, 3)) {
                $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $wd, 'Status' => 'active', 'Mode' => '']);
                $status[$wd] = 'active';
                $log[] = ['back', $wd];
            }
            if (!$undone && $i === intdiv($fights, 2)) {
                // Undo the latest fight of this ring.
                $last = $this->lastFightOn($b, $ring);
                $this->ok('UndoIronmanFight', ['BracketId' => $b, 'RingNumber' => $ring, 'FightNum' => (int) $last['Order'], 'ActionId' => "$run-undo"]);
                foreach (array_reverse(array_keys($log)) as $k) {
                    if ($log[$k][0] === 'fight' && $log[$k][1] === $ring) {
                        $this->assertSame((int) $last['MatchId'], $log[$k][3]);
                        unset($log[$k]);
                        break;
                    }
                }
                $log = array_values($log);
                $undone = true;
            }
            if (!$changed && $i === intdiv(3 * $fights, 4)) {
                // Change the winner of this ring's latest fight to a fighter who never won
                // anywhere (so the corrected log is possible).
                $won = [];
                foreach ($log as $e) {
                    if ($e[0] === 'fight') {
                        $won[$e[2]] = true;
                    }
                }
                $fresh = array_values(array_filter($p, fn ($x) => !isset($won[$x]) && $status[$x] === 'active'));
                $last = $this->lastFightOn($b, $ring);
                if ($fresh && $last) {
                    $new = $fresh[0];
                    $this->ok('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => (int) $last['MatchId'], 'WinnerId' => $new, 'SeenWinnerId' => (int) $last['Participant1Id'], 'ActionId' => "$run-fix"]);
                    foreach ($log as $k => $e) {
                        if ($e[0] === 'fight' && $e[3] === (int) $last['MatchId']) {
                            $log[$k][2] = $new;
                        }
                    }
                    $changed = true;
                }
            }
        }

        $expect = self::ironmanOracle($p, $log);
        $this->assertIronman($b, $expect, 'live');
        $this->assertSame(array_map(fn ($e) => $e[1], array_values(array_filter($log, fn ($e) => $e[0] === 'fight'))), array_map(fn ($m) => (int) $m['RingNumber'], $this->fights($b)), 'the fight log keeps its order');

        $this->assertTrue($this->ok('IronmanTimer', ['BracketId' => $b, 'Op' => 'end'])['Detail']['Finalized']);
        $this->assertSame('finalized', $this->bracketStatus($b));
        $this->assertIronman($b, $expect, 'finalized');
        $podium = [];
        foreach ((new TournamentReport())->GetBracketPlacements(['BracketId' => $b])['Placements'] as $row) {
            $podium[(int) $row['ParticipantId']] = (int) $row['Place'];
        }
        $want = array_filter($expect['rank'], fn ($r) => $r <= 3);
        ksort($podium);
        ksort($want);
        $this->assertSame($want, $podium, 'the report podium agrees');
    }

    /**
     * The owner's three rules on one ring, step by step:
     * A, A, A (A 3) / B beats A (A current 0, best 3; B 1) / B withdraws (B current 0, best 1,
     * ring empty) / C, C (C 2) / B back, wins (B 1, best 1; C current 0, best 2).
     */
    public function testIronmanOwnerRulesStepByStep(): void
    {
        [$b, $p] = $this->seeded('ironman', 4);
        [$a, $bb, $c] = [$p[1], $p[2], $p[3]];
        $row = fn () => array_map(fn ($r) => [$r['Wins'], $r['MaxStreak'], $r['CurrentStreak'], $r['Losses']], $this->standings($b));
        foreach ([$a, $a, $a, $bb] as $w) {
            $this->screenWin($b, 1, $w);
        }
        $s = $row();
        $this->assertSame([3, 3, 0, 0], $s[$a], 'beaten in the ring: current streak ends, best kept, no loss');
        $this->assertSame([1, 1, 1, 0], $s[$bb]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $bb, 'Status' => 'withdrawn', 'Mode' => '']);
        $this->assertSame([1, 1, 0, 0], $row()[$bb], 'a withdrawal ends the current streak, keeps the best');
        $this->assertSame(0, (int) $this->screenWin($b, 1, $c)['DethronedId'], 'the ring was empty');
        $this->screenWin($b, 1, $c);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $bb, 'Status' => 'active', 'Mode' => '']);
        $this->assertSame($c, (int) $this->screenWin($b, 1, $bb)['DethronedId'], 'the returning fighter got no ring back: C held it');
        $s = $this->standings($b);
        $this->assertSame([2, 1, 1], [(int) $s[$bb]['Wins'], (int) $s[$bb]['MaxStreak'], (int) $s[$bb]['CurrentStreak']]);
        $this->assertSame([2, 2, 0], [(int) $s[$c]['Wins'], (int) $s[$c]['MaxStreak'], (int) $s[$c]['CurrentStreak']]);
        // Places: A 3 wins; B and C 2 wins, C's best streak 2 beats B's 1; D none.
        $this->assertSame([1, 3, 2, 4], [(int) $s[$a]['Rank'], (int) $s[$bb]['Rank'], (int) $s[$c]['Rank'], (int) $s[$p[4]]['Rank']]);
        $this->assertTrue($s[$p[4]]['Placed'], 'a winless fighter still places');
    }

    // ── Points ─────────────────────────────────────────────────────────────

    /** @return array<string, array{int, int, string}> */
    public static function pointsSizes(): array
    {
        $out = [];
        foreach ([[2, 1, 'open'], [3, 2, 'fixed'], [4, 1, 'open'], [5, 3, 'open'], [6, 2, 'fixed'], [7, 2, 'open'], [8, 3, 'fixed'], [9, 1, 'open'], [16, 2, 'open'], [17, 3, 'fixed'], [33, 2, 'open'], [64, 3, 'open']] as [$n, $r, $mode]) {
            $out["$n fighters, $r round" . ($r > 1 ? 's' : '') . ", $mode"] = [$n, $r, $mode];
        }

        return $out;
    }

    #[DataProvider('pointsSizes')]
    public function testPointsTotalsPlacesAndLocks(int $n, int $rounds, string $mode): void
    {
        $run = "pt$n";
        $scale = ['0', '1', '2.5', '5', '10'];
        [$b, $p] = $this->seeded('points', $n, ['PointRounds' => $rounds, 'PointMode' => $mode, 'PointScale' => $mode === 'fixed' ? implode(',', $scale) : '']);
        $scores = [];   // pid => round => value (as a number)
        $status = array_fill_keys($p, 'active');
        $score = function (int $pid, int $round, string $value) use ($b, &$scores): void {
            $this->ok('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $pid, 'Round' => $round, 'Points' => $value]);
            $scores[$pid][$round] = (float) str_replace(',', '.', $value);
        };
        $value = function (int $pid, int $round) use ($run, $mode, $scale): string {
            $h = crc32("$run|$pid|$round");
            if ($mode === 'fixed') {
                return $scale[$h % count($scale)];
            }

            return number_format(($h % 2000) / 100, 2, '.', '');
        };

        // The last fighter is never scored; the second-to-last is disqualified (n >= 4).
        $never = $n >= 3 ? $p[$n] : 0;
        $dq = $n >= 4 ? $p[$n - 1] : 0;
        $wd = $n >= 5 ? $p[2] : 0;
        for ($r = 1; $r <= $rounds; $r++) {
            foreach ($p as $i => $pid) {
                if ($pid === $never || $status[$pid] !== 'active') {
                    continue;
                }
                $score($pid, $r, $value($i, $r));
            }
            if ($r === 1 && $wd) {
                $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $wd, 'Status' => 'withdrawn', 'Mode' => '']);
                $status[$wd] = 'withdrawn';
                $this->refused('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $wd, 'Round' => 1, 'Points' => '1'], 'withdrawn');
            }
        }
        if ($dq) {
            $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $dq, 'Status' => 'disqualified', 'Mode' => '']);
            $status[$dq] = 'disqualified';
        }
        // A tie on purpose: fighter 1's total copied onto fighter 3 (open mode only).
        if ($mode === 'open' && $n >= 3 && $p[3] !== $never && $p[3] !== $dq && $p[3] !== $wd) {
            for ($r = 1; $r <= $rounds; $r++) {
                $score($p[3], $r, number_format($scores[$p[1]][$r] ?? 0, 2, '.', ''));
            }
        }
        // A late entrant (running bracket) scored in the last round only.
        $late = (int) $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => 'Late', 'MundaneId' => 0])['Detail']['ParticipantId'];
        $status[$late] = 'active';
        $score($late, $rounds, $mode === 'fixed' ? '10' : '15.5');
        // One more round, unused, then taken away again.
        $this->assertSame($rounds + 1, (int) $this->ok('AddPointsRound', ['BracketId' => $b])['Detail']['PointRounds']);
        $this->assertSame($rounds, (int) $this->ok('RemovePointsRound', ['BracketId' => $b])['Detail']['PointRounds']);
        if ($mode === 'fixed') {
            $this->refused('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $p[1], 'Round' => 1, 'Points' => '3'], 'scale');
        }

        // Oracle.
        $total = [];
        $placed = [];
        foreach ($status as $pid => $st) {
            $total[$pid] = array_sum($scores[$pid] ?? []);
            $placed[$pid] = in_array($st, ['active', 'withdrawn'], true) && !empty($scores[$pid]);
        }
        $expect = self::competitionRanks(array_map(fn ($t) => (int) round($t * 100), array_filter($total, fn ($t, $pid) => $placed[$pid], ARRAY_FILTER_USE_BOTH)));

        $ps = [];
        foreach ((new Tournament())->GetPointStandings(['BracketId' => $b])['Detail'] as $row) {
            $ps[(int) $row['ParticipantId']] = $row;
        }
        $st = $this->standings($b);
        foreach ($status as $pid => $s) {
            $this->assertSame(number_format($total[$pid], 2, '.', ''), $ps[$pid]['Total'], "fighter $pid total");
            $this->assertSame($expect[$pid] ?? null, $ps[$pid]['Place'], "fighter $pid place");
            $this->assertSame($placed[$pid], $st[$pid]['Placed']);
            if ($placed[$pid]) {
                $this->assertSame($expect[$pid], (int) $st[$pid]['Rank'], "fighter $pid rank in the standings");
            }
        }
        if ($mode === 'open' && $n >= 3 && isset($expect[$p[1]], $expect[$p[3]])) {
            $this->assertSame($expect[$p[1]], $expect[$p[3]], 'level totals share the place');
            $this->assertTrue($ps[$p[3]]['Tied']);
        }
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->refused('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $p[1], 'Round' => 1, 'Points' => '1'], 'finalized');
        $podium = [];
        foreach ((new TournamentReport())->GetBracketPlacements(['BracketId' => $b])['Placements'] as $row) {
            $podium[(int) $row['ParticipantId']] = (int) $row['Place'];
        }
        $want = array_filter($expect, fn ($r) => $r <= 3);
        ksort($podium);
        ksort($want);
        $this->assertSame($want, $podium, 'the report podium agrees');
    }

    // ── helpers ────────────────────────────────────────────────────────────

    /** A win as the scoring screen sends it, with the ring's latest fight as it saw it. */
    private function screenWin(int $b, int $ring, int $winner): array
    {
        $last = $this->lastFightOn($b, $ring);
        $r = $this->call('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $winner, 'RingNumber' => $ring,
            'LastFightNum' => $last ? (int) $last['Order'] : 0, 'LastFightId' => $last ? (int) $last['MatchId'] : 0]);
        $this->assertSame(0, (int) $r['Status'], 'win: ' . json_encode($r));

        return $r['Detail'];
    }

    /** @return list<array<string, mixed>> recorded fights, in order */
    private function fights(int $b): array
    {
        $m = array_values(array_filter($this->matchList($b), fn ($m) => (int) $m['Participant1Id'] > 0 && !(int) $m['Voided']));
        usort($m, fn ($x, $y) => (int) $x['Order'] <=> (int) $y['Order']);

        return $m;
    }

    private function lastFightOn(int $b, int $ring): ?array
    {
        $last = null;
        foreach ($this->fights($b) as $m) {
            if ((int) $m['RingNumber'] === $ring) {
                $last = $m;
            }
        }

        return $last;
    }

    /** @return array<int, int> ring => holder, replaying the log */
    private static function holders(array $log): array
    {
        $h = [];
        foreach ($log as $e) {
            if ($e[0] === 'fight') {
                $h[$e[1]] = $e[2];
            } elseif ($e[0] === 'out') {
                $h = array_filter($h, fn ($x) => $x !== $e[1]);
            }
        }

        return $h;
    }

    /**
     * @param array<int, int> $p
     * @return array{wins: array<int, int>, best: array<int, int>, cur: array<int, int>, rank: array<int, int>}
     */
    private static function ironmanOracle(array $p, array $log): array
    {
        $wins = $best = $cur = array_fill_keys($p, 0);
        $holder = [];
        foreach ($log as $e) {
            if ($e[0] === 'fight') {
                [, $ring, $w] = $e;
                $old = $holder[$ring] ?? 0;
                if ($old === $w) {
                    $cur[$w]++;
                } else {
                    if ($old) {
                        $cur[$old] = 0; // beaten in their ring
                    }
                    $cur[$w] = 1;
                }
                $holder[$ring] = $w;
                $wins[$w]++;
                $best[$w] = max($best[$w], $cur[$w]);
            } elseif ($e[0] === 'out') {
                $cur[$e[1]] = 0;
                $holder = array_filter($holder, fn ($x) => $x !== $e[1]);
            }
        }
        $rank = self::competitionRanks(array_map(fn ($pid) => [$wins[$pid], $best[$pid]], array_combine($p, $p)));

        return ['wins' => $wins, 'best' => $best, 'cur' => $cur, 'rank' => $rank];
    }

    private function assertIronman(int $b, array $expect, string $when): void
    {
        foreach ($this->standings($b) as $pid => $row) {
            $this->assertSame(
                [$expect['wins'][$pid], $expect['best'][$pid], $expect['cur'][$pid], $expect['rank'][$pid], 0],
                [(int) $row['Wins'], (int) $row['MaxStreak'], (int) $row['CurrentStreak'], (int) $row['Rank'], (int) $row['Losses']],
                "$when: fighter $pid wins/best/current/rank/losses"
            );
            $this->assertTrue($row['Placed']);
        }
    }
}
