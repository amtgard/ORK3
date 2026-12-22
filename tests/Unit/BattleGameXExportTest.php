<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** CA-10: the pure text builders. */
final class BattleGameXExportTest extends TestCase
{
    private function ringTheBell(): array
    {
        $all  = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/battlegames/research-examples.json'), true);
        $doc  = $all[0]['doc'];
        $game = ['core' => $doc['core'], 'summary_line' => '2 or more players'] + array_diff_key($doc, ['core' => 1]);
        $game['credits'][0]['mundane_id'] = 4242;
        $game['credits'][0]['kingdom_id'] = 31337;
        $game['credits'][0]['park_id'] = 27182;
        $game['teams'][0]['mundane_id'] = 7;
        return $game;
    }

    public function testEasygardForRingTheBellIsPinned(): void
    {
        $expected = "Name: Ring the Bell\nObjective: Strike a target\nTeams: Red, Blue\nLives: Unlimited\n"
            . "Respawn: After a count (15 seconds), at base\nRefresh:\nPlayers: 2\nTypes: Ditch, Militia, Full class\n"
            . "Equipment: Bell\nCredited To: Original author Amtgard standard\n\nEach team guards a bell.\nRing theirs three times.\n";
        $this->assertSame($expected, BattleGameExport::easygard($this->ringTheBell(), ['rules_md' => "Each team guards a bell.\nRing theirs three times."]));
    }

    public function testJsonRoundTripsAndOmitsPrivateKeys(): void
    {
        $game = $this->ringTheBell();
        $game += ['owner' => ['id' => 9, 'persona' => 'Someone'], 'share_slug' => 'abcdefghijklmnop', 'hold' => ['by' => 1], 'play_count' => 5,
            'save_count' => 3, 'copy_count' => 2, 'scope_label' => 'Park A', 'visibility' => 'public', 'can_edit' => true];
        $layouts = [[
            'id' => 5, 'name' => 'Field', 'kind' => 'field', 'doc' => ['els' => []], 'rev' => 3, 'acks' => [1], 'site_rules' => ['x'],
            'base' => ['field_id' => 77, 'version' => 2, 'doc' => ['els' => [1]], 'grid' => ['w' => 4, 'h' => 5], 'can_view' => false, 'name' => 'Secret Park Field'],
        ]];
        $json = BattleGameExport::json($game, $layouts, ['rules_md' => '**bold**'], '2026-12-15T00:00:00+00:00');
        $d = json_decode($json, true);
        $this->assertSame('ork-battlegame', $d['format']);
        $this->assertSame(1, $d['version']);
        $this->assertSame('2026-12-15T00:00:00+00:00', $d['exported_at']);
        $this->assertSame('Ring the Bell', $d['game']['core']['title']);
        $this->assertSame('**bold**', $d['game']['core']['rules_md'], 'Markdown is the source text');
        $this->assertCount(2, $d['game']['teams']);
        foreach (['owner_mundane_id', 'share_slug', 'mundane_id', 'hold', 'save_count', 'copy_count', 'play_count', 'scope_label', 'persona', 'Secret Park Field', 'field_id', 'can_edit', '4242', 'visibility', '31337', '27182', 'kingdom_id'] as $needle) {
            $this->assertStringNotContainsString($needle, $json, $needle);
        }
        $this->assertSame([['name' => 'Field', 'kind' => 'field', 'doc' => ['els' => []], 'base' => ['grid' => ['w' => 4, 'h' => 5], 'doc' => ['els' => [1]]]]], $d['layouts']);
        $this->assertSame([], json_decode(BattleGameExport::json($game, [], [], 'x'), true)['layouts']);
    }

    public function testMarkdownIsSourceTextAndListsLayoutsByName(): void
    {
        $md = BattleGameExport::markdown($this->ringTheBell(), [['name' => 'Field <b>', 'kind' => 'field']], ['rules_md' => "Ring it.\n\n- one", 'safety_md' => '']);
        $this->assertStringStartsWith("# Ring the Bell\n", $md);
        $this->assertStringContainsString("## Rules\n\nRing it.\n\n- one\n", $md);
        $this->assertStringNotContainsString('## Safety', $md, 'empty sections are left out');
        $this->assertStringContainsString("- Field <b> (field)\n", $md, 'text stays text');
        $this->assertStringNotContainsString('4242', $md);
        $this->assertStringEndsWith("\n", $md);
    }

    public function testFilenameIsSafe(): void
    {
        $this->assertSame('script-hunt.md', BattleGameExport::filename('<script>Hunt!', 'md'));
        $this->assertSame('battle-game.json', BattleGameExport::filename('!!!', 'json'));
        $this->assertSame('battle-game.txt', BattleGameExport::filename('', 'txt'));
        $this->assertSame('a-b-c.md', BattleGameExport::filename("  A\r\n B\"; C ", 'md'));
        $long = BattleGameExport::filename(str_repeat('abc ', 40), 'md');
        $this->assertLessThanOrEqual(63, strlen($long));
        $this->assertMatchesRegularExpression('/^[a-z0-9-]+\.md$/', $long);
        $this->assertDoesNotMatchRegularExpression('/-\.md$/', $long);
        $this->assertSame('x.md', BattleGameExport::filename('x', '../m d'));
    }

    /** Review gatekeeper-18: a credit its player has not confirmed never leaves the ORK in an export. */
    public function testExportsLeaveUnconfirmedPlayerCreditsOut(): void
    {
        $game = [
            'core' => ['title' => 'BGLTEST consent', 'summary' => '', 'origin_kind' => 'unset'],
            'credits' => [
                ['id' => 1, 'role' => 'original_author', 'person_name' => 'Amtgard', 'mundane_id' => null, 'pending' => false, 'is_me' => false],
                ['id' => 2, 'role' => 'adapter', 'person_name' => 'Five', 'mundane_id' => 5, 'pending' => false, 'is_me' => false],
                ['id' => 3, 'role' => 'editor', 'person_name' => 'Six', 'mundane_id' => 6, 'pending' => true, 'is_me' => false],
            ],
            'summary_line' => '',
        ];
        $d = json_decode(BattleGameExport::json($game, [], [], '2026-12-22T00:00:00+00:00'), true);
        $this->assertSame(['Amtgard', 'Five'], array_column($d['game']['credits'], 'person_name'));
        foreach ($d['game']['credits'] as $c) {
            $this->assertArrayNotHasKey('pending', $c);
            $this->assertArrayNotHasKey('is_me', $c);
        }
        $md = BattleGameExport::markdown($game);
        $this->assertStringContainsString('Five', $md);
        $this->assertStringNotContainsString('Six', $md);
        $this->assertStringNotContainsString('Six', BattleGameExport::easygard($game));
    }
}
