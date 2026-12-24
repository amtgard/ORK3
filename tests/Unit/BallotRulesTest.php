<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BallotRulesTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: array<string|int, int>, 3: string, 4: ?string}> */
    public static function counts(): array
    {
        return [
            'majority of votes cast'         => ['candidates', 'majority', ['1' => 6, '2' => 3, '3' => 2, 'abstain' => 40], 'elected', '1'],
            'most votes but no majority'     => ['candidates', 'majority', ['1' => 5, '2' => 3, '3' => 2], 'runoff', null],
            'plurality needs only the most'  => ['candidates', 'plurality', ['1' => 5, '2' => 4, '3' => 4], 'elected', '1'],
            'two candidates level'           => ['candidates', 'majority', ['1' => 5, '2' => 5], 'tied', null],
            'two level with a third'         => ['candidates', 'majority', ['1' => 4, '2' => 4, '3' => 1], 'runoff', null],
            'yes over no'                    => ['yesno', 'majority', ['yes' => 5, 'no' => 4, 'abstain' => 9], 'passed', 'yes'],
            'level yes and no'               => ['yesno', 'majority', ['yes' => 4, 'no' => 4], 'tied', null],
            'exactly two thirds'             => ['yesno', 'two_thirds', ['yes' => 6, 'no' => 3], 'passed', 'yes'],
            'just short of two thirds'       => ['yesno', 'two_thirds', ['yes' => 5, 'no' => 3], 'failed', 'no'],
            'level is a failure at two thirds' => ['yesno', 'two_thirds', ['yes' => 4, 'no' => 4], 'failed', 'no'],
            'only abstentions'               => ['yesno', 'majority', ['yes' => 0, 'no' => 0, 'abstain' => 3], 'no_votes', null],
        ];
    }

    #[DataProvider('counts')]
    public function testDecide(string $format, string $threshold, array $counts, string $outcome, ?string $winner): void
    {
        $r = BallotRules::decide($format, $threshold, $counts);
        $this->assertSame([$outcome, $winner], [$r['outcome'], $r['winner']]);
    }

    public function testARunoffTakesTheTopTwoAndAnyoneLevelWithSecond(): void
    {
        $this->assertSame(['1', '2'], BallotRules::decide('candidates', 'majority', ['1' => 5, '2' => 3, '3' => 2])['leaders']);
        $r = BallotRules::decide('candidates', 'majority', ['1' => 5, '2' => 3, '3' => 3, '4' => 1])['leaders'];
        sort($r);
        $this->assertSame(['1', '2', '3'], $r);
    }

    public function testConductorAndTieBreakerSkipAnyoneTheVoteIsAbout(): void
    {
        $o = ['Monarch' => 1, 'Regent' => 2, 'Prime Minister' => 3, 'GMR' => 4];
        $this->assertSame('Prime Minister', BallotRules::conductor($o, [])['role']);
        $this->assertSame('Regent', BallotRules::conductor($o, [3])['role']);
        $this->assertSame('GMR', BallotRules::conductor($o, [1, 2, 3])['role']);
        $this->assertNull(BallotRules::conductor($o, [1, 2, 3, 4]));
        $this->assertSame('Monarch', BallotRules::tieBreaker($o, [3])['role']);
        $this->assertSame('Prime Minister', BallotRules::tieBreaker($o, [1])['role']);
    }

    private function check(array $ballot, array $items, int $kingdom = 17): array
    {
        $now = strtotime('2027-01-10 12:00:00');
        $b   = $ballot + ['kind' => 'althing', 'scope_type' => 'kingdom', 'title' => 'T', 'meeting_at' => null, 'vote_open_at' => null, 'vote_close_at' => null, 'declare_open_at' => null, 'declare_close_at' => null, 'emergency_basis' => null, 'posted_at' => null];
        return array_map(fn ($c) => $c['level'] . ' ' . $c['cite'], BallotRules::checkSchedule($b, $items, BallotRules::forKingdom($kingdom), $now));
    }

    public function testCrystalGrovesAlthingTiming(): void
    {
        $vote = [['item_type' => 'motion']];
        $this->assertContains('warn II.2.6', $this->check(['meeting_at' => '2027-01-20 19:00:00'], [['item_type' => 'discussion']]));
        $this->assertSame(['block '], $this->check([], [['item_type' => 'discussion']]));
        $this->assertSame([], $this->check(['vote_close_at' => '2027-02-12 19:00:00'], [['item_type' => 'discussion']]), 'discussion needs an end, not a meeting');
        $ok = $this->check(['meeting_at' => '2027-02-05 19:00:00', 'vote_open_at' => '2027-02-05 19:00:00', 'vote_close_at' => '2027-02-12 19:00:00'], $vote);
        $this->assertSame(['info II.2.7'], $ok);
        // Sixteen days' notice, but posted inside the month it would be held in.
        $this->assertSame(['warn II.2.6', 'info II.2.7'], $this->check(['vote_open_at' => '2027-01-27 19:00:00', 'vote_close_at' => '2027-02-02 19:00:00'], $vote));
        $this->assertSame(['info II.2.8'], $this->check(['emergency_basis' => 'petition', 'vote_open_at' => '2027-01-11 19:00:00', 'vote_close_at' => '2027-01-14 19:00:00'], $vote));
        // The same dates in a kingdom with no stated rule raise nothing.
        $this->assertSame([], $this->check(['vote_open_at' => '2027-01-11 19:00:00', 'vote_close_at' => '2027-01-14 19:00:00'], $vote, 4));
    }

    public function testCrystalGrovesElectionLength(): void
    {
        $b = ['kind' => 'election', 'declare_close_at' => '2027-01-20 00:00:00', 'vote_open_at' => '2027-01-21 00:00:00'];
        $i = [['item_type' => 'office']];
        $this->assertSame(['warn VI.2.3.a'], $this->check($b + ['vote_close_at' => '2027-01-31 00:00:00'], $i));
        $this->assertSame([], $this->check($b + ['vote_close_at' => '2027-02-04 00:00:00'], $i));
        $this->assertSame(['block '], $this->check(['vote_open_at' => '2027-01-15 00:00:00'] + $b + ['vote_close_at' => '2027-02-04 00:00:00'], $i));
    }

    public function testCandidateChecksUseTheDayDeclarationsClose(): void
    {
        $facts = ['voter' => true, 'reeve_until' => '2027-01-20', 'corpora_until' => '2027-01-19', 'attested' => true, 'holds' => [], 'suspended' => false];
        $r     = array_column(BallotRules::checkCandidate(BallotRules::forKingdom(17), $facts, '2027-01-20'), 'state', 'key');
        $this->assertSame(['voter' => 'yes', 'reeve' => 'yes', 'corpora' => 'no', 'age' => 'ask', 'terms' => 'ask'], $r);
        $this->assertSame([], BallotRules::checkCandidate(BallotRules::forKingdom(4), $facts, '2027-01-20'));
    }

    public function testSuggestedDatesNeedNoReasonEvenIfPostedThreeDaysLater(): void
    {
        foreach ([17, 1] as $kid) {
            $rules = BallotRules::forKingdom($kid);
            foreach (['election' => 'office', 'althing' => 'motion'] as $kind => $item) {
                for ($d = 0; $d < 120; $d++) {
                    $now  = strtotime('2026-12-01 21:00 +' . $d . ' days');
                    $b    = BallotRules::suggestDates($kind, false, $rules, $now) + ['kind' => $kind, 'scope_type' => 'kingdom', 'title' => 'T'];
                    $said = BallotRules::checkSchedule($b, [['item_type' => $item]], $rules, strtotime('+3 days', $now));
                    $this->assertSame([], array_values(array_filter($said, fn ($c) => $c['level'] !== 'info')), $kind . ' on ' . date('Y-m-d', $now));
                }
            }
        }
    }

    public function testEveryOfficeInASetExists(): void
    {
        foreach ([[17, 'kingdom'], [17, 'park'], [4, 'kingdom']] as [$k, $t]) {
            $offices = BallotRules::offices($k, $t);
            foreach (BallotRules::officeSets($k, $t) as $set) {
                $this->assertSame([], array_diff($set['offices'], array_keys($offices)));
            }
        }
    }
}
