<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Splitting survey results by who the respondent is (SurveyPlayerSplit), pure parts. */
final class SurveyPlayerSplitTest extends TestCase
{
    private static function person(int $id, array $set = []): array
    {
        return $set + [
            'response_id' => $id, 'linked' => true, 'kingdom_id' => 1, 'kingdom' => 'One',
            'tenure_months' => 0, 'rank' => 0, 'has' => false, 'knighthoods' => [],
        ];
    }

    /** @return array<string,list<int>> label => response ids */
    private static function members(array $out): array
    {
        $m = [];
        foreach ($out['groups'] as $g) {
            $m[$g['label']] = array_keys($g['response_ids']);
        }
        return $m;
    }

    public function testNormalizeKeepsOnlyKnownSplits(): void
    {
        $this->assertNull(SurveyPlayerSplit::normalize(null));
        $this->assertNull(SurveyPlayerSplit::normalize(['by' => 'suspended']));
        $this->assertNull(SurveyPlayerSplit::normalize(['by' => 'award', 'award' => '243 OR 1=1']));
        $this->assertNull(SurveyPlayerSplit::normalize(['by' => 'award', 'award' => ['a243']]));
        $this->assertSame(['by' => 'tenure'], SurveyPlayerSplit::normalize(['by' => 'tenure', 'cuts' => [24]]));
        $this->assertSame(['by' => 'knighthood', 'knights' => 'any'], SurveyPlayerSplit::normalize(['by' => 'knighthood', 'knights' => 'none']));
        $this->assertSame(
            ['by' => 'award', 'award' => 'a243', 'cuts' => [2, 5], 'knights' => 'each'],
            SurveyPlayerSplit::normalize(['by' => 'award', 'award' => 'a243', 'cuts' => ['5', 2, 9, 0, 'x', 5], 'knights' => 'each']),
        );
        $this->assertSame([4, 8], SurveyPlayerSplit::normalize(['by' => 'award', 'award' => 'k12'])['cuts']);
    }

    public function testAPlayerSplitReplacesAQuestionSplitAndIsManagersOnly(): void
    {
        $f = SurveyReport::normalizeFilters(['crosstab_question_id' => 9, 'player_split' => ['by' => 'tenure']]);
        $this->assertNull($f['crosstab_question_id']);
        $this->assertSame(['by' => 'tenure'], $f['player_split']);
        $this->assertSame($f, SurveyReport::normalizeFilters($f));
        $this->assertFalse(SurveyReport::isNarrowing($f));
        $this->assertNull(SurveyReport::applyLens($f, ['shared' => true])['player_split']);
    }

    public function testRankBands(): void
    {
        $this->assertSame(['0–3', '4–7', '8 or more'], array_column(SurveyPlayerSplit::rankBands([4, 8]), 'label'));
        $this->assertSame(['0', '1', '2 or more'], array_column(SurveyPlayerSplit::rankBands([1, 2]), 'label'));
    }

    public function testLadderRankFollowsTheGrid(): void
    {
        $this->assertSame(5, SurveyPlayerSplit::ladderRank('a21', 3, 5));
        $this->assertSame(3, SurveyPlayerSplit::ladderRank('k9', 3, 5), 'duplicate entries do not raise a kingdom ladder');
        $this->assertSame(5, SurveyPlayerSplit::ladderRank('k9', 0, 5));
    }

    public function testTenureUsesTheConsentBandsForLinkedAndPartialAlike(): void
    {
        $out = SurveyPlayerSplit::group(['by' => 'tenure'], [
            self::person(1, ['tenure_months' => 30]),
            self::person(2, ['tenure_months' => 12, 'linked' => false]),
            self::person(3, ['tenure_months' => null, 'linked' => false]),
        ]);
        $this->assertSame(array_column(SurveyResponse::TENURE_BANDS, 1), array_column($out['groups'], 'label'));
        $this->assertSame([1, 2], self::members($out)['1–2 years']);
        $this->assertSame(1, $out['excluded']);
    }

    public function testKingdomsAreLargestFirst(): void
    {
        $out = SurveyPlayerSplit::group(['by' => 'kingdom'], [
            self::person(1),
            self::person(2, ['kingdom_id' => 2, 'kingdom' => 'Two']),
            self::person(3, ['kingdom_id' => 2, 'kingdom' => 'Two', 'linked' => false]),
            self::person(4, ['kingdom_id' => null, 'linked' => false]),
        ]);
        $this->assertSame(['Two' => [2, 3], 'One' => [1]], self::members($out));
        $this->assertSame(1, $out['excluded']);
    }

    public function testKnighthoodAlwaysHasANoKnighthoodGroup(): void
    {
        $people = [
            self::person(1, ['knighthoods' => [17, 245]]),
            self::person(2),
            self::person(3, ['linked' => false]),
        ];
        $any = SurveyPlayerSplit::group(['by' => 'knighthood', 'knights' => 'any'], $people);
        $this->assertSame(['Knights' => [1], 'No knighthood' => [2]], self::members($any));
        $this->assertSame(1, $any['excluded']);

        $each = SurveyPlayerSplit::group(['by' => 'knighthood', 'knights' => 'each'], $people);
        $this->assertSame([
            'Knight of the Flame' => [1], 'Knight of the Crown' => [], 'Knight of the Serpent' => [],
            'Knight of the Sword' => [], 'Knight of Battle' => [1], 'No knighthood' => [2],
        ], self::members($each));
        $this->assertSame(1, $each['excluded']);
    }

    public function testLadderBandsWithAndWithoutKnightsPulledOut(): void
    {
        $people = [
            self::person(1, ['rank' => 3, 'has' => true]),
            self::person(2, ['rank' => 4, 'has' => true]),
            self::person(3, ['rank' => 10, 'has' => true, 'knighthoods' => [20]]),
            self::person(4),
        ];
        $ladder = ['name' => 'Order of the Rose', 'ladder' => true];
        $spec = ['by' => 'award', 'award' => 'a21', 'cuts' => [4, 8], 'knights' => 'none'];
        $out = SurveyPlayerSplit::group($spec, $people, $ladder);
        $this->assertSame(['0–3' => [1, 4], '4–7' => [2], '8 or more' => [3]], self::members($out));
        $this->assertSame('Order of the Rose rank', $out['prompt']);

        $out = SurveyPlayerSplit::group(['knights' => 'any'] + $spec, $people, $ladder);
        $this->assertSame(['0–3' => [1, 4], '4–7' => [2], '8 or more' => [], 'Knights' => [3]], self::members($out));
    }

    public function testAnyOtherAwardSplitsIntoHasAndHasNot(): void
    {
        $out = SurveyPlayerSplit::group(
            ['by' => 'award', 'award' => 'a41', 'cuts' => [4, 8], 'knights' => 'none'],
            [self::person(1, ['has' => true]), self::person(2)],
            ['name' => 'Paragon Bard', 'ladder' => false],
        );
        $this->assertSame(['Has it' => [1], 'Does not have it' => [2]], self::members($out));
        $this->assertSame('Paragon Bard', $out['prompt']);
    }
}
