<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Starter games import (review game-wright-20): BattleGame::importStandard and tools/battlegame/import-starter-games.php.
 * The real data file is imported with every title prefixed "BGLTEST starter " so the fixture sweep removes the rows and a
 * real starter set already in ork_test is never touched.
 */
final class BattleGameStarterImportTest extends TestCase
{
    use BattleGameFixture;

    private const FILE = __DIR__ . '/../../tools/battlegame/starter-games.json';
    private const PREFIX = 'BGLTEST starter ';

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
    }

    private const ADDED = ['projectiles', 'spell_balls', 'magic', 'siege', 'youth_ok', 'newcomer_ok', 'duration_min', 'duration_max',
        'setup_minutes', 'players_ideal_min', 'players_ideal_max'];

    protected function tearDown(): void
    {
        // Starter games have no owner, so the fixture only finds them by their title.
        $this->bglSweepStrays();
        $this->tearDownBattleGameFixture();
    }

    /** Each entry is the game's document plus, under 'map', the map beside it in the file (or null). */
    private function docs(): array
    {
        $out = [];
        foreach (json_decode((string) file_get_contents(self::FILE), true)['games'] as $g) {
            $doc = $g['doc'];
            $doc['core']['title'] = self::PREFIX . $doc['core']['title'];
            $out[] = $doc + ['map' => $g['map'] ?? null];
        }
        return $out;
    }

    private function countStarters(): int
    {
        return (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame WHERE title LIKE 'BGLTEST starter %'");
    }

    private function import(array $doc, bool $withMap = true): array
    {
        $map = $doc['map'] ?? null;
        unset($doc['map']);
        $r = (new BattleGame())->importStandard($doc, 0, $withMap ? $map : null);
        $this->assertSame(0, $r['Status'], $doc['core']['title'] . ': ' . json_encode($r));
        return $r;
    }

    /** The document as an importer from before the added keys would have sent it. */
    private function older(array $doc): array
    {
        foreach (self::ADDED as $k) {
            unset($doc['core'][$k]);
        }
        $doc['map'] = null;
        return $doc;
    }

    private function activity(int $id): array
    {
        return $this->pdo->query("SELECT action, detail FROM ork_battlegame_activity WHERE subject_type = 'game' AND subject_id = $id ORDER BY activity_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    private function layouts(int $id): array
    {
        return $this->pdo->query("SELECT * FROM ork_battlegame_layout WHERE battlegame_id = $id ORDER BY layout_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    private function childIds(int $id): array
    {
        $out = [];
        foreach (['team', 'objective', 'zone'] as $t) {
            $out[$t] = $this->pdo->query("SELECT {$t}_id FROM ork_battlegame_{$t} WHERE battlegame_id = $id ORDER BY sort, {$t}_id")->fetchAll(PDO::FETCH_COLUMN);
        }
        return $out;
    }

    private function importAll(): array
    {
        $out = [];
        foreach ($this->docs() as $doc) {
            $r = $this->import($doc);
            $out[$doc['core']['title']] = $r;
        }
        return $out;
    }

    public function testImportingTwiceCreatesEachGameOnce(): void
    {
        $n = count($this->docs());
        $first = $this->importAll();
        $this->assertSame($n, $this->countStarters());
        foreach ($first as $r) {
            $this->assertFalse($r['Skipped']);
            $this->assertFalse($r['Updated']);
        }
        $second = $this->importAll();
        $this->assertSame($n, $this->countStarters(), 're-running must not duplicate');
        foreach ($second as $title => $r) {
            $this->assertTrue($r['Skipped'], $title);
            $this->assertFalse($r['Updated'], $title);
            $this->assertSame($first[$title]['Id'], $r['Id']);
        }
        $this->assertSame('5', (string) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_layout l JOIN ork_battlegame g ON g.battlegame_id = l.battlegame_id WHERE g.title LIKE 'BGLTEST starter %'"));
    }

    public function testImportedGamesArePublicOwnerlessAndReadableByAnyone(): void
    {
        $ids = array_column($this->importAll(), 'Id');
        $player = $this->player('starter', 0, 0);
        foreach ($ids as $id) {
            $row = $this->gameRow((int) $id);
            $this->assertSame(
                ['public', 'amtgard_standard', 'player', '0', '0', 'active'],
                [$row['visibility'], $row['origin_kind'], $row['owner_type'], (string) $row['owner_id'], (string) $row['owner_mundane_id'], $row['status']]
            );
            $this->assertNull($row['share_slug']);
            $this->assertNotNull($row['published_at']);
            $this->assertFalse(BattleGame::manages($row, ['uid' => $player] + BattleGame::emptyViewer()), 'nobody manages a starter game');

            $anon = (new BattleGame())->get((int) $id, 0);
            $this->assertSame(0, $anon['Status'], 'a signed-out visitor reads it');
            $this->assertFalse($anon['Game']['can_edit']);
            $this->assertNotSame('', $anon['Game']['html']['rules']);
            $g = (new BattleGame())->get((int) $id, $player)['Game'];
            $this->assertFalse($g['can_edit']);
            $this->assertTrue($g['can_copy'], 'players can copy a starter game to make it their own');
            $this->assertNotEmpty($g['objectives']);
            $act = $this->pdo->query("SELECT action, detail FROM ork_battlegame_activity WHERE subject_type = 'game' AND subject_id = " . (int) $id)->fetchAll(PDO::FETCH_ASSOC);
            $this->assertSame([['action' => 'create', 'detail' => 'amtgard_standard import']], $act);
        }
        // Listed in the public library for a signed-out visitor.
        $found = (new BattleGame())->search(BattleGame::emptyViewer(), ['q' => 'BGLTEST starter'], 0, 50);
        $this->assertSame(0, $found['Status'], json_encode($found));
        $listed = array_map('intval', array_column($found['Rows'], 'id'));
        foreach ($ids as $id) {
            $this->assertContains((int) $id, $listed, 'a starter game is listed in the public library');
        }
    }

    public function testAnOlderImportIsUpdatedOnce(): void
    {
        $doc = $this->docs()[0];
        $id = (int) $this->import($this->older($doc))['Id'];
        $this->assertSame('1', (string) $this->gameRow($id)['rev']);
        $this->pdo->exec("UPDATE ork_battlegame SET total_min = NULL WHERE battlegame_id = $id");

        $r = $this->import($doc, false);
        $this->assertSame([true, false, $id], [$r['Updated'], $r['Skipped'], (int) $r['Id']]);
        $row = $this->gameRow($id);
        $this->assertSame(['none', '1', '20', '15'], [$row['siege'], (string) $row['youth_ok'], (string) $row['duration_min'], (string) $row['players_ideal_max']]);
        $this->assertSame('2', (string) $row['rev']);
        $this->assertSame('6', (string) $row['total_min'], 'recomputed');
        $log = [['action' => 'create', 'detail' => 'amtgard_standard import'], ['action' => 'update', 'detail' => 'amtgard_standard import']];
        $this->assertSame($log, $this->activity($id));

        $r = $this->import($doc, false);
        $this->assertSame([true, false], [$r['Skipped'], $r['Updated']]);
        $this->assertSame('2', (string) $this->gameRow($id)['rev']);
        $this->assertSame($log, $this->activity($id));
        $this->assertSame(1, $this->countStarters());
    }

    public function testChildRowsAreLeftAlone(): void
    {
        $doc = $this->docs()[0];
        $id = (int) $this->import($this->older($doc))['Id'];
        $before = $this->childIds($id);
        $this->assertNotEmpty($before['team']);
        $this->assertTrue($this->import($doc)['Updated']);
        $this->assertSame($before, $this->childIds($id));
    }

    public function testANewGameGetsItsMap(): void
    {
        $doc = $this->docs()[0];
        $id = (int) $this->import($doc)['Id'];
        $this->assertSame('1', (string) $this->gameRow($id)['layout_count']);
        $rows = $this->layouts($id);
        $this->assertCount(1, $rows);
        $this->assertSame(
            ['generic', null, 'Suggested map', '30', '16'],
            [$rows[0]['kind'], $rows[0]['base_field_id'], $rows[0]['name'], (string) $rows[0]['grid_w'], (string) $rows[0]['grid_h']]
        );
        $ids = $this->childIds($id);
        $used = ['team_id' => [], 'objective_id' => [], 'zone_id' => []];
        $n = 0;
        foreach (json_decode($rows[0]['doc'], true)['layers'] as $layer) {
            foreach ($layer['elements'] as $el) {
                $n++;
                foreach (array_keys($used) as $k) {
                    if (isset($el[$k])) {
                        $used[$k][(int) $el[$k]] = true;
                    }
                }
            }
        }
        $this->assertSame((string) $n, (string) $rows[0]['element_count']);
        foreach (['team_id' => 'team', 'objective_id' => 'objective', 'zone_id' => 'zone'] as $k => $t) {
            $this->assertEqualsCanonicalizing(array_map('intval', $ids[$t]), array_keys($used[$k]), $k);
        }
        $this->assertSame([['action' => 'create', 'detail' => 'amtgard_standard import']], $this->activity($id));
    }

    public function testAnOlderImportGainsItsMapOnce(): void
    {
        $doc = $this->docs()[0];
        $id = (int) $this->import($doc, false)['Id'];
        $this->assertSame([], $this->layouts($id));
        $r = $this->import($doc);
        $this->assertSame([true, false], [$r['Updated'], $r['Skipped']]);
        $this->assertSame('1', (string) $this->gameRow($id)['layout_count']);
        $this->assertSame('1', (string) $this->gameRow($id)['rev'], 'only the map was added');
        $this->assertTrue($this->import($doc)['Skipped']);
        $this->assertSame('1', (string) $this->gameRow($id)['layout_count']);
        $this->assertCount(1, $this->layouts($id));
    }

    public function testAnExistingMapIsKept(): void
    {
        $doc = $this->docs()[0];
        $id = (int) $this->import($doc, false)['Id'];
        $this->pdo->exec("INSERT INTO ork_battlegame_layout (battlegame_id, name, kind, grid_w, grid_h, doc, created_at, updated_at)
            VALUES ($id, 'BGLTEST own map', 'generic', 10, 10, '{}', NOW(), NOW())");
        $before = $this->layouts($id);
        $r = $this->import($doc);
        $this->assertSame([true, false], [$r['Skipped'], $r['Updated']]);
        $this->assertSame($before, $this->layouts($id));
    }

    public function testAHeldGameKeepsItsHold(): void
    {
        $doc = $this->docs()[0];
        $id = (int) $this->import($this->older($doc))['Id'];
        $this->pdo->exec("UPDATE ork_battlegame SET hold_by = 1, visibility = 'private' WHERE battlegame_id = $id");
        $this->assertTrue($this->import($doc)['Updated']);
        $row = $this->gameRow($id);
        $this->assertSame(['1', 'private'], [(string) $row['hold_by'], $row['visibility']]);
    }

    public function testARemovedStarterGameIsNotImportedAgain(): void
    {
        $doc = $this->docs()[0];
        $id = (int) $this->import($this->older($doc))['Id'];
        $this->pdo->exec("UPDATE ork_battlegame SET status = 'removed' WHERE battlegame_id = $id");
        $before = $this->gameRow($id);
        $r = $this->import($doc);
        $this->assertSame([true, false, $id], [$r['Skipped'], $r['Updated'], (int) $r['Id']]);
        $this->assertSame($before, $this->gameRow($id));
        $this->assertSame([], $this->layouts($id));
        $this->assertSame(1, $this->countStarters());
    }

    public function testACaseOnlyFixIsApplied(): void
    {
        $doc = $this->docs()[0];
        $old = $doc;
        $old['core']['rules_md'] .= "\n- the red flag";
        $doc['core']['rules_md'] .= "\n- the Red flag";
        $this->import($old);
        $r = $this->import($doc);
        $this->assertTrue($r['Updated']);
        $this->assertStringContainsString('the Red flag', $this->gameRow((int) $r['Id'])['rules_md']);
    }

    public function testAGameRemovedBetweenTheLookupAndTheUpdateIsLeftAlone(): void
    {
        $doc = $this->docs()[0];
        $id = (int) $this->import($this->older($doc))['Id'];
        $this->pdo->exec("UPDATE ork_battlegame SET status = 'removed' WHERE battlegame_id = $id");
        $before = $this->gameRow($id);
        $map = $doc['map'];
        unset($doc['map']);
        // The status the importer read before its transaction was 'active': call the update directly.
        $update = new ReflectionMethod(BattleGame::class, 'updateStandard');
        $r = $update->invoke(new BattleGame(), $id, BattleGameCatalog::validateDocument($doc, [])['doc'], 0, $map);
        $this->assertSame([true, false], [$r['Skipped'], $r['Updated']]);
        $this->assertSame($before, $this->gameRow($id));
        $this->assertSame([], $this->layouts($id));
    }

    private function preview(array $doc): array
    {
        $map = $doc['map'];
        unset($doc['map']);
        $r = (new BattleGame())->previewStandard($doc, 0, $map);
        $this->assertSame(0, $r['Status'], json_encode($r));
        return [$r['Action'], $r['AddMap'], $r['Removed']];
    }

    public function testThePreviewSaysWhatWouldHappenAndWritesNothing(): void
    {
        $doc = $this->docs()[0];
        $this->assertSame(['create', true, false], $this->preview($doc));
        $this->assertSame(0, $this->countStarters());

        $id = (int) $this->import($this->older($doc))['Id'];
        $before = $this->gameRow($id);
        $this->assertSame(['update', true, false], $this->preview($doc));
        $this->assertSame($before, $this->gameRow($id));
        $this->assertSame([], $this->layouts($id));
        $this->assertCount(1, $this->activity($id));

        foreach ($this->docs() as $each) {
            $this->import($each);
            $this->assertSame(['skip', false, false], $this->preview($each), $each['core']['title']);
        }
        $case = $doc;
        $case['core']['summary'] = strtoupper($case['core']['summary']);
        $this->assertSame(['update', false, false], $this->preview($case));

        $this->pdo->exec("UPDATE ork_battlegame SET status = 'removed' WHERE battlegame_id = $id");
        $this->assertSame(['skip', false, true], $this->preview($case));
    }

    public function testAMapIsLeftOutWithANoteWhenTheTeamsNoLongerMatch(): void
    {
        $doc = $this->docs()[0];
        $id = (int) $this->import($doc, false)['Id'];
        $this->pdo->exec("DELETE FROM ork_battlegame_team WHERE battlegame_id = $id LIMIT 1");
        $map = $doc['map'];
        unset($doc['map']);
        $p = (new BattleGame())->previewStandard($doc, 0, $map);
        $this->assertSame(['skip', false], [$p['Action'], $p['AddMap']]);
        $this->assertStringContainsString('map not added', (string) $p['MapNote']);
        $r = (new BattleGame())->importStandard($doc, 0, $map);
        $this->assertSame([0, true], [$r['Status'], $r['Skipped']]);
        $this->assertStringContainsString('map not added', (string) $r['MapNote']);
        $this->assertSame([], $this->layouts($id));
    }

    public function testABlankMapNameIsRefused(): void
    {
        $doc = $this->docs()[0];
        $map = ['name' => "  \t "] + $doc['map'];
        unset($doc['map']);
        foreach (['previewStandard', 'importStandard'] as $method) {
            $r = (new BattleGame())->$method($doc, 0, $map);
            $this->assertSame(1, $r['Status'], $method);
            $this->assertArrayHasKey('map.name', $r['Errors'], $method);
        }
        $this->assertSame(0, $this->countStarters());
    }

    public function testStartersListsThem(): void
    {
        $first = $this->importAll();
        $removed = array_key_first($first);
        $this->pdo->exec("UPDATE ork_battlegame SET status = 'removed' WHERE battlegame_id = " . (int) $first[$removed]['Id']);
        $owner = $this->player('starterown', 0, 0);
        $own = $this->completeGame($owner, ['title' => self::PREFIX . 'my copy', 'origin_kind' => 'amtgard_standard'], ['visibility' => 'public']);

        $list = (new BattleGame())->starters();
        $mine = array_values(array_filter($list, static fn ($g) => str_starts_with($g['title'], self::PREFIX)));
        $want = $first;
        unset($want[$removed]);
        ksort($want, SORT_STRING | SORT_FLAG_CASE);
        $this->assertSame(array_keys($want), array_column($mine, 'title'));
        $this->assertSame(array_map('intval', array_column($want, 'Id')), array_column($mine, 'id'));
        $this->assertNotContains($own, array_column($list, 'id'));
        foreach ($mine as $g) {
            $this->assertSame(['id', 'title', 'summary'], array_keys($g));
            $this->assertNotSame('', $g['summary']);
        }
    }

    public function testAPlayersOwnGameWithTheSameTitleDoesNotBlockTheImport(): void
    {
        $doc = $this->docs()[0];
        $owner = $this->player('starterown', 0, 0);
        $this->game($owner, [], ['title' => $doc['core']['title'], 'origin_kind' => 'amtgard_standard']);
        $r = $this->import($doc);
        $this->assertFalse($r['Skipped']);
    }

    public function testInvalidIncompleteOrPlayerCreditedGamesAreRefused(): void
    {
        $doc = $this->docs()[0];
        unset($doc['map']);
        $bad = $doc;
        unset($bad['core']['players_min']);
        $r = (new BattleGame())->importStandard($bad);
        $this->assertSame(1, $r['Status']);
        $this->assertArrayHasKey('core.players_min', $r['Errors'], 'a public game must pass shareProblems');

        $player = $this->player('startercred', 0, 0);
        $cred = $doc;
        $cred['credits'] = [['key' => 'c1', 'role' => 'original_author', 'mundane_id' => $player, 'person_name' => 'Someone']];
        $r = (new BattleGame())->importStandard($cred);
        $this->assertSame(1, $r['Status']);
        $this->assertArrayHasKey('credits.0.mundane_id', $r['Errors']);
        $this->assertSame(0, $this->countStarters());
    }

    public function testTheCliImportsAndReRunsCleanly(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'bglstarter');
        file_put_contents($tmp, json_encode(['games' => array_map(static function ($d) {
            $map = $d['map'];
            unset($d['map']);
            return ['name' => $d['core']['title'], 'doc' => $d] + ($map === null ? [] : ['map' => $map]);
        }, array_slice($this->docs(), 0, 2))]));
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../../tools/battlegame/import-starter-games.php') . ' --test --file=' . escapeshellarg($tmp);
        exec($cmd . ' 2>&1', $out1, $rc1);
        exec($cmd . ' 2>&1', $out2, $rc2);
        exec($cmd . ' --dry-run 2>&1', $out3, $rc3);
        $changed = json_decode((string) file_get_contents($tmp), true);
        $changed['games'][0]['doc']['core']['summary'] .= ' BGLTEST';
        file_put_contents($tmp, json_encode($changed));
        exec($cmd . ' 2>&1', $out4, $rc4);
        unlink($tmp);
        $this->assertSame([0, 0, 0], [$rc1, $rc2, $rc3], implode("\n", array_merge($out1, $out2, $out3)));
        $this->assertCount(2, preg_grep('/^CREATED /', $out1));
        $this->assertCount(2, preg_grep('/^SKIPPED /', $out2));
        $this->assertCount(2, preg_grep('/^OK .*: would SKIP #\d+ \(nothing to change\)$/', $out3));
        $this->assertSame(0, $rc4, implode("\n", $out4));
        $this->assertCount(1, preg_grep('/^UPDATED /', $out4));
        $this->assertCount(1, preg_grep('/^SKIPPED /', $out4));
        $this->assertSame(2, $this->countStarters());
    }
}
