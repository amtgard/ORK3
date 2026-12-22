<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Phase 8: attendance-aware suggestions (headcount, tiers, visibility, park rules, recency, EXPLAIN). */
final class BattleGameSuggestAttendanceTest extends TestCase
{
    use BattleGameFieldFixture;
    use BattleGameAttendanceFixture;

    /** @var array<string, int> */
    private array $o;
    private string $today;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->bgaRows = [];
        $this->o = $this->shareOrg();
        $this->today = date('Y-m-d');
    }

    protected function tearDown(): void
    {
        $this->bgaCleanup();
        $this->tearDownBattleGameFieldFixture();
    }

    private function bg(): BattleGame
    {
        return new BattleGame();
    }

    private function viewerOf(int $uid): array
    {
        return $this->bg()->viewer($uid);
    }

    /** A public game with a total range. */
    private function pub(string $title, ?int $min, ?int $max, array $core = [], array $sql = []): int
    {
        return $this->game($this->o['owner'], $core + ['total_min' => $min, 'total_max' => $max, 'summary' => 'x'], ['title' => 'BGLTEST ' . $title, 'visibility' => 'public'] + $sql);
    }

    private function signIn(int $count, array $o = [], ?int $parkId = null): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $p = $this->player('att' . $i . bin2hex(random_bytes(2)), $this->o['A'], $this->o['K']);
            $this->bgaSignIn($parkId ?? $this->o['A'], $this->o['K'], $p, $o);
            $ids[] = $p;
        }
        return $ids;
    }

    private function suggest(int $uid, array $req = []): array
    {
        $req += ['park_id' => $this->o['A'], 'date' => $this->today];
        return $this->bg()->suggest($this->viewerOf($uid), BattleGame::normalizeSuggest($req));
    }

    private function titles(array $tier): array
    {
        return array_map(static fn ($c) => substr((string) $c['title'], 8), $tier);
    }

    public function testTheHeadcountCountsDistinctPlayersAtTheParkOnThatDayOnly(): void
    {
        $ids = $this->signIn(3);
        $this->bgaSignIn($this->o['A'], $this->o['K'], $ids[0], ['class_id' => 1]);                               // same player twice
        $this->bgaSignIn($this->o['A'], $this->o['K'], $ids[1], ['date' => date('Y-m-d', strtotime('-1 day'))]); // other day
        $on = $this->player('online', $this->o['A'], $this->o['K']);
        $this->bgaSignIn($this->o['A'], $this->o['K'], $on, ['online' => 1]);
        $ev = $this->player('event', $this->o['A'], $this->o['K']);
        $this->bgaSignIn($this->o['A'], $this->o['K'], $ev, ['event_id' => 999999]);
        $other = $this->player('other', $this->o['A2'], $this->o['K']);
        $this->bgaSignIn($this->o['A2'], $this->o['K'], $other);
        $r = $this->suggest($this->o['owner']);
        $this->assertSame(0, $r['Status']);
        $this->assertSame(3, $r['Count']['signed_in']);
        $this->assertSame(3, $r['Count']['used']);
    }

    public function testTheManualCountOverridesAndNobodyGivesAMessage(): void
    {
        $this->assertSame('Nobody is signed in yet. Enter how many are playing.', $this->suggest($this->o['owner'])['Message']);
        $this->signIn(2);
        $r = $this->suggest($this->o['owner'], ['n' => 9]);
        $this->assertSame(2, $r['Count']['signed_in']);
        $this->assertSame(9, $r['Count']['used']);
        $this->assertNull($r['Message']);
    }

    public function testTiersAtSixPlayers(): void
    {
        $this->pub('Four to six', 4, 6, ['players_ideal_min' => 5, 'players_ideal_max' => 6]);
        $this->pub('Twenty', 20, 40);
        $this->pub('Seven', 7, 30);
        $this->pub('Silent', null, null);
        $this->signIn(6);
        $r = $this->suggest($this->o['owner']);
        $all = array_merge($this->titles($r['Tiers']['great']), $this->titles($r['Tiers']['fits']));
        $this->assertContains('Four to six', $all);
        $this->assertSame(['Seven'], $this->titles($r['Tiers']['stretch']));
        foreach (['great', 'fits', 'stretch'] as $t) {
            $this->assertNotContains('Twenty', $this->titles($r['Tiers'][$t]));
        }
        $this->assertGreaterThanOrEqual(1, $r['Tiers']['unknown_count']);
    }

    public function testTheResponseNamesNoPlayerAndNoAttendanceRow(): void
    {
        $this->pub('Any', 2, 20);
        $ids = $this->signIn(4);
        $json = json_encode($this->suggest($this->o['outsider']));
        foreach ($ids as $id) {
            $this->assertStringNotContainsString('BGLTEST att', $json);
        }
        $this->assertStringNotContainsString('mundane', $json);
    }

    public function testASignedOutViewerSeesOnlyPublicGamesAndAParkMateAlsoSeesTheParksGames(): void
    {
        $this->pub('Open', 2, 20);
        $this->game($this->o['owner'], ['total_min' => 2, 'total_max' => 20, 'summary' => 'x'], ['title' => 'BGLTEST Parks', 'visibility' => 'park', 'scope_park_id' => $this->o['A'], 'scope_kingdom_id' => $this->o['K']]);
        $this->game($this->o['owner'], ['total_min' => 2, 'total_max' => 20, 'summary' => 'x'], ['title' => 'BGLTEST Mine']);
        $this->signIn(6);
        $anon = $this->titles(array_merge(...array_values(array_intersect_key($this->suggest(0)['Tiers'], ['great' => 1, 'fits' => 1, 'stretch' => 1]))));
        $this->assertContains('Open', $anon);
        $this->assertNotContains('Parks', $anon);
        $this->assertNotContains('Mine', $anon);
        $mate = $this->suggest($this->o['aMate'])['Tiers'];
        $mt = $this->titles(array_merge($mate['great'], $mate['fits'], $mate['stretch']));
        $this->assertContains('Parks', $mt);
        $this->assertNotContains('Mine', $mt);
        $out = $this->suggest($this->o['outsider'])['Tiers'];
        $this->assertNotContains('Parks', $this->titles(array_merge($out['great'], $out['fits'], $out['stretch'])));
    }

    public function testMoreThanFiveHundredCandidatesAreCappedAndTheAnswerStaysSmall(): void
    {
        $now = date('Y-m-d H:i:s');
        $rows = [];
        for ($i = 0; $i < 520; $i++) {
            $rows[] = '(' . $this->o['owner'] . ", 'BGLTEST bulk $i', 'public', 'active', 1, 2, 20, '$now', '$now')";
        }
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . 'battlegame (owner_mundane_id, title, visibility, status, rev, total_min, total_max, created_at, updated_at) VALUES ' . implode(',', $rows));
        $ids = $this->pdo->query("SELECT battlegame_id FROM " . DB_PREFIX . "battlegame WHERE title LIKE 'BGLTEST bulk %'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $this->trackGame((int) $id);
        }
        $c = $this->bg()->suggestCandidates($this->viewerOf($this->o['owner']), 8, BattleGame::normalizeFilters([]), false);
        $this->assertCount(500, $c['rows']);
        $this->assertTrue($c['capped']);
        $this->signIn(8);
        $r = $this->suggest($this->o['owner']);
        $this->assertLessThanOrEqual(25, count($r['Tiers']['great']) + 0);
        $this->assertGreaterThan(25, $r['Tiers']['totals']['great'] + $r['Tiers']['totals']['fits']);
    }

    public function testTheCapKeepsTheBestFitsNotTheNewestEdits(): void
    {
        // Review 8 I1: one older park-shared game ideal for 8, plus 510 newer wide public games; the park's own game must stay in "great".
        $park = $this->game(
            $this->o['owner'],
            ['total_min' => 6, 'total_max' => 10, 'players_ideal_min' => 8, 'players_ideal_max' => 8, 'summary' => 'x'],
            ['title' => 'BGLTEST ParkGreat', 'visibility' => 'park', 'scope_park_id' => $this->o['A'], 'scope_kingdom_id' => $this->o['K']]
        );
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame SET updated_at = '2025-01-01 00:00:00' WHERE battlegame_id = $park");
        $now  = date('Y-m-d H:i:s');
        $rows = [];
        for ($i = 0; $i < 510; $i++) {
            $rows[] = '(' . $this->o['owner'] . ", 'BGLTEST wide $i', 'public', 'active', 1, 2, 100, '$now', '$now')";
        }
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . 'battlegame (owner_mundane_id, title, visibility, status, rev, total_min, total_max, created_at, updated_at) VALUES ' . implode(',', $rows));
        foreach ($this->pdo->query("SELECT battlegame_id FROM " . DB_PREFIX . "battlegame WHERE title LIKE 'BGLTEST wide %'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $this->trackGame((int) $id);
        }
        $r = $this->suggest($this->o['aMate'], ['n' => 8]);
        $this->assertTrue($r['Capped']);
        $this->assertContains('ParkGreat', $this->titles($r['Tiers']['great']));
        // A signed-out viewer cannot see the park game; the cap still holds.
        $this->assertNotContains('ParkGreat', $this->titles($this->suggest(0, ['n' => 8])['Tiers']['great']));
    }

    public function testSiteRulesComeFromTheParksOwnFieldsAndFilterByDefault(): void
    {
        $archer  = $this->pub('Archers', 4, 20, [], []);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame SET projectiles = 'required' WHERE battlegame_id = $archer");
        $this->pub('Melee', 4, 20, ['projectiles' => 'none']);
        $f = $this->fieldRowInsert($this->o['owner'], ['owner_type' => 'park', 'owner_id' => $this->o['A'], 'park_id' => $this->o['A'], 'visibility' => 'public']);
        $this->bglInsert('battlegame_field_rule', ['field_id' => $f, 'rule' => 'no_projectiles', 'value_int' => null, 'value_text' => '', 'note' => '']);
        $this->signIn(8);
        $r = $this->suggest($this->o['owner']);
        $this->assertSame('no_projectiles', $r['ParkRules'][0]['rule']);
        $this->assertTrue($r['ParkRules'][0]['on']);
        $this->assertCount(1, $r['Fields']);
        $t = $this->titles(array_merge($r['Tiers']['great'], $r['Tiers']['fits'], $r['Tiers']['stretch']));
        $this->assertContains('Melee', $t);
        $this->assertNotContains('Archers', $t);
        // The user turns the rule off.
        $r2 = $this->suggest($this->o['owner'], ['rules_touched' => '1', 'rules' => []]);
        $t2 = $this->titles(array_merge($r2['Tiers']['great'], $r2['Tiers']['fits'], $r2['Tiers']['stretch']));
        $this->assertContains('Archers', $t2);
        // A private field the viewer cannot see gives no rules and is not listed.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame_field SET visibility = 'private' WHERE field_id = $f");
        $r3 = $this->suggest($this->o['outsider']);
        $this->assertSame([], $r3['ParkRules']);
        $this->assertSame([], $r3['Fields']);
    }

    public function testAGameRecentlyPlayedHereRanksLowerAndIsTagged(): void
    {
        $a = $this->pub('Alpha', 4, 20);
        $b = $this->pub('Bravo', 4, 20);
        $this->bgaPlay($a, $this->o['A'], date('Y-m-d', strtotime('-3 days')), $this->o['parkOfficer']);
        $this->signIn(8);
        $r = $this->suggest($this->o['owner']);
        $rows = array_merge($r['Tiers']['great'], $r['Tiers']['fits']);
        $order = $this->titles($rows);
        $this->assertLessThan(array_search('Alpha', $order, true), array_search('Bravo', $order, true));
        $alpha = array_values(array_filter($rows, static fn ($c) => $c['title'] === 'BGLTEST Alpha'))[0];
        $this->assertContains('Played here this week', $alpha['why']);
        // Another park's play does not count.
        $this->bgaPlay($b, $this->o['A2'], $this->today, $this->o['parkOfficer']);
        $r = $this->suggest($this->o['owner']);
        $bravo = array_values(array_filter(array_merge($r['Tiers']['great'], $r['Tiers']['fits']), static fn ($c) => $c['title'] === 'BGLTEST Bravo'))[0];
        $this->assertNotContains('Played here today', $bravo['why']);
    }

    public function testALayoutOnThisParksFieldBoostsOnlyItsOwnGame(): void
    {
        $a = $this->pub('Mapped', 4, 20);
        $b = $this->pub('Unmapped', 4, 20);
        $other = $this->pub('Other game', 4, 20);
        $f = $this->fieldRowInsert($this->o['owner'], ['owner_type' => 'park', 'owner_id' => $this->o['A'], 'park_id' => $this->o['A'], 'visibility' => 'public']);
        $this->bglInsert('battlegame_layout', ['battlegame_id' => $a, 'name' => 'BGLTEST layout', 'kind' => 'site', 'base_field_id' => $f, 'base_version' => 1,
            'grid_w' => 20, 'grid_h' => 14, 'doc' => '{}', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $this->signIn(8);
        $r = $this->suggest($this->o['owner']);
        $by = [];
        foreach (array_merge($r['Tiers']['great'], $r['Tiers']['fits']) as $c) {
            $by[$c['title']] = $c;
        }
        $this->assertTrue($by['BGLTEST Mapped']['on_park_field']);
        $this->assertFalse($by['BGLTEST Unmapped']['on_park_field']);
        $this->assertFalse($by['BGLTEST Other game']['on_park_field']);
    }

    public function testTheHeadcountQueryUsesTheParkDateIndexNotAFullScan(): void
    {
        $this->signIn(2);
        $rows = $this->pdo->query('EXPLAIN ' . BattleGame::headcountSql($this->o['A'], $this->today))->fetchAll(PDO::FETCH_ASSOC);
        $att = array_values(array_filter($rows, static fn ($r) => ($r['table'] ?? '') === 'a'))[0];
        $this->assertNotSame('ALL', $att['type'], json_encode($att));
        $this->assertNotEmpty($att['key'], json_encode($att));
    }

    public function testSuggestingWritesNothing(): void
    {
        $this->pub('Any', 2, 20);
        $this->signIn(4);
        $before = $this->bgaRowCount($this->o['A']);
        $plays = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_play')->fetchColumn();
        $this->suggest($this->o['parkOfficer']);
        $this->assertSame($before, $this->bgaRowCount($this->o['A']));
        $this->assertSame($plays, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_play')->fetchColumn());
    }

    public function testBadParksAndDatesAreRefused(): void
    {
        $this->assertSame(1, $this->suggest($this->o['owner'], ['park_id' => 0])['Status']);
        $this->assertSame(1, $this->suggest($this->o['owner'], ['date' => 'nope'])['Status']);
    }

    public function testCasterClassesGiveAClassHint(): void
    {
        $cid = (int) $this->pdo->query("SELECT class_id FROM " . DB_PREFIX . "class WHERE name = 'Wizard' LIMIT 1")->fetchColumn();
        if ($cid === 0) {
            $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "class (name, active) VALUES ('Wizard', 1)");
            $cid = (int) $this->pdo->lastInsertId();
            $this->fx['class'][] = $cid;
        }
        $p = $this->player('wiz', $this->o['A'], $this->o['K']);
        $this->bgaSignIn($this->o['A'], $this->o['K'], $p, ['class_id' => $cid]);
        $this->signIn(2);
        $r = $this->suggest($this->o['owner']);
        $this->assertSame(['casters' => 1, 'total' => 3], $r['ClassHint']);
        $this->assertSame('Wizard', $r['ClassTallies'][0]['name']);
    }
}
