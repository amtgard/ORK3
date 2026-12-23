<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The counting rules, with no database.
 *
 * Race shape:
 *   ['race_type' => 'position'|'yesno'|'multichoice',
 *    'voting_mode' => 'majority'|'plurality'|'irv',  // ignored for yesno (always majority); multichoice forced to plurality
 *    'allow_abstain' => 0|1,
 *    'allow_none_of_above' => 0|1,
 *    'nota_counts_as' => 'no'|'abstain'|null,
 *    'choices' => [['id' => N, 'label' => '...', 'is_yes' => 0|1, 'is_no' => 0|1]]]
 *
 * Ballot shape:
 *   ['votes' => [['choice_id' => N|null, 'rank' => N|null, 'is_abstain' => 0|1, 'is_nota' => 0|1]]]
 *   For non-IRV votes, rank is null and one row per ballot for this race.
 *   For IRV votes, rank is non-null and N rows per ballot for this race.
 *   For abstain/NOTA, choice_id is null, rank is null.
 */

final class VotingTallyTest extends TestCase
{
    private function yesNoChoices()
    {
        return [
            ['id' => 1, 'label' => 'Yes', 'is_yes' => 1, 'is_no' => 0],
            ['id' => 2, 'label' => 'No',  'is_yes' => 0, 'is_no' => 1],
        ];
    }

    private function ballotChoice($choice_id)
    {
        return ['votes' => [['choice_id' => $choice_id, 'rank' => null, 'is_abstain' => 0, 'is_nota' => 0]]];
    }

    private function ballotAbstain()
    {
        return ['votes' => [['choice_id' => null, 'rank' => null, 'is_abstain' => 1, 'is_nota' => 0]]];
    }

    private function ballotNota()
    {
        return ['votes' => [['choice_id' => null, 'rank' => null, 'is_abstain' => 0, 'is_nota' => 1]]];
    }

    private function ballotIrv($choice_ids_in_rank_order)
    {
        $votes = [];
        foreach ($choice_ids_in_rank_order as $i => $cid) {
            $votes[] = ['choice_id' => $cid, 'rank' => $i + 1, 'is_abstain' => 0, 'is_nota' => 0];
        }
        return ['votes' => $votes];
    }

    // ───────────────────────── CONFIDENCE / YES-NO ─────────────────────────

    public function testConfidencePass(): void
    {
        $race = ['race_type' => 'yesno', 'voting_mode' => 'majority',
            'allow_abstain' => 1, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => $this->yesNoChoices()];
        $ballots = [$this->ballotChoice(1), $this->ballotChoice(1), $this->ballotChoice(2)];
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('pass', $r['outcome'], 'confidence pass');
        $this->assertSame(2, $r['yes']);
        $this->assertSame(1, $r['no']);
    }

    public function testConfidenceFail(): void
    {
        $race = ['race_type' => 'yesno', 'voting_mode' => 'majority',
            'allow_abstain' => 1, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => $this->yesNoChoices()];
        $ballots = [$this->ballotChoice(2), $this->ballotChoice(2), $this->ballotChoice(1)];
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('fail', $r['outcome'], 'confidence fail');
        $this->assertSame(1, $r['yes']);
        $this->assertSame(2, $r['no']);
    }

    public function testConfidenceTie(): void
    {
        $race = ['race_type' => 'yesno', 'voting_mode' => 'majority',
            'allow_abstain' => 1, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => $this->yesNoChoices()];
        $ballots = [$this->ballotChoice(1), $this->ballotChoice(2)];
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('tie', $r['outcome'], 'confidence tie');
    }

    public function testConfidenceAbstainIgnored(): void
    {
        $race = ['race_type' => 'yesno', 'voting_mode' => 'majority',
            'allow_abstain' => 1, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => $this->yesNoChoices()];
        $ballots = [$this->ballotChoice(1), $this->ballotAbstain(), $this->ballotAbstain(), $this->ballotAbstain()];
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('pass', $r['outcome'], 'abstain ignored');
        $this->assertSame(1, $r['yes']);
        $this->assertSame(0, $r['no']);
        $this->assertSame(3, $r['abstain']);
    }

    public function testConfidenceNotaAsNo(): void
    {
        // 3 Yes, 0 No, 4 NOTA → NOTA→No: yes=3 vs no=4 → fail
        $race = ['race_type' => 'yesno', 'voting_mode' => 'majority',
            'allow_abstain' => 1, 'allow_none_of_above' => 1, 'nota_counts_as' => 'no',
            'choices' => $this->yesNoChoices()];
        $ballots = [
            $this->ballotChoice(1), $this->ballotChoice(1), $this->ballotChoice(1),
            $this->ballotNota(), $this->ballotNota(), $this->ballotNota(), $this->ballotNota(),
        ];
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('fail', $r['outcome'], 'NOTA→No should fold into no count');
        $this->assertSame(3, $r['yes']);
        $this->assertSame(4, $r['no']);
    }

    public function testConfidenceNotaAsAbstain(): void
    {
        // 3 Yes, 0 No, 4 NOTA → NOTA→Abstain: yes=3, no=0 → pass
        $race = ['race_type' => 'yesno', 'voting_mode' => 'majority',
            'allow_abstain' => 1, 'allow_none_of_above' => 1, 'nota_counts_as' => 'abstain',
            'choices' => $this->yesNoChoices()];
        $ballots = [
            $this->ballotChoice(1), $this->ballotChoice(1), $this->ballotChoice(1),
            $this->ballotNota(), $this->ballotNota(), $this->ballotNota(), $this->ballotNota(),
        ];
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('pass', $r['outcome'], 'NOTA→Abstain should keep no count at 0');
        $this->assertSame(3, $r['yes']);
        $this->assertSame(0, $r['no']);
    }

    // ───────────────────────── PLURALITY ─────────────────────────

    public function testPluralitySimple(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'plurality',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B'],['id' => 12,'label' => 'C']]];
        $ballots = [
            $this->ballotChoice(10), $this->ballotChoice(10), $this->ballotChoice(10),
            $this->ballotChoice(11), $this->ballotChoice(11),
            $this->ballotChoice(12),
        ];
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('win', $r['outcome'], 'plurality top-1 wins');
        $this->assertSame(10, $r['winner_choice_id']);
    }

    public function testPluralityWithAbstain(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'plurality',
            'allow_abstain' => 1, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B']]];
        $ballots = [$this->ballotChoice(10), $this->ballotChoice(11), $this->ballotChoice(11), $this->ballotAbstain(), $this->ballotAbstain()];
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('win', $r['outcome']);
        $this->assertSame(11, $r['winner_choice_id']);
        $this->assertSame(2, $r['abstain']);
    }

    public function testPluralityTieAtTop(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'plurality',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B']]];
        $ballots = [$this->ballotChoice(10), $this->ballotChoice(11)];
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('tie', $r['outcome']);
        $this->assertSame([10, 11], $r['tie']);
    }

    // ───────────────────────── MAJORITY ─────────────────────────

    public function testMajorityPass(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'majority',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B'],['id' => 12,'label' => 'C']]];
        // 6 + 2 + 2 → A has 6/10 = 60% > 50% → win
        $ballots = array_merge(
            array_fill(0, 6, $this->ballotChoice(10)),
            array_fill(0, 2, $this->ballotChoice(11)),
            array_fill(0, 2, $this->ballotChoice(12))
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('win', $r['outcome'], 'majority pass at 60%');
        $this->assertSame(10, $r['winner_choice_id']);
    }

    public function testMajorityNoMajority(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'majority',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B'],['id' => 12,'label' => 'C']]];
        // 4 + 3 + 3 → A has 40%, no majority
        $ballots = array_merge(
            array_fill(0, 4, $this->ballotChoice(10)),
            array_fill(0, 3, $this->ballotChoice(11)),
            array_fill(0, 3, $this->ballotChoice(12))
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('no_majority', $r['outcome']);
    }

    public function testMajorityStrictThreshold(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'majority',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B']]];
        // 5 + 5 → top is exactly 50%, not strictly more — no_majority + tie
        $ballots = array_merge(
            array_fill(0, 5, $this->ballotChoice(10)),
            array_fill(0, 5, $this->ballotChoice(11))
        );
        $r = VotingTally::tally($race, $ballots);
        // Tied at top → 'tie' takes precedence over 'no_majority'
        $this->assertSame('tie', $r['outcome'], '50/50 split is tie');
    }

    // ───────────────────────── IRV ─────────────────────────

    public function testIrvSimpleMajorityRoundOne(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'irv',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B'],['id' => 12,'label' => 'C']]];
        // Alice gets 7 first-prefs, Bob 2, Carol 1 → Alice wins round 1 (7/10 > 50%)
        $ballots = array_merge(
            array_fill(0, 7, $this->ballotIrv([10, 11, 12])),
            array_fill(0, 2, $this->ballotIrv([11, 10, 12])),
            [$this->ballotIrv([12, 11, 10])]
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('win', $r['outcome']);
        $this->assertSame(10, $r['winner_choice_id']);
        $this->assertSame(1, count($r['rounds']));
    }

    public function testIrvOneRoundElimination(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'irv',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B'],['id' => 12,'label' => 'C']]];
        // Round 1: A=4, B=4, C=2 — no majority. Eliminate C.
        // C's voters had ranked A second. Round 2: A=6, B=4 → A wins.
        $ballots = array_merge(
            array_fill(0, 4, $this->ballotIrv([10, 11, 12])),
            array_fill(0, 4, $this->ballotIrv([11, 12, 10])),
            array_fill(0, 2, $this->ballotIrv([12, 10, 11]))
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('win', $r['outcome']);
        $this->assertSame(10, $r['winner_choice_id']);
        $this->assertSame(2, count($r['rounds']));
        $this->assertSame(12, $r['rounds'][0]['eliminated']);
    }

    public function testIrvMultiRound(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'irv',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B'],['id' => 12,'label' => 'C'],['id' => 13,'label' => 'D']]];
        // R1: A=4, B=3, C=2, D=2 — eliminate ... tie between C and D? No. D and C both at 2.
        // To avoid the tie at elim, make: A=4, B=3, C=3, D=1 → eliminate D.
        // D's 1 voter ranked C second → R2: A=4, B=3, C=4 — eliminate B.
        // B's voters ranked A second → R3: A=7, C=4 → A wins (>50%).
        $ballots = array_merge(
            array_fill(0, 4, $this->ballotIrv([10, 11, 12, 13])),
            array_fill(0, 3, $this->ballotIrv([11, 10, 12, 13])),
            array_fill(0, 3, $this->ballotIrv([12, 13, 11, 10])),
            [$this->ballotIrv([13, 12, 11, 10])]
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('win', $r['outcome']);
        $this->assertSame(10, $r['winner_choice_id']);
        $this->assertSame(3, count($r['rounds']));
    }

    public function testIrvExhaustedBallots(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'irv',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B'],['id' => 12,'label' => 'C']]];
        // Voter only ranks C; C eliminated → ballot exhausts.
        // R1: A=2, B=2, C=1 — eliminate C. C voter exhausts (no further rank).
        // R2 (4 ballots, 1 exhausted): A=2, B=2 → tie at final.
        $ballots = array_merge(
            array_fill(0, 2, $this->ballotIrv([10, 11])),
            array_fill(0, 2, $this->ballotIrv([11, 10])),
            [$this->ballotIrv([12])]
        );
        $r = VotingTally::tally($race, $ballots);
        // Either: tie_at_final (because A=2, B=2) — that's the correct outcome.
        $this->assertSame('tie_at_final', $r['outcome']);
    }

    public function testIrvExhaustedCountReported(): void
    {
        // Same shape as test_irv_exhausted_ballots, but asserts the per-round
        // exhausted counter (Finding 16). One voter ranks only C.
        // R1: A=2, B=2, C=1 — no majority, eliminate C. No ballot exhausts yet.
        // R2: C's lone voter has no continuing candidate → exhausts. A=2, B=2 → tie_at_final.
        $race = ['race_type' => 'position', 'voting_mode' => 'irv',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B'],['id' => 12,'label' => 'C']]];
        $ballots = array_merge(
            array_fill(0, 2, $this->ballotIrv([10, 11])),
            array_fill(0, 2, $this->ballotIrv([11, 10])),
            [$this->ballotIrv([12])]
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('tie_at_final', $r['outcome'], 'outcome sanity');
        $this->assertSame(2, count($r['rounds']), 'two rounds run');
        $this->assertSame(0, $r['rounds'][0]['exhausted_this_round'], 'round 1: no ballots exhausted');
        $this->assertSame(1, $r['rounds'][1]['exhausted_this_round'], 'round 2: one ballot exhausted');
    }

    public function testIrvZeroRankedBallot(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'irv',
            'allow_abstain' => 1, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B']]];
        // One ballot is just an abstain row — must be excluded from IRV entirely.
        // A=2, B=1, abstain=1 → A has 2/3 > 50% → A wins round 1
        $ballots = array_merge(
            array_fill(0, 2, $this->ballotIrv([10, 11])),
            [$this->ballotIrv([11])],
            [$this->ballotAbstain()]
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('win', $r['outcome']);
        $this->assertSame(10, $r['winner_choice_id']);
        $this->assertSame(1, $r['abstained']);
    }

    public function testIrvTieAtElimination(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'irv',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B'],['id' => 12,'label' => 'C']]];
        // R1: A=3, B=2, C=2 — tie at lowest between B and C → tie_at_elimination
        $ballots = array_merge(
            array_fill(0, 3, $this->ballotIrv([10, 11, 12])),
            array_fill(0, 2, $this->ballotIrv([11, 10, 12])),
            array_fill(0, 2, $this->ballotIrv([12, 10, 11]))
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('tie_at_elimination', $r['outcome']);
        $this->assertSame([11, 12], $r['tie']);
    }

    public function testIrvTieAtFinal(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'irv',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B'],['id' => 12,'label' => 'C']]];
        // R1: A=3, B=3, C=2 → eliminate C.
        // C's voters ranked A second → R2: A=5, B=3 → wait, A wins.
        // Let me make C's voters split: 1 ranks A, 1 ranks B → R2: A=4, B=4 → tie_at_final.
        $ballots = array_merge(
            array_fill(0, 3, $this->ballotIrv([10, 11, 12])),
            array_fill(0, 3, $this->ballotIrv([11, 10, 12])),
            [$this->ballotIrv([12, 10, 11])],
            [$this->ballotIrv([12, 11, 10])]
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('tie_at_final', $r['outcome']);
    }

    // ───────────────────────── NO-VOTES / NOTA EDGE CASES ─────────────────────────

    public function testPluralityNoVotes(): void
    {
        // Every ballot abstains → no choice accrues any vote → max == 0 → 'no_votes'.
        $race = ['race_type' => 'position', 'voting_mode' => 'plurality',
            'allow_abstain' => 1, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B']]];
        $ballots = [$this->ballotAbstain(), $this->ballotAbstain(), $this->ballotAbstain()];
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('no_votes', $r['outcome'], 'all-abstain plurality is no_votes');
        $this->assertSame(null, $r['winner_choice_id']);
        $this->assertSame(3, $r['abstain']);
    }

    public function testMajorityNoVotes(): void
    {
        // Majority delegates to plurality; all-abstain → plurality no_votes passes through.
        $race = ['race_type' => 'position', 'voting_mode' => 'majority',
            'allow_abstain' => 1, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B'],['id' => 12,'label' => 'C']]];
        $ballots = [$this->ballotAbstain(), $this->ballotAbstain()];
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('no_votes', $r['outcome'], 'all-abstain majority is no_votes');
        $this->assertSame(null, $r['winner_choice_id']);
    }

    public function testMajorityWithNota(): void
    {
        // (a) nota_counts_as = null: NOTA stays in its own bucket, EXCLUDED from the
        //     denominator (yes+no). 3 Yes, 1 No, 4 NOTA → yes(3) > no(1) → pass; denom = 4.
        $race_a = ['race_type' => 'yesno', 'voting_mode' => 'majority',
            'allow_abstain' => 1, 'allow_none_of_above' => 1, 'nota_counts_as' => null,
            'choices' => $this->yesNoChoices()];
        $ballots_a = array_merge(
            array_fill(0, 3, $this->ballotChoice(1)),
            array_fill(0, 1, $this->ballotChoice(2)),
            array_fill(0, 4, $this->ballotNota())
        );
        $r_a = VotingTally::tally($race_a, $ballots_a);
        $this->assertSame('pass', $r_a['outcome'], 'NOTA=null excluded from denominator');
        $this->assertSame(3, $r_a['yes']);
        $this->assertSame(1, $r_a['no']);
        $this->assertSame(4, $r_a['nota'], 'NOTA stays in its own bucket');
        $this->assertSame(4, $r_a['denominator'], 'denominator is yes+no only');

        // (b) nota_counts_as = 'no': NOTA folds into the No count (counts against).
        //     3 Yes, 1 No, 4 NOTA → no becomes 1+4=5; nota bucket cleared → fail; denom = 8.
        $race_b = ['race_type' => 'yesno', 'voting_mode' => 'majority',
            'allow_abstain' => 1, 'allow_none_of_above' => 1, 'nota_counts_as' => 'no',
            'choices' => $this->yesNoChoices()];
        $ballots_b = array_merge(
            array_fill(0, 3, $this->ballotChoice(1)),
            array_fill(0, 1, $this->ballotChoice(2)),
            array_fill(0, 4, $this->ballotNota())
        );
        $r_b = VotingTally::tally($race_b, $ballots_b);
        $this->assertSame('fail', $r_b['outcome'], "NOTA='no' counts against");
        $this->assertSame(3, $r_b['yes']);
        $this->assertSame(5, $r_b['no'], 'NOTA folded into no');
        $this->assertSame(0, $r_b['nota'], 'NOTA bucket cleared after folding');
        $this->assertSame(8, $r_b['denominator'], 'denominator now includes folded NOTA');
    }

    public function testIrvAbstainedCount(): void
    {
        // 3 abstain ballots among ranked ballots; engine must report abstained === 3.
        $race = ['race_type' => 'position', 'voting_mode' => 'irv',
            'allow_abstain' => 1, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10,'label' => 'A'],['id' => 11,'label' => 'B']]];
        $ballots = array_merge(
            array_fill(0, 4, $this->ballotIrv([10, 11])),
            array_fill(0, 1, $this->ballotIrv([11, 10])),
            array_fill(0, 3, $this->ballotAbstain())
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('win', $r['outcome']);
        $this->assertSame(10, $r['winner_choice_id']);
        $this->assertSame(3, $r['abstained'], 'IRV abstained count must equal exact abstain ballots');
    }

    public function testIrvAllExhaustedNoVotes(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'irv',
            'allow_abstain' => 1, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10, 'label' => 'A'], ['id' => 11, 'label' => 'B']]];
        $r = VotingTally::tally($race, [$this->ballotAbstain(), $this->ballotAbstain(), $this->ballotAbstain()]);
        $this->assertSame('no_votes', $r['outcome'], 'all-exhausted IRV must not crown a zero-vote winner');
        $this->assertSame(null, $r['winner_choice_id']);
        $this->assertSame(3, $r['abstained']);
    }

    // ───────────────────────── MULTICHOICE (althing plurality) ─────────────────────────

    public function testMultichoicePlurality(): void
    {
        $race = ['race_type' => 'multichoice', 'voting_mode' => 'plurality',
            'allow_abstain' => 1, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 20,'label' => 'Build new park'],['id' => 21,'label' => 'Buy supplies'],['id' => 22,'label' => 'Save funds']]];
        $ballots = array_merge(
            array_fill(0, 7, $this->ballotChoice(20)),
            array_fill(0, 4, $this->ballotChoice(21)),
            array_fill(0, 1, $this->ballotChoice(22))
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('win', $r['outcome']);
        $this->assertSame(20, $r['winner_choice_id']);
    }

    public function testPluralityWithdrawnCannotWin(): void
    {
        // A is withdrawn with 5 votes, B has 3, C has 2. Withdrawn A must NOT win.
        $race = ['race_type' => 'position', 'voting_mode' => 'plurality',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [
                ['id' => 10, 'label' => 'A', 'withdrawn_at' => '2026-07-01 00:00:00'],
                ['id' => 11, 'label' => 'B'],
                ['id' => 12, 'label' => 'C'],
            ]];
        $ballots = array_merge(
            array_fill(0, 5, $this->ballotChoice(10)),
            array_fill(0, 3, $this->ballotChoice(11)),
            array_fill(0, 2, $this->ballotChoice(12))
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('win', $r['outcome'], 'an eligible candidate still wins');
        $this->assertSame(11, $r['winner_choice_id'], 'withdrawn A excluded from winner eligibility');
        $this->assertSame(5, $r['counts'][10], 'withdrawn A count still shown for transparency');
        $this->assertSame(10, $r['natural_top_choice_id'], 'natural top (incl. withdrawn) surfaced');
    }

    public function testIrvWithdrawnCandidateTransfers(): void
    {
        // A withdrawn but holds 5 first-prefs; those ballots' 2nd pref is C.
        // Seeding A as pre-eliminated: C = 5 (from A) + 2 = 7, B = 3 → C wins (7/10 > 50%).
        $race = ['race_type' => 'position', 'voting_mode' => 'irv',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [
                ['id' => 10, 'label' => 'A', 'withdrawn_at' => '2026-07-01 00:00:00'],
                ['id' => 11, 'label' => 'B'],
                ['id' => 12, 'label' => 'C'],
            ]];
        $ballots = array_merge(
            array_fill(0, 5, $this->ballotIrv([10, 12])),
            array_fill(0, 3, $this->ballotIrv([11, 12])),
            array_fill(0, 2, $this->ballotIrv([12, 11]))
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('win', $r['outcome']);
        $this->assertSame(12, $r['winner_choice_id'], 'withdrawn A cannot win; ballots transfer to C');
    }

    public function testMajorityDenominatorBallotsCast(): void
    {
        // 4 A, 3 B, 3 NOTA. Default excludes NOTA → A 4/7 = 57% → win.
        // ballots_cast basis includes NOTA → A 4/10 → no_majority.
        $choices = [['id' => 10, 'label' => 'A'], ['id' => 11, 'label' => 'B']];
        $ballots = array_merge(
            array_fill(0, 4, $this->ballotChoice(10)),
            array_fill(0, 3, $this->ballotChoice(11)),
            array_fill(0, 3, $this->ballotNota())
        );
        $race_default = ['race_type' => 'position', 'voting_mode' => 'majority',
            'allow_abstain' => 0, 'allow_none_of_above' => 1, 'nota_counts_as' => null,
            'majority_denominator' => 'choice_votes', 'choices' => $choices];
        $rd = VotingTally::tally($race_default, $ballots);
        $this->assertSame('win', $rd['outcome'], 'default excludes NOTA from denominator');
        $this->assertSame(10, $rd['winner_choice_id']);
        $this->assertSame(7, $rd['denominator'], 'default denominator is choice votes only');

        $race_all = $race_default;
        $race_all['majority_denominator'] = 'ballots_cast';
        $ra = VotingTally::tally($race_all, $ballots);
        $this->assertSame('no_majority', $ra['outcome'], 'NOTA in denominator defeats 4/10');
        $this->assertSame(null, $ra['winner_choice_id']);
        $this->assertSame(10, $ra['denominator'], 'denominator now includes 3 NOTA');
        $this->assertSame('ballots_cast', $ra['denominator_basis']);
    }

    public function testConfidenceDenominatorBallotsCast(): void
    {
        // 3 Yes, 2 No, 4 Abstain. Default: yes>no → pass (denom 5).
        // ballots_cast: yes must exceed half of 9 → 3*2=6 !> 9 → fail.
        $choices = $this->yesNoChoices();
        $ballots = array_merge(
            array_fill(0, 3, $this->ballotChoice(1)),
            array_fill(0, 2, $this->ballotChoice(2)),
            array_fill(0, 4, $this->ballotAbstain())
        );
        $race_default = ['race_type' => 'yesno', 'voting_mode' => 'majority',
            'allow_abstain' => 1, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'majority_denominator' => 'choice_votes', 'choices' => $choices];
        $rd = VotingTally::tally($race_default, $ballots);
        $this->assertSame('pass', $rd['outcome'], 'default: yes>no');
        $this->assertSame(5, $rd['denominator']);

        $race_all = $race_default;
        $race_all['majority_denominator'] = 'ballots_cast';
        $ra = VotingTally::tally($race_all, $ballots);
        $this->assertSame('fail', $ra['outcome'], 'yes must clear majority of all ballots');
        $this->assertSame(9, $ra['denominator'], 'denominator = yes+no+abstain+nota');
        $this->assertSame('ballots_cast', $ra['denominator_basis']);
    }

    public function testIrvReportsShareOfTotalBallots(): void
    {
        // 4×[A,B], 3×[B], 2×[C]. R1: A4 B3 C2, no majority → eliminate C.
        // C voters bullet-voted → exhaust. R2: A4 B3 of 7 continuing → A wins with 4.
        // But 4 of 9 TOTAL ballots = 44% — not an overall majority.
        $race = ['race_type' => 'position', 'voting_mode' => 'irv',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10, 'label' => 'A'], ['id' => 11, 'label' => 'B'], ['id' => 12, 'label' => 'C']]];
        $ballots = array_merge(
            array_fill(0, 4, $this->ballotIrv([10, 11])),
            array_fill(0, 3, $this->ballotIrv([11])),
            array_fill(0, 2, $this->ballotIrv([12]))
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('win', $r['outcome']);
        $this->assertSame(10, $r['winner_choice_id']);
        $this->assertSame(9, $r['total_ballots'], 'all 9 ranked ballots counted');
        $this->assertSame(4, $r['winner_votes'], 'winner final-round count');
        $this->assertSame(false, $r['winner_is_overall_majority'], '4 of 9 is not an overall majority');
    }

    public function testQuorumAbsoluteNotMet(): void
    {
        // 3 ballots, quorum_count = 5 → no_quorum wrapping a plurality win.
        $race = ['race_type' => 'position', 'voting_mode' => 'plurality',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'quorum_count' => 5,
            'choices' => [['id' => 10, 'label' => 'A'], ['id' => 11, 'label' => 'B']]];
        $ballots = array_merge(array_fill(0, 2, $this->ballotChoice(10)), [$this->ballotChoice(11)]);
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('no_quorum', $r['outcome']);
        $this->assertSame('win', $r['underlying_outcome']);
        $this->assertSame(3, $r['quorum']['turnout']);
        $this->assertSame(5, $r['quorum']['required']);
        $this->assertSame(true, $r['quorum']['evaluable']);
        $this->assertSame(false, $r['quorum']['met']);
    }

    public function testQuorumFractionNeedsEligibleCount(): void
    {
        // Fraction requested but no frozen roll → not evaluable, outcome unchanged.
        $race = ['race_type' => 'position', 'voting_mode' => 'plurality',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'quorum_fraction' => 0.5, 'eligible_count' => null,
            'choices' => [['id' => 10, 'label' => 'A'], ['id' => 11, 'label' => 'B']]];
        $ballots = array_merge(array_fill(0, 2, $this->ballotChoice(10)), [$this->ballotChoice(11)]);
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('win', $r['outcome'], 'no eligible roll → fraction quorum not enforced');
        $this->assertSame(false, $r['quorum']['evaluable']);
        $this->assertSame('quorum not evaluable — eligible roll not frozen', $r['quorum']['message']);
    }

    public function testQuorumFractionMetWithEligibleCount(): void
    {
        // eligible_count = 4, fraction 0.5 → required ceil(2) = 2; turnout 3 → met, outcome stays win.
        $race = ['race_type' => 'position', 'voting_mode' => 'plurality',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'quorum_fraction' => 0.5, 'eligible_count' => 4,
            'choices' => [['id' => 10, 'label' => 'A'], ['id' => 11, 'label' => 'B']]];
        $ballots = array_merge(array_fill(0, 2, $this->ballotChoice(10)), [$this->ballotChoice(11)]);
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('win', $r['outcome']);
        $this->assertSame(2, $r['quorum']['required']);
        $this->assertSame(true, $r['quorum']['met']);
    }

    public function testNoMajorityWinnerIsNull(): void
    {
        // 4 A, 3 B, 3 C — no >50% winner. Pure engine must not seat anyone.
        $race = ['race_type' => 'position', 'voting_mode' => 'majority',
            'allow_abstain' => 0, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10, 'label' => 'A'], ['id' => 11, 'label' => 'B'], ['id' => 12, 'label' => 'C']]];
        $ballots = array_merge(
            array_fill(0, 4, $this->ballotChoice(10)),
            array_fill(0, 3, $this->ballotChoice(11)),
            array_fill(0, 3, $this->ballotChoice(12))
        );
        $r = VotingTally::tally($race, $ballots);
        $this->assertSame('no_majority', $r['outcome']);
        $this->assertSame(null, $r['winner_choice_id'], 'no seat filled without runner resolution');
    }

    public function testALeadingTieShortOfHalfIsNoMajorityRatherThanATieToBreak(): void
    {
        $race = ['race_type' => 'position', 'voting_mode' => 'majority', 'allow_abstain' => 1, 'allow_none_of_above' => 0, 'nota_counts_as' => null,
            'choices' => [['id' => 10, 'label' => 'A'], ['id' => 11, 'label' => 'B'], ['id' => 12, 'label' => 'C']]];
        $b = fn (int $id) => $this->ballotChoice($id);
        $r = VotingTally::tally($race, [$b(10), $b(10), $b(11), $b(11), $b(12)]);
        $this->assertSame('no_majority', $r['outcome']);
        $this->assertSame([10, 11], $r['tie'], 'a runoff is between these two');
        $this->assertSame('tie', VotingTally::tally($race, [$b(10), $b(11)])['outcome']);
    }
}
