<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Phase 6, Task 3: site conflicts and acknowledgement helpers. The JS twin runs the same fixture file. */
final class BattleGameFitTest extends TestCase
{
    private static function data(): array
    {
        return json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/site-conflicts.json'), true);
    }

    public static function cases(): array
    {
        $out = [];
        foreach (self::data()['cases'] as $c) {
            $out[$c['name']] = [$c];
        }
        return $out;
    }

    public static function ackCases(): array
    {
        $out = [];
        foreach (self::data()['ack_cases'] as $c) {
            $out[$c['name']] = [$c];
        }
        return $out;
    }

    #[DataProvider('cases')]
    public function testSiteConflicts(array $c): void
    {
        $got = array_map(static fn ($e) => ['rule' => $e['rule'], 'level' => $e['level']], BattleGameFit::siteConflicts($c['game'], $c['rules'], $c['site']));
        $this->assertSame($c['expect'], $got, $c['name']);
        foreach (BattleGameFit::siteConflicts($c['game'], $c['rules'], $c['site']) as $e) {
            $this->assertNotSame('', $e['message']);
        }
        if (isset($c['messages'])) {
            $this->assertSame($c['messages'], array_column(BattleGameFit::siteConflicts($c['game'], $c['rules'], $c['site']), 'message'), $c['name']);
        }
    }

    public function testGameFromReturnsEveryFitColumnAndTheProps(): void
    {
        $row = ['projectiles' => 'allowed', 'total_min' => 8, 'unrelated' => 'x'];
        $props = [['kind' => 'structure', 'required' => 1]];
        $g = BattleGameFit::gameFrom($row, $props);
        foreach (BattleGameFit::FIT_COLUMNS as $col) {
            $this->assertArrayHasKey($col, $g, $col);
        }
        $this->assertSame('allowed', $g['projectiles']);
        $this->assertSame(8, $g['total_min']);
        $this->assertNull($g['siege']);
        $this->assertSame($props, $g['props']);
        $this->assertArrayNotHasKey('unrelated', $g);
        $this->assertSame(count(BattleGameFit::FIT_COLUMNS) + 1, count($g));
    }

    public function testMessagesUseTheSiteName(): void
    {
        $c = self::data()['cases'][0];
        $out = BattleGameFit::siteConflicts($c['game'], $c['rules'], ['name' => 'City Park, Field 3']);
        $this->assertSame('This game needs archery. City Park, Field 3 does not allow projectiles.', $out[0]['message']);
        $out = BattleGameFit::siteConflicts($c['game'], $c['rules']);
        $this->assertSame('This game needs archery. This site does not allow projectiles.', $out[0]['message']);
    }

    #[DataProvider('ackCases')]
    public function testValidAcks(array $c): void
    {
        $got = array_map(static fn ($a) => $a['rule'], BattleGameFit::validAcks($c['acks'], $c['rules']));
        $this->assertSame($c['expectValid'], $got, $c['name']);
    }

    public function testUnackedConflicts(): void
    {
        $conf = [['rule' => 'no_siege', 'level' => 'conflict'], ['rule' => 'max_players', 'level' => 'conflict'], ['rule' => 'no_stakes', 'level' => 'adjust']];
        $left = BattleGameFit::unackedConflicts($conf, [['rule' => 'no_siege', 'sig' => '|']]);
        $this->assertSame(['max_players'], array_column($left, 'rule'));
    }

    public function testLayoutSiteRulesAndRollUp(): void
    {
        $this->assertSame('max_players,no_projectiles', BattleGameFit::layoutSiteRules([['rule' => 'no_projectiles'], ['rule' => 'max_players'], ['rule' => 'no_projectiles']]));
        $this->assertSame('', BattleGameFit::layoutSiteRules([]));
        $this->assertSame(['max_players' => 1, 'no_projectiles' => 2], BattleGameFit::rollUp(['no_projectiles,max_players', 'no_projectiles', '']));
    }

    public function testSignature(): void
    {
        $this->assertSame('16|', BattleGameFit::ruleSignature(['value_int' => 16, 'value_text' => null]));
        $this->assertSame('|after 9', BattleGameFit::ruleSignature(['value_int' => null, 'value_text' => 'after 9']));
    }

    public function testGameFromDerivesAnchoredPropsFromAnchoredProps(): void
    {
        $g = BattleGameFit::gameFrom([], [['kind' => 'flag', 'required' => 1, 'anchored' => 1]]);
        $this->assertSame(1, $g['anchored_props']);
        $this->assertNull(BattleGameFit::gameFrom([], [])['anchored_props']);
        $this->assertSame(0, BattleGameFit::gameFrom(['anchored_props' => 0], [['kind' => 'flag', 'anchored' => 1]])['anchored_props']);
    }
}
