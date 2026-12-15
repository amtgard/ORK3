<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** CA-02: the automatic rules summary is built only from structured fields, one sentence per known fact. */
final class BattleGameXNarrateTest extends TestCase
{
    private static function example(string $name): array
    {
        foreach (json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/battlegames/research-examples.json'), true) as $ex) {
            if ($ex['name'] === $name) {
                $d = $ex['doc'];
                return ['core' => $d['core'], 'teams' => $d['teams'], 'objectives' => $d['objectives'], 'restrictions' => $d['restrictions'], 'zones' => $d['zones']];
            }
        }
        self::fail("no example $name");
    }

    public static function pinned(): array
    {
        return [
            'Ring the Bell' => ['Ring the Bell', 'Two teams: Red and Blue. Everyone has unlimited lives. A player who is out comes back at their base after a 15 count. Strike the target three times to win.'],
            'Capture the Flag' => ['Capture the Flag', "Two teams: Red and Blue. Everyone has unlimited lives. A player who is out comes back at their base after a 60 count. Carry the other side's flag home three times to win."],
            'Castle Defense' => ['Castle Defense', 'Attackers against Defenders: one side attacks and the other defends. Defend the structure to win.'],
            'Jugging' => ['Jugging', 'Two teams: Red and Blue. Everyone has five lives. Score the most points to win.'],
            'Assassin Game' => ['Assassin Game', 'Everyone plays for themselves. Everyone has one life. A player who is out stays out. The last player standing wins.'],
            'Phoenix Ball' => ['Phoenix Ball', 'Two teams: Red and Blue. Everyone has unlimited lives. A player who is out comes back after a 45 count. Everyone refreshes at half time. Score the most points to win.'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pinned')]
    public function testSummaryMatchesThePinnedSentences(string $name, string $expected): void
    {
        $this->assertSame($expected, BattleGameNarrator::summary(self::example($name)));
    }

    public function testNothingUnsetIsMentioned(): void
    {
        $g = self::example('Ring the Bell');
        $g['core']['lives_mode'] = 'unset';
        $g['core']['respawn_trigger'] = 'unset';
        $s = BattleGameNarrator::summary($g);
        $this->assertStringNotContainsString('lives', $s);
        $this->assertStringNotContainsString('comes back', $s);
        $this->assertSame('', BattleGameNarrator::summary(['core' => ['title' => 'x']]), 'too little is known for a summary');
        $this->assertSame('', BattleGameNarrator::summary([]));
    }

    public function testOnlyNumericAndEnumParamsAreUsedNeverTextParams(): void
    {
        $g = self::example('Capture the Flag');
        $g['objectives'][0]['params']['carrier_rule'] = '<b>must hop</b>';
        $g['objectives'][0]['params']['captures_to_win'] = '3<script>';
        $s = BattleGameNarrator::summary($g);
        $this->assertStringNotContainsString('hop', $s);
        $this->assertStringNotContainsString('<', $s);
        $this->assertStringContainsString("flag home to win", $s, 'a non-integer number is ignored, not echoed');
    }

    public function testNumbersAreWordsUpToTenThenDigits(): void
    {
        $this->assertSame('ten', BattleGameNarrator::word(10));
        $this->assertSame('11', BattleGameNarrator::word(11));
        $g = self::example('Ring the Bell');
        $g['objectives'][0]['params']['strikes_to_win'] = 12;
        $this->assertStringContainsString('Strike the target 12 times to win.', BattleGameNarrator::summary($g));
    }

    public function testThePitchAddsHowItIsWonAndTheOneRuleToRememberWithinOneTwentyWords(): void
    {
        $g = self::example('Phoenix Ball');
        $g['objectives'] = [];
        $g['restrictions'] = [['kind' => 'equipment', 'rule' => 'banned', 'subject' => 'Hard-core weapons']];
        $p = BattleGameNarrator::pitch($g);
        $this->assertStringContainsString('Whoever has the most points when time is up wins.', $p);
        $this->assertStringEndsWith('One rule to remember: Hard-core weapons is not allowed.', $p);
        $g['zones'] = [['kind' => 'other', 'name' => 'x', 'effect' => str_repeat('word ', 200)]];
        $g['restrictions'] = [];
        $this->assertLessThanOrEqual(121, count(preg_split('/\s+/', BattleGameNarrator::pitch($g))));
        $this->assertSame(BattleGameNarrator::summary(self::example('Ring the Bell')), BattleGameNarrator::pitch(self::example('Ring the Bell')), 'an objective sentence is not repeated as a win line');
    }
}
