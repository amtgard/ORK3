<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/TournamentHarness.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Single and double elimination, field sizes 2-9, 16, 17, 33 and 64, played to the end
 * through the real library with seeded outcomes (30% upsets), one corrected result and,
 * from 5 fighters, one mid-bracket withdrawal.
 *
 * The oracle is written from tournament practice, not from the engine:
 *  - single: standard seeding (round 1 seeds sum to P+1, byes to the top seeds, 1 and 2 meet
 *    no earlier than the final under chalk), winners of matches 2k-1 and 2k meet in match k
 *    of the next round, n-1 decided matches, ranks by the round a fighter went out in
 *    (round r of R: 2^(R-r)+1), optional 3rd place match splitting 3rd and 4th;
 *  - double: a winners match is between two unbeaten fighters, a losers match between two
 *    fighters with one loss; a winners round r loser drops into losers round 1 (r = 1) or
 *    2r-2; out on the second loss; the grand final pits the unbeaten against the once-beaten,
 *    and a reset (when taken) is between two once-beaten fighters; 2n-2 or 2n-1 matches;
 *    places by when a fighter went out (later = better, same round = shared place);
 *    the earliest losers-bracket rematch respects the mapping the bracket was drawn with.
 * A withdrawn fighter loses every later match by walkover and keeps the place earned.
 */
final class TournamentEliminationSweepTest extends TestCase
{
    use TournamentHarness;

    /** @return array<string, array{int, bool}> */
    public static function singleSizes(): array
    {
        $out = [];
        foreach ([2, 3, 4, 5, 6, 7, 8, 9, 16, 17, 33, 64] as $n) {
            $out["$n fighters"] = [$n, in_array($n, [4, 8, 16, 33], true)];
        }

        return $out;
    }

    /** @return array<string, array{int}> */
    public static function doubleSizes(): array
    {
        $out = [];
        foreach ([3, 4, 5, 6, 7, 8, 9, 16, 17, 33, 64] as $n) {
            $out["$n fighters"] = [$n];
        }

        return $out;
    }

    // ── Single elimination ─────────────────────────────────────────────────

    #[DataProvider('singleSizes')]
    public function testSingleEliminationFollowsTheSeededBracketAndPlacesByRoundReached(int $n, bool $third): void
    {
        $run = "se$n";
        [$b, $p] = $this->seeded('single', $n);
        $seedOf = array_flip($p);
        $P = 1;
        while ($P < $n) {
            $P *= 2;
        }
        $R = (int) round(log($P, 2));

        // Round 1: standard seeding.
        $r1 = $this->roundOf($this->matchList($b), 'winners', 1);
        $this->assertCount($P / 2, $r1, 'round 1 has P/2 slots');
        $slotSeeds = [];
        $byes = 0;
        foreach ($r1 as $k => $m) {
            $a = (int) $m['Participant1Id'];
            $c = (int) $m['Participant2Id'];
            if ($a > 0 && $c > 0) {
                $this->assertSame($P + 1, $seedOf[$a] + $seedOf[$c], "round 1 match $k pairs seeds summing to P+1");
                $slotSeeds[$k] = [$seedOf[$a], $seedOf[$c]];
            } else {
                $byes++;
                $s = $seedOf[max($a, $c)];
                $this->assertLessThanOrEqual($P - $n, $s, 'byes go to the top seeds');
                $slotSeeds[$k] = [$s, $P + 1 - $s];
            }
        }
        $this->assertSame($P - $n, $byes);
        // Under chalk the best seed of each block of 2^(r-1) round-1 matches meets its
        // neighbour block's best in round r: the two seeds sum to P/2^(r-1) + 1.
        for ($r = 2; $r <= $R; $r++) {
            $block = 2 ** ($r - 2);
            for ($k = 1; $k <= $P / 2; $k += 2 * $block) {
                $best = fn ($from) => min(array_merge(...array_map(fn ($i) => $slotSeeds[$i], range($from, $from + $block - 1))));
                $this->assertSame((int) ($P / 2 ** ($r - 1)) + 1, $best($k) + $best($k + $block), "chalk round $r block at $k");
            }
        }

        // Play it out.
        $withdrawn = 0;
        $corrected = false;
        $step = 0;
        $mine = [];       // match id => winner I recorded
        $thirdMade = false;
        for ($guard = 0; $guard < 4 * $n + 10; $guard++) {
            $rows = $this->matchList($b);
            $this->assertNobodyTwiceInPlay($rows);
            if ($third && !$thirdMade && $this->semifinalsDecided($rows, $R)) {
                $this->ok('CreateTiebreakerMatch', ['BracketId' => $b]);
                $thirdMade = true;
                continue;
            }
            $open = array_values(array_filter($rows, [self::class, 'isOpen']));
            if (!$open) {
                break;
            }
            $m = $open[0];
            $a = (int) $m['Participant1Id'];
            $c = (int) $m['Participant2Id'];
            $w = self::pick($run, $seedOf, $a, $c, $m['BracketSide'] . $m['Round']);
            $this->win($m, $w);
            $step++;
            if (!$corrected && $step === 2) {
                // The reeve tapped the wrong fighter: reset and record the other one.
                $this->ok('ResetMatch', ['MatchId' => $m['MatchId']]);
                $m = $this->byId($b, (int) $m['MatchId']);
                $w = ($w === $a) ? $c : $a;
                $this->win($m, $w);
                $corrected = true;
            }
            $mine[(int) $m['MatchId']] = $w;
            if ($n >= 5 && $withdrawn === 0 && $step === intdiv($n, 2)) {
                $withdrawn = $this->aliveTopSeed($this->matchList($b), $p, 'single');
                $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $withdrawn, 'Status' => 'withdrawn', 'Mode' => '']);
            }
        }
        $this->assertSame('complete', $this->bracketStatus($b));

        // Results, advancement and the round each fighter went out in.
        $rows = $this->matchList($b);
        $winnerOf = [];
        $outIn = [];
        $decided = 0;
        foreach ($rows as $m) {
            if ($m['BracketSide'] !== 'winners') {
                continue;
            }
            $a = (int) $m['Participant1Id'];
            $c = (int) $m['Participant2Id'];
            $this->assertNotSame('', (string) $m['Result'], "winners round {$m['Round']} match {$m['Match']} has a result");
            $this->assertSame(0, (int) $m['Voided']);
            if ($a > 0 && $c > 0) {
                $decided++;
                $w = in_array($m['Result'], ['1-wins', '2-forfeits', '2-is-disqualified'], true) ? $a : $c;
                $l = $w === $a ? $c : $a;
                if (isset($mine[(int) $m['MatchId']])) {
                    $this->assertSame($mine[(int) $m['MatchId']], $w, 'the result I recorded stands');
                } else {
                    $this->assertSame(1, (int) $m['AutoResolved'], 'an unrecorded result is automatic');
                    $this->assertSame($withdrawn, $l, 'only the withdrawn fighter loses by walkover');
                }
                $outIn[$l] = (int) $m['Round'];
            } else {
                $w = max($a, $c);
            }
            $winnerOf[(int) $m['Round']][(int) $m['Match']] = $w;
        }
        $this->assertSame($n - 1, $decided, 'n-1 decided matches');
        for ($r = 2; $r <= $R; $r++) {
            foreach ($this->roundOf($rows, 'winners', $r) as $k => $m) {
                $pair = [(int) $m['Participant1Id'], (int) $m['Participant2Id']];
                sort($pair);
                $want = [$winnerOf[$r - 1][2 * $k - 1], $winnerOf[$r - 1][2 * $k]];
                sort($want);
                $this->assertSame($want, $pair, "round $r match $k holds the winners of matches " . (2 * $k - 1) . ' and ' . (2 * $k));
            }
        }
        $champion = $winnerOf[$R][1];

        // Places.
        $expect = [$champion => 1];
        foreach ($outIn as $pid => $r) {
            $expect[$pid] = 2 ** ($R - $r) + 1;
        }
        if ($thirdMade) {
            $tb = array_values(array_filter($rows, fn ($m) => $m['BracketSide'] === 'tiebreaker-3rd'));
            $this->assertCount(1, $tb);
            $a = (int) $tb[0]['Participant1Id'];
            $c = (int) $tb[0]['Participant2Id'];
            $this->assertSame([3, 3], [$expect[$a], $expect[$c]], 'the 3rd place match is between the semifinal losers');
            $w = in_array($tb[0]['Result'], ['1-wins', '2-forfeits', '2-is-disqualified'], true) ? $a : $c;
            $expect[$w === $a ? $c : $a] = 4;
        }
        $this->assertCount($n, $expect, 'every fighter is placed');
        $got = [];
        foreach ($this->standings($b) as $pid => $row) {
            $got[$pid] = (int) $row['Rank'];
            $this->assertTrue($row['Placed'], 'a withdrawal keeps the place earned');
        }
        ksort($expect);
        ksort($got);
        $this->assertSame($expect, $got, 'places by the round reached');
        $this->assertReportAgrees($b, $expect);
    }

    // ── Double elimination ─────────────────────────────────────────────────

    #[DataProvider('doubleSizes')]
    public function testDoubleEliminationKeepsTheLossRulesAndPlacesByWhenFightersWentOut(int $n): void
    {
        [$b, $p] = $this->seeded('double', $n);
        $payload = json_decode((string) $this->fixture->value('tournament_event', 'payload', "bracket_id = $b AND type = 'matches_generated'"), true);
        $this->assertSame(3, (int) ($payload['drop_map'] ?? 0), 'a new draw records drop mapping 3');
        $this->playDouble($b, $p, "de$n", $n % 2 === 1, self::v3Bound($n));
    }

    /** @return array<string, array{int}> */
    public static function oldDoubleSizes(): array
    {
        return ['9 fighters' => [9], '17 fighters' => [17], '33 fighters' => [33]];
    }

    /** A double bracket drawn before the new mapping (drop_map 2) keeps working to the end. */
    #[DataProvider('oldDoubleSizes')]
    public function testAnOldDoubleBracketStillPlaysToTheEndOnItsOwnMapping(int $n): void
    {
        [$b, $p] = $this->seeded('double', $n);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "tournament_event SET payload = JSON_SET(payload, '$.drop_map', 2) WHERE bracket_id = $b AND type = 'matches_generated'");
        $this->playDouble($b, $p, "de-old$n", true, $n <= 4 ? 2 : ($n <= 8 ? 3 : 4));
    }

    /**
     * The new mapping exists to delay rematches: driven the same way (the first-listed
     * fighter always wins), an old 17-fighter draw meets again in losers round 4, a new one
     * not before round 5. Shows the sweep's rematch check can fail.
     */
    public function testTheNewMappingDelaysTheRematchAnOldDrawAllows(): void
    {
        $first = [];
        foreach ([2, 3] as $map) {
            [$b] = $this->seeded('double', 17);
            if ($map === 2) {
                $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "tournament_event SET payload = JSON_SET(payload, '$.drop_map', 2) WHERE bracket_id = $b AND type = 'matches_generated'");
            }
            for ($guard = 0; $guard < 60; $guard++) {
                $open = $this->openMatches($b);
                if (!$open) {
                    break;
                }
                $this->win($open[0], (int) $open[0]['Participant1Id']);
            }
            $first[$map] = $this->earliestLosersRematch($this->matchList($b));
        }
        $this->assertSame(4, $first[2], 'old mapping: rematch in losers round 4');
        $this->assertGreaterThanOrEqual(5, $first[3], 'new mapping: no rematch before losers round 5');
    }

    // ── helpers ────────────────────────────────────────────────────────────

    /** Earliest losers round in which v3 allows a rematch (Task 3 proof; 64 is the normal ceiling). */
    private static function v3Bound(int $n): int
    {
        return $n <= 4 ? 2 : ($n <= 8 ? 3 : ($n <= 16 ? 4 : ($n <= 32 ? 5 : 7)));
    }

    /**
     * Plays a double bracket to the end with seeded outcomes, one correction and (n >= 5) one
     * withdrawal, then checks it against the loss-rule oracle.
     *
     * @param array<int, int> $p seed => participant id
     */
    private function playDouble(int $b, array $p, string $run, bool $takeReset, int $rematchBound): void
    {
        $n = count($p);
        $seedOf = array_flip($p);
        $losses = array_fill_keys($p, 0);
        $firstLossRound = [];
        $mine = [];
        $seenAuto = [];
        $withdrawn = 0;
        $corrected = false;
        $resetDecided = false;
        $waived = false;
        $step = 0;
        for ($guard = 0; $guard < 6 * $n + 20; $guard++) {
            $rows = $this->matchList($b);
            $this->assertNobodyTwiceInPlay($rows);
            // Walkovers the engine recorded since the last look: only the withdrawn fighter loses them.
            foreach ($rows as $m) {
                if ((int) $m['AutoResolved'] === 1 && (string) $m['Result'] !== '' && !(int) $m['Voided']
                    && (int) $m['Participant1Id'] > 0 && (int) $m['Participant2Id'] > 0 && !isset($seenAuto[(int) $m['MatchId']])) {
                    $seenAuto[(int) $m['MatchId']] = true;
                    $l = $this->loserOf($m);
                    $this->assertSame($withdrawn, $l, 'only the withdrawn fighter loses by walkover');
                    $this->countLoss($losses, $firstLossRound, $l, $m);
                }
            }
            $open = array_values(array_filter($rows, [self::class, 'isOpen']));
            if (!$open) {
                break;
            }
            $m = $open[0];
            if ($m['BracketSide'] === 'grand-final' && (int) $m['Round'] === 2 && !$resetDecided) {
                // The once-beaten fighter won the grand final, so a deciding match is offered:
                // odd fields play it, even fields waive it (organizer's call).
                $resetDecided = true;
                if (!$takeReset) {
                    $this->ok('CompleteBracket', ['BracketId' => $b, 'WaiveReset' => 1]);
                    $waived = true;
                    continue;
                }
            }
            $a = (int) $m['Participant1Id'];
            $c = (int) $m['Participant2Id'];
            $side = (string) $m['BracketSide'];
            $where = "$side {$m['Round']}";
            if ($side === 'winners') {
                $this->assertSame([0, 0], [$losses[$a], $losses[$c]], "$where: two unbeaten fighters");
            } elseif ($side === 'losers') {
                $this->assertSame([1, 1], [$losses[$a], $losses[$c]], "$where: two once-beaten fighters");
            } elseif ($side === 'grand-final' && (int) $m['Round'] === 1) {
                $this->assertSame([0, 1], [$losses[$a], $losses[$c]], 'grand final: the unbeaten against the once-beaten');
            } else {
                $this->assertSame([1, 1], [$losses[$a], $losses[$c]], 'grand final reset: both once beaten');
            }
            $w = self::pick($run, $seedOf, $a, $c, $where);
            $this->win($m, $w);
            $step++;
            if (!$corrected && $step === 3) {
                $this->ok('ResetMatch', ['MatchId' => $m['MatchId']]);
                $m = $this->byId($b, (int) $m['MatchId']);
                $w = ($w === $a) ? $c : $a;
                $this->win($m, $w);
                $corrected = true;
            }
            $mine[(int) $m['MatchId']] = $w;
            $this->countLoss($losses, $firstLossRound, $w === $a ? $c : $a, $m);
            if ($n >= 5 && $withdrawn === 0 && $step === $n) {
                $withdrawn = $this->aliveTopSeed($this->matchList($b), $p, 'double', $losses);
                $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $withdrawn, 'Status' => 'withdrawn', 'Mode' => '']);
            }
        }
        $status = $this->bracketStatus($b);
        $this->assertContains($status, ['complete', 'finalized']);

        $rows = $this->matchList($b);
        $maxLr = 0;
        $voidedFor = [];
        foreach ($rows as $m) {
            if ($m['BracketSide'] === 'losers') {
                $maxLr = max($maxLr, (int) $m['Round']);
            }
            if ((int) $m['Voided']) {
                foreach ([(int) $m['Participant1Id'], (int) $m['Participant2Id']] as $x) {
                    if ($x > 0) {
                        $voidedFor[$x] = $m;
                    }
                }
            }
            if (isset($mine[(int) $m['MatchId']])) {
                $this->assertSame($mine[(int) $m['MatchId']], $this->winnerOf($m), 'the result I recorded stands');
            }
        }

        // Out on the second loss; one champion.
        $decided = count(array_filter($rows, fn ($m) => (string) $m['Result'] !== '' && !(int) $m['Voided'] && (int) $m['Participant1Id'] > 0 && (int) $m['Participant2Id'] > 0));
        $this->assertSame(array_sum($losses), $decided, 'every decided match is one loss');
        $gf = $this->roundOf($rows, 'grand-final', 1)[1];
        $reset = $this->roundOf($rows, 'grand-final', 2)[1] ?? null;
        if ($reset !== null && ((string) $reset['Result'] === '' || (int) $reset['Voided'])) {
            $this->assertTrue($waived, 'an undecided deciding match is left only when it was waived');
            $reset = null;
        }
        if ($gf['Result'] === '2-wins' && !(int) $gf['AutoResolved']) {
            $this->assertTrue($resetDecided, 'the grand final winner from the losers side gets a deciding match offered');
        }
        if ($waived) {
            $this->assertSame('finalized', $status, 'waiving the deciding match finishes the bracket');
        }
        $last = $reset ?? $gf;
        $champion = $this->winnerOf($last);
        $runnerUp = $this->loserOf($last);
        $this->assertLessThanOrEqual(1, $losses[$champion]);
        foreach ($losses as $pid => $l) {
            if ($pid === $champion) {
                continue;
            }
            if ($pid === $runnerUp && !$reset && $gf['Result'] === '2-wins') {
                $this->assertSame(1, $l, 'the waived reset leaves the grand final loser on one loss');
            } elseif ($pid === $withdrawn && isset($voidedFor[$pid])) {
                $this->assertGreaterThanOrEqual(1, $l);
            } else {
                $this->assertSame(2, $l, "fighter $pid is out on the second loss");
            }
        }
        $this->assertContains($decided, [2 * $n - 2, 2 * $n - 1, 2 * $n - 3], '2n-2 matches, 2n-1 with a reset (one fewer if a withdrawn fighter left on a bye)');

        // Drops: a winners round r loser first appears in losers round 1 (r = 1) or 2r-2.
        foreach ($firstLossRound as $pid => [$side, $r]) {
            if ($side !== 'winners') {
                continue;
            }
            $firstLr = null;
            foreach ($rows as $m) {
                if ($m['BracketSide'] === 'losers' && in_array($pid, [(int) $m['Participant1Id'], (int) $m['Participant2Id']], true)) {
                    $firstLr = min($firstLr ?? PHP_INT_MAX, (int) $m['Round']);
                }
            }
            if ($firstLr !== null) {
                $this->assertSame($r === 1 ? 1 : 2 * $r - 2, $firstLr, "a winners round $r loser drops into the right losers round");
            }
        }

        // Rematches: none before the bound of the mapping this bracket was drawn with.
        $this->assertGreaterThanOrEqual($rematchBound, $this->earliestLosersRematch($rows), 'no losers-bracket rematch before round ' . $rematchBound);

        // Places: later out = better; the same round shares the place.
        $outAt = [];
        foreach ($rows as $m) {
            if ((string) $m['Result'] === '' || (int) $m['Voided'] || !(int) $m['Participant1Id'] || !(int) $m['Participant2Id']) {
                continue;
            }
            $l = $this->loserOf($m);
            $key = match ($m['BracketSide']) {
                'losers' => (int) $m['Round'],
                'grand-final' => $maxLr + (int) $m['Round'],
                default => null,
            };
            if ($key !== null) {
                $outAt[$l] = $key;
            }
        }
        if (!$reset && $gf['Result'] === '2-wins') {
            $outAt[$runnerUp] = $maxLr + 1;
        }
        foreach ($voidedFor as $pid => $m) {
            if (!isset($outAt[$pid]) && $pid !== $champion) {
                $outAt[$pid] = $m['BracketSide'] === 'losers' ? (int) $m['Round'] : 0;
            }
        }
        $outAt[$champion] = PHP_INT_MAX;
        $this->assertCount($n, $outAt, 'everyone went out somewhere, or won');
        $expect = self::competitionRanks($outAt);
        $got = array_map(fn ($r) => (int) $r['Rank'], $this->standings($b));
        ksort($expect);
        ksort($got);
        $this->assertSame($expect, $got, 'places by when fighters went out');
        $this->assertReportAgrees($b, $expect);
    }

    /** @param array<int, int> $losses */
    private function countLoss(array &$losses, array &$firstLossRound, int $loser, array $m): void
    {
        $losses[$loser]++;
        if ($losses[$loser] === 1) {
            $firstLossRound[$loser] = [(string) $m['BracketSide'], (int) $m['Round']];
        }
    }

    private function winnerOf(array $m): int
    {
        return in_array($m['Result'], ['1-wins', '2-forfeits', '2-is-disqualified'], true) ? (int) $m['Participant1Id'] : (int) $m['Participant2Id'];
    }

    private function loserOf(array $m): int
    {
        return $this->winnerOf($m) === (int) $m['Participant1Id'] ? (int) $m['Participant2Id'] : (int) $m['Participant1Id'];
    }

    /** First losers round holding a pair that already met (winners or losers), or 99. */
    private function earliestLosersRematch(array $rows): int
    {
        $order = fn ($m) => [['winners' => 0, 'losers' => 1, 'grand-final' => 2][$m['BracketSide']] ?? 3, (int) $m['Round']];
        usort($rows, fn ($x, $y) => $order($x) <=> $order($y));
        $met = [];
        $first = 99;
        foreach ($rows as $m) {
            $a = (int) $m['Participant1Id'];
            $c = (int) $m['Participant2Id'];
            if ($a <= 0 || $c <= 0 || (int) $m['Voided'] || !in_array($m['BracketSide'], ['winners', 'losers'], true)) {
                continue;
            }
            $k = min($a, $c) . '-' . max($a, $c);
            if (isset($met[$k]) && $m['BracketSide'] === 'losers') {
                $first = min($first, (int) $m['Round']);
            }
            $met[$k] = true;
        }

        return $first;
    }

    /** @return array<int, array<string, mixed>> match number => row, for one side and round */
    private function roundOf(array $rows, string $side, int $round): array
    {
        $out = [];
        foreach ($rows as $m) {
            if ($m['BracketSide'] === $side && (int) $m['Round'] === $round) {
                $out[(int) $m['Match']] = $m;
            }
        }
        ksort($out);

        return $out;
    }

    private function byId(int $b, int $matchId): array
    {
        foreach ($this->matchList($b) as $m) {
            if ((int) $m['MatchId'] === $matchId) {
                return $m;
            }
        }
        $this->fail("match $matchId is gone");
    }

    private function assertNobodyTwiceInPlay(array $rows): void
    {
        $seen = [];
        foreach ($rows as $m) {
            if (!self::isOpen($m)) {
                continue;
            }
            foreach ([(int) $m['Participant1Id'], (int) $m['Participant2Id']] as $x) {
                $this->assertArrayNotHasKey($x, $seen, "fighter $x is in two open matches");
                $seen[$x] = true;
            }
        }
    }

    private function semifinalsDecided(array $rows, int $R): bool
    {
        if ($R < 2) {
            return false;
        }
        $semis = $this->roundOf($rows, 'winners', $R - 1);
        foreach ($semis as $m) {
            if ((string) $m['Result'] === '' || !(int) $m['Participant1Id'] || !(int) $m['Participant2Id']) {
                return false;
            }
        }

        return count($semis) === 2;
    }

    /**
     * The best-seeded fighter still in it (not yet out, not in the final), to withdraw.
     *
     * @param array<int, int> $p seed => participant id
     * @param array<int, int> $losses
     */
    private function aliveTopSeed(array $rows, array $p, string $method, array $losses = []): int
    {
        $out = [];
        foreach ($rows as $m) {
            if ((string) $m['Result'] !== '' && !(int) $m['Voided'] && (int) $m['Participant1Id'] && (int) $m['Participant2Id'] && $method === 'single') {
                $out[$this->loserOf($m)] = true;
            }
        }
        foreach ($p as $pid) {
            if (!isset($out[$pid]) && ($losses[$pid] ?? 0) < 2) {
                return $pid;
            }
        }
        $this->fail('nobody left to withdraw');
    }

    /**
     * The report podium (places 1-4) names the same fighters the oracle places there.
     *
     * @param array<int, int> $expect participant id => place
     */
    private function assertReportAgrees(int $b, array $expect): void
    {
        $r = (new TournamentReport())->GetBracketPlacements(['BracketId' => $b]);
        $got = [];
        foreach ($r['Placements'] as $row) {
            $got[(int) $row['ParticipantId']] = (int) $row['Place'];
        }
        $want = array_filter($expect, fn ($place) => $place <= 4);
        ksort($got);
        ksort($want);
        $this->assertSame($want, $got, 'the report podium agrees');
    }
}
