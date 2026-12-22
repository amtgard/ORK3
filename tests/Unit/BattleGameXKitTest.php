<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** CA-09: the pure "can we run it" check and the row cleaning. */
final class BattleGameXKitTest extends TestCase
{
    private static function prop(string $kind, ?int $q = 1, string $per = 'game', array $more = []): array
    {
        return $more + ['kind' => $kind, 'label' => ucfirst($kind), 'quantity' => $q, 'quantity_per' => $per, 'required' => 1, 'substitute' => ''];
    }

    public function testAPerGamePropIsCoveredByOneInTheKit(): void
    {
        $r = BattleGameKit::canRun([self::prop('bell')], [['kind' => 'bell', 'label' => 'Bell', 'quantity' => 1]], 2, 20);
        $this->assertSame(['ok' => true, 'missing' => []], $r);
    }

    public function testPerTeamAndPerPlayerMultiply(): void
    {
        $kit = [['kind' => 'flag', 'label' => 'Flags', 'quantity' => 3], ['kind' => 'team_marker', 'label' => 'Sashes', 'quantity' => 10]];
        $r = BattleGameKit::canRun([self::prop('flag', 2, 'team'), self::prop('team_marker', 1, 'player')], $kit, 2, 12);
        $this->assertFalse($r['ok']);
        $this->assertSame([['kind' => 'flag', 'label' => 'Flag', 'need' => 4, 'have' => 3, 'substitute' => ''], ['kind' => 'team_marker', 'label' => 'Team_marker', 'need' => 12, 'have' => 10, 'substitute' => '']], $r['missing']);
        $this->assertTrue(BattleGameKit::canRun([self::prop('flag', 2, 'team')], $kit, 1, 12)['ok'], 'one team: two flags');
        $this->assertTrue(BattleGameKit::canRun([self::prop('team_marker', 1, 'player')], $kit, 2, 10)['ok'], 'ten players, ten sashes');
    }

    public function testANullQuantityIsOneForAPropAndSomeInTheKit(): void
    {
        $this->assertTrue(BattleGameKit::canRun([self::prop('bell', null)], [['kind' => 'bell', 'quantity' => 1]], 2, 8)['ok'], 'a prop with no quantity needs one');
        $some = [['kind' => 'ball', 'label' => 'Foam balls', 'quantity' => null]];
        $this->assertTrue(BattleGameKit::canRun([self::prop('ball', 40, 'player')], $some, 2, 30)['ok'], '"some" covers any number');
        $this->assertFalse(BattleGameKit::canRun([self::prop('ball', 1)], [['kind' => 'bell', 'quantity' => null]], 2, 8)['ok'], 'some of another kind does not');
    }

    public function testASubstituteListsTheShortfallButDoesNotBlock(): void
    {
        $r = BattleGameKit::canRun([self::prop('bell', 1, 'team', ['substitute' => 'A shield'])], [], 2, 10);
        $this->assertTrue($r['ok']);
        $this->assertSame([['kind' => 'bell', 'label' => 'Bell', 'need' => 2, 'have' => 0, 'substitute' => 'A shield']], $r['missing']);
        $r = BattleGameKit::canRun([self::prop('bell', 1, 'game', ['substitute' => 'A shield']), self::prop('flag')], [], 2, 10);
        $this->assertFalse($r['ok'], 'the flag has no substitute');
        $this->assertCount(2, $r['missing']);
        $r = BattleGameKit::canRun([self::prop('bell', 1, 'game', ['substitute' => '   '])], [], 2, 10);
        $this->assertFalse($r['ok'], 'a blank substitute is none');
    }

    public function testOptionalPropsNeverBlockAndAreNeverListed(): void
    {
        foreach ([0, '0', false] as $flag) {
            $r = BattleGameKit::canRun([self::prop('bell', 1, 'game', ['required' => $flag])], [], 2, 10);
            $this->assertSame(['ok' => true, 'missing' => []], $r);
        }
    }

    public function testTwoPropsOfOneKindShareTheStock(): void
    {
        $r = BattleGameKit::canRun([self::prop('flag', 1), self::prop('flag', 1)], [['kind' => 'flag', 'quantity' => 1]], 2, 10);
        $this->assertFalse($r['ok']);
        $this->assertSame([1, 0], [$r['missing'][0]['need'], $r['missing'][0]['have']], 'the second flag finds none left');
        $this->assertTrue(BattleGameKit::canRun([self::prop('flag', 1), self::prop('flag', 1)], [['kind' => 'flag', 'quantity' => 1], ['kind' => 'flag', 'quantity' => 1]], 2, 10)['ok'], 'two rows of one kind add up');
    }

    public function testUnknownPlayersMeansPerPlayerNeedsNothing(): void
    {
        $this->assertTrue(BattleGameKit::canRun([self::prop('team_marker', 1, 'player')], [], 2, 0)['ok']);
    }

    public function testRowsAreCleaned(): void
    {
        $r = BattleGameKit::cleanRows([['kind' => 'flag', 'label' => " Red\x07 flag ", 'quantity' => '4', 'note' => ' in the shed '], ['kind' => 'ball', 'label' => 'Foam', 'quantity' => '']]);
        $this->assertSame([['kind' => 'flag', 'label' => 'Red flag', 'quantity' => 4, 'note' => 'in the shed'], ['kind' => 'ball', 'label' => 'Foam', 'quantity' => null, 'note' => '']], $r);
    }

    public function testBadRowsAreRefused(): void
    {
        foreach ([
            [['kind' => 'nope', 'label' => 'x']], [['kind' => 'flag', 'label' => '']], [['kind' => 'flag', 'label' => str_repeat('x', 61)]],
            [['kind' => 'flag', 'label' => 'x', 'quantity' => 0]], [['kind' => 'flag', 'label' => 'x', 'quantity' => 10000]], [['kind' => 'flag', 'label' => 'x', 'quantity' => 'a']],
            [['kind' => 'flag', 'label' => 'x', 'note' => str_repeat('n', 201)]], ['x'],
        ] as $rows) {
            $this->assertIsString(BattleGameKit::cleanRows($rows), json_encode($rows));
        }
        $sixty = array_fill(0, 60, ['kind' => 'flag', 'label' => 'x']);
        $this->assertIsArray(BattleGameKit::cleanRows($sixty));
        $this->assertIsString(BattleGameKit::cleanRows(array_merge($sixty, [['kind' => 'flag', 'label' => 'x']])), 'the 61st');
    }


    public function testEnoughForIsTheMostPlayersTheSashesCover(): void
    {
        $kit = [['kind' => 'team_marker', 'label' => 'Sashes', 'quantity' => 24], ['kind' => 'flag', 'label' => 'Flags', 'quantity' => 2]];
        $props = [self::prop('team_marker', 1, 'player'), self::prop('flag', 1, 'team')];
        $this->assertSame(24, BattleGameKit::enoughFor($props, $kit, 2));
        $this->assertTrue(BattleGameKit::canRun($props, $kit, 2, 24)['ok']);
        $this->assertFalse(BattleGameKit::canRun($props, $kit, 2, 25)['ok']);
        $this->assertSame(12, BattleGameKit::enoughFor([self::prop('team_marker', 2, 'player')], $kit, 2), 'two sashes each');
    }

    public function testNothingPerPlayerMeansNoLimitAndAShortFixedPropMeansZero(): void
    {
        $kit = [['kind' => 'flag', 'label' => 'Flags', 'quantity' => 2]];
        $this->assertNull(BattleGameKit::enoughFor([self::prop('flag', 1, 'team')], $kit, 2), 'two flags for two teams: no limit from the kit');
        $this->assertSame(0, BattleGameKit::enoughFor([self::prop('flag', 1, 'team')], $kit, 3), 'a third team has no flag');
        $this->assertSame(0, BattleGameKit::enoughFor([self::prop('bell')], [], 2));
        $some = [['kind' => 'team_marker', 'label' => 'Sashes', 'quantity' => null]];
        $this->assertNull(BattleGameKit::enoughFor([self::prop('team_marker', 1, 'player')], $some, 2), '"some" covers any number');
    }

    public function testASubstituteDoesNotLimitTheHeadcount(): void
    {
        $this->assertNull(BattleGameKit::enoughFor([self::prop('bell', 1, 'game', ['substitute' => 'A shield'])], [], 2));
    }
}
