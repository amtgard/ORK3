<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** CA-01: the pure card builder. Everything it returns is plain text taken from stored fields; nothing is invented. */
final class BattleGameXCardTest extends TestCase
{
    private function game(array $core = [], array $more = []): array
    {
        return $more + [
            'id' => 7,
            'core' => $core + ['title' => 'Ring the Bell', 'summary' => 'Ring your bell before they ring theirs.', 'team_structure' => 'two_team',
                'lives_mode' => 'single', 'lives_count' => null, 'lives_formula' => '', 'respawn_trigger' => 'count', 'respawn_seconds' => 30, 'respawn_seconds_max' => null,
                'respawn_location' => 'base', 'refresh_trigger' => null, 'refresh_value' => null, 'win_metric' => 'points', 'win_score_target' => 3, 'win_margin' => null, 'time_limit' => null],
            'teams' => [['id' => 1, 'name' => 'Reds', 'color' => 'red', 'note' => ''], ['id' => 2, 'name' => 'Blues', 'color' => 'blue', 'note' => 'Start by the gate']],
            'roles' => [], 'objectives' => [], 'props' => [], 'staff' => [], 'zones' => [], 'objects' => [],
            'modes' => [], 'html' => ['setup' => '', 'safety' => ''], 'totals' => ['min' => 6, 'max' => 40],
        ];
    }

    public function testTheFrontCarriesTheFactsTheGameStores(): void
    {
        $c = BattleGameCard::build($this->game())['front'];
        $this->assertSame('Ring the Bell', $c['title']);
        $this->assertSame('Ring your bell before they ring theirs.', $c['objective']);
        $this->assertSame('One life', $c['lives']);
        $this->assertSame('30 count, at base', $c['respawn']);
        $this->assertSame('', $c['refresh'], 'an unset refresh is left off, not invented');
        $this->assertSame('First to a score: 3', $c['win']);
        $this->assertSame('Red', $c['teams'][0]['color_label']);
        $this->assertSame('Start by the gate', $c['teams'][1]['note']);
    }

    public function testAnUnsetFactIsLeftOffTheCard(): void
    {
        $c = BattleGameCard::build($this->game(['lives_mode' => 'unset', 'respawn_trigger' => 'unset', 'win_metric' => 'unset']))['front'];
        $this->assertSame(['', '', ''], [$c['lives'], $c['respawn'], $c['win']]);
    }

    public function testTheChosenModesRespawnCountReplacesTheBaseCount(): void
    {
        $g = $this->game([], ['modes' => [['mode' => 'ditch', 'fit' => 'designed', 'respawn_seconds' => 15], ['mode' => 'full_class', 'fit' => 'works', 'respawn_seconds' => 60]]]);
        $this->assertSame('15 count, at base (Ditch)', BattleGameCard::build($g, 'ditch')['front']['respawn']);
        $this->assertSame('60 count, at base (Full class)', BattleGameCard::build($g, 'full_class')['front']['respawn']);
        $any = BattleGameCard::build($g, '')['front']['respawn'];
        $this->assertStringContainsString('30 count, at base', $any);
        $this->assertStringContainsString('15 count when played as Ditch', $any);
        $this->assertStringContainsString('60 count when played as Full class', $any);
        $this->assertSame('', BattleGameCard::build($g, 'not_a_mode')['mode'], 'an unknown mode is ignored');
    }

    public function testARangeOfCountsAndTheRefreshReadWell(): void
    {
        $c = BattleGameCard::build($this->game(['respawn_seconds' => 30, 'respawn_seconds_max' => 60, 'refresh_trigger' => 'interval_minutes', 'refresh_value' => 10]))['front'];
        $this->assertSame('30 to 60 count, at base', $c['respawn']);
        $this->assertSame('Every 10 minutes', $c['refresh']);
    }

    public function testSetupAndSafetyComeFromTheRenderedTextWithoutMarkup(): void
    {
        $g = $this->game([], ['html' => ['setup' => "<ul><li>Place the <em>bell</em> at each base</li><li>Mark the &amp; boundary</li></ul><script>alert(1)</script>", 'safety' => '<p>No head shots.</p>']]);
        $b = BattleGameCard::build($g)['back'];
        $this->assertSame(['Place the bell at each base', 'Mark the & boundary', 'alert(1)'], $b['setup']);
        $this->assertSame(['No head shots.'], $b['safety']);
        $this->assertSame([], BattleGameCard::plainLines(''));
        $this->assertCount(40, BattleGameCard::plainLines(str_repeat('<li>x</li>', 80)));
    }

    public function testTheScoreGridHasOneColumnPerTeamOrPlayerRowsForFreeForAll(): void
    {
        $g = BattleGameCard::scoreGrid($this->game());
        $this->assertSame(['Reds', 'Blues'], $g['columns']);
        $this->assertSame(10, $g['rows']);
        $this->assertFalse($g['time_column']);
        $ffa = BattleGameCard::scoreGrid($this->game(['team_structure' => 'free_for_all'], ['teams' => []]));
        $this->assertSame(['Player', 'Tally'], $ffa['columns']);
        $this->assertTrue(BattleGameCard::scoreGrid($this->game(['win_metric' => 'hold_time']))['time_column']);
        $this->assertSame(['Team A', 'Team B'], BattleGameCard::scoreGrid($this->game([], ['teams' => []]))['columns']);
    }

    public function testALongBriefingIsFlaggedWhenTheFrontHasMoreThanTwelveLines(): void
    {
        $this->assertFalse(BattleGameCard::build($this->game())['long_briefing']);
        $zones = [];
        for ($i = 1; $i <= 9; $i++) {
            $zones[] = ['kind' => 'base', 'name' => 'Zone ' . $i, 'effect' => ''];
        }
        $b = BattleGameCard::build($this->game([], ['zones' => $zones]));
        $this->assertGreaterThan(12, $b['front_lines']);
        $this->assertTrue($b['long_briefing']);
        $this->assertSame('Zone 1 (Base)', $b['front']['zones'][0]);
        $this->assertSame('base', BattleGameCard::build($this->game([], ['zones' => [['kind' => 'base', 'name' => 'base', 'effect' => '']]]))['front']['zones'][0], 'a name that repeats its kind is said once');
    }

    public function testChantsAreOnlyWhatIsAlreadyWrittenDown(): void
    {
        $this->assertSame([], BattleGameCard::build($this->game())['front']['chants']);
        $g = $this->game([], ['zones' => [['kind' => 'base', 'name' => 'Keep', 'effect' => 'Defenders chant "Hold the keep" to reset.']]]);
        $this->assertSame(['Defenders chant "Hold the keep" to reset.'], BattleGameCard::build($g)['front']['chants']);
    }

    public function testPropsAndStaffRead(): void
    {
        $g = $this->game([], ['props' => [['kind' => 'bell', 'label' => 'Bell', 'quantity' => 2, 'quantity_per' => 'team', 'required' => true, 'substitute' => 'a pot lid']],
            'staff' => [['role' => 'head_reeve', 'quantity' => 1, 'note' => 'stands mid-field']]]);
        $b = BattleGameCard::build($g)['back'];
        $this->assertSame('2 per team', $b['props'][0]['quantity']);
        $this->assertSame('a pot lid', $b['props'][0]['substitute']);
        $this->assertSame(['Head reeve x1: stands mid-field'], $b['staff']);
    }

    public function testAnEmptyPayloadDoesNotThrow(): void
    {
        $b = BattleGameCard::build([]);
        $this->assertSame('', $b['front']['title']);
        $this->assertFalse($b['long_briefing']);
    }

    public function testTheQrIsAPngDataUriAndLeavesNoTempFile(): void
    {
        $before = glob(sys_get_temp_dir() . '/bglqr*') ?: [];
        $uri = BattleGameCard::qrDataUri('https://example.test/index.php?Route=BattleGame/s/abcdefghij012345');
        if ($uri === null) {
            $this->markTestSkipped('GD is not available.');
        }
        $this->assertStringStartsWith('data:image/png;base64,', $uri);
        $png = base64_decode(substr($uri, 22), true);
        $this->assertSame("\x89PNG", substr((string) $png, 0, 4));
        $this->assertSame($before, glob(sys_get_temp_dir() . '/bglqr*') ?: []);
    }
}
