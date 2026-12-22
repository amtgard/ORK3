<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** BattleGame reads and writes against the local test database (README 5.3 to 5.6). */
final class BattleGameTest extends TestCase
{
    use BattleGameFixture;

    private int $kingdomK;
    private int $parkA;
    private int $owner;
    private int $other;

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
        $this->kingdomK = $this->kingdom('K');
        $this->parkA    = $this->park($this->kingdomK, 'A');
        $this->owner    = $this->player('owner', $this->parkA, $this->kingdomK);
        $this->other    = $this->player('other', $this->parkA, $this->kingdomK);
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFixture();
    }

    private function bg(): BattleGame
    {
        return new BattleGame();
    }

    /** Create through the domain class and track the game for teardown. */
    private function make(array $doc, ?int $uid = null): array
    {
        $r = $this->bg()->create($uid ?? $this->owner, $doc);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->trackGame($r['Id']);
        return $r;
    }

    /** The shape update() takes, from a get() payload. */
    private function docOf(array $game): array
    {
        $doc = ['core' => $game['core']];
        foreach (['modes', 'purposes', 'tags', 'teams', 'roles', 'objectives', 'restrictions', 'props', 'variants', 'credits', 'objects', 'zones', 'staff'] as $l) {
            $doc[$l] = $game[$l];
        }
        return $doc;
    }

    private function fullDoc(int $classId): array
    {
        return [
            'core' => [
                'title' => 'BGLTEST Full', 'summary' => 'Capture the flag.', 'team_structure' => 'two_team', 'count_basis' => 'per_team',
                'players_min' => 4, 'players_max' => 10, 'lives_mode' => 'fixed_per_player', 'lives_count' => 3,
                'respawn_trigger' => 'count', 'respawn_seconds' => 30, 'respawn_location' => 'base',
                'rules_md' => "**Bold** rule <script>alert(1)</script>\n\n- one", 'win_metric' => 'points', 'win_score_target' => 3,
            ],
            'modes'      => [['mode' => 'ditch', 'fit' => 'designed'], ['mode' => 'militia']],
            'purposes'   => ['casual', 'competitive'],
            'tags'       => ['Flag', 'classic'],
            'teams'      => [['key' => 'n1', 'name' => 'Red', 'color' => 'red'], ['key' => 'n2', 'name' => 'Blue', 'color' => 'blue']],
            'roles'      => [['key' => 'r1', 'name' => 'Captain', 'team_id' => 'n1', 'count_mode' => 'per_team', 'count_value' => 1]],
            'objectives' => [['key' => 'o1', 'type' => 'capture_flag', 'params' => ['flags_per_team' => 1, 'captures_to_win' => 3]]],
            'restrictions' => [['key' => 'x1', 'kind' => 'class', 'class_id' => $classId, 'rule' => 'banned']],
            'props'      => [['key' => 'p1', 'kind' => 'flag', 'label' => 'Flag', 'anchored' => 1, 'quantity' => 2]],
            'variants'   => [['key' => 'v1', 'title' => 'Hoarder', 'description_md' => 'Collect *tokens* too.']],
            'credits'    => [['key' => 'c1', 'role' => 'original_author', 'person_name' => 'Amtgard standard']],
            'objects'    => [['key' => 'b1', 'name' => 'Crate', 'quantity' => 1, 'heavy' => 1]],
            'zones'      => [['key' => 'z1', 'kind' => 'base', 'name' => 'Red base', 'team_id' => 'n1']],
            'staff'      => [['key' => 's1', 'role' => 'head_reeve', 'quantity' => 1]],
        ];
    }

    // ----------------------------------------------------------------- create

    public function testCreateDraftWithTitleOnly(): void
    {
        $r = $this->make(['core' => ['title' => 'BGLTEST Draft']]);
        $this->assertSame(1, $r['Rev']);
        $row = $this->gameRow($r['Id']);
        $this->assertSame('private', $row['visibility']);
        $this->assertSame('active', $row['status']);
        $this->assertSame('1', (string) $row['rev']);
        $this->assertSame((string) $this->owner, (string) $row['owner_mundane_id']);
        $credits = $this->pdo->query('SELECT role, mundane_id, person_name FROM ork_battlegame_credit WHERE battlegame_id = ' . $r['Id'])->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $credits);
        $this->assertSame('original_author', $credits[0]['role']);
        $this->assertSame((string) $this->owner, (string) $credits[0]['mundane_id']);
        $this->assertSame('BGLTEST owner', $credits[0]['person_name']);
        $this->assertSame('1', (string) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_activity WHERE subject_type = 'game' AND subject_id = {$r['Id']} AND action = 'create'"));
    }

    public function testCreateRefusedWithoutTitle(): void
    {
        $r = $this->bg()->create($this->owner, ['core' => ['title' => '  ']]);
        $this->assertSame(1, $r['Status']);
        $this->assertArrayHasKey('core.title', $r['Errors']);
        $this->assertSame('0', (string) $this->scalar("SELECT COUNT(*) FROM ork_battlegame WHERE owner_mundane_id = {$this->owner}"));
    }

    public function testCreateSignedOutRefused(): void
    {
        $this->assertSame(3, $this->bg()->create(0, ['core' => ['title' => 'x']])['Status']);
        $this->assertSame(3, $this->bg()->create(999999999, ['core' => ['title' => 'x']])['Status']);
    }

    public function testCreateEveryListAndGetRoundTrip(): void
    {
        $class = $this->classRow('Archer');
        $r = $this->make($this->fullDoc($class));
        $this->assertSame(['n1', 'n2'], array_keys($r['Ids']['teams']));
        $g = $this->bg()->get($r['Id'], $this->owner);
        $this->assertSame(0, $g['Status']);
        $game = $g['Game'];
        $teamRed  = $r['Ids']['teams']['n1'];
        $teamBlue = $r['Ids']['teams']['n2'];

        $this->assertSame('BGLTEST Full', $game['core']['title']);
        $this->assertSame(['Red', 'Blue'], array_column($game['teams'], 'name'));
        $this->assertSame([$teamRed, $teamBlue], array_column($game['teams'], 'id'));
        $this->assertSame($teamRed, $game['roles'][0]['team_id']);
        $this->assertSame($teamRed, $game['zones'][0]['team_id']);
        $this->assertSame(['flags_per_team' => 1, 'captures_to_win' => 3, 'own_flag_home' => true, 'carrier_rule' => ''], $game['objectives'][0]['params']);
        $this->assertSame($class, $game['restrictions'][0]['class_id']);
        $this->assertSame(1, $game['props'][0]['anchored']);
        $this->assertSame('Hoarder', $game['variants'][0]['title']);
        $this->assertSame(1, $game['objects'][0]['heavy']);
        $this->assertNull($game['objects'][0]['indestructible']);
        $this->assertSame('head_reeve', $game['staff'][0]['role']);
        $this->assertSame([['mode' => 'ditch', 'fit' => 'designed', 'rule_note' => '', 'respawn_seconds' => null], ['mode' => 'militia', 'fit' => 'works', 'rule_note' => '', 'respawn_seconds' => null]], $game['modes']);
        $this->assertEqualsCanonicalizing(['casual', 'competitive'], $game['purposes']);
        $this->assertSame(['classic', 'flag'], $game['tags']);
        $this->assertSame(['min' => 8, 'max' => 20], $game['totals']);
        $this->assertSame('1', (string) $this->gameRow($r['Id'])['anchored_props']);
        $this->assertStringContainsString('capture the flag (3 to win)', $game['summary_line']);
        $this->assertStringContainsString('<strong>Bold</strong>', $game['html']['rules']);
        $this->assertStringNotContainsString('<script', $game['html']['rules']);
        $this->assertStringContainsString('<em>tokens</em>', $game['html']['variants'][$game['variants'][0]['id']]);
        $this->assertTrue($game['can_edit']);
        $this->assertSame('BGLTEST owner', $game['owner']['persona']);
        $this->assertSame(1, $game['rev']);
        $this->assertStringContainsString('**Bold**', (string) $game['core']['rules_md']);
    }

    public function testMarkdownSourceHiddenFromNonEditors(): void
    {
        $r = $this->make($this->fullDoc($this->classRow('Archer')));
        $this->pdo->exec("UPDATE ork_battlegame SET visibility = 'public' WHERE battlegame_id = {$r['Id']}");
        $game = $this->bg()->get($r['Id'], $this->other)['Game'];
        $this->assertFalse($game['can_edit']);
        $this->assertArrayNotHasKey('rules_md', $game['core']);
        $this->assertArrayNotHasKey('description_md', $game['variants'][0]);
        $this->assertStringContainsString('<strong>Bold</strong>', $game['html']['rules']);
    }

    public function testCoreFieldsAndChildFieldsAreRealColumns(): void
    {
        $cols = function (string $table): array {
            return $this->pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . DB_PREFIX . $table . "'")->fetchAll(PDO::FETCH_COLUMN);
        };
        $this->assertSame([], array_values(array_diff(array_keys(BattleGameCatalog::CORE_FIELDS), $cols('battlegame'))));
        foreach (BattleGameCatalog::CHILD_LISTS as $list => $def) {
            $have = $cols($def['table']);
            $this->assertSame([], array_values(array_diff(array_keys($def['fields']), $have)), $list);
            $this->assertContains($def['id'], $have, $list);
            $this->assertContains('sort', $have, $list);
        }
        foreach (['modes' => 'battlegame_mode'] as $list => $table) {
            $this->assertSame([], array_values(array_diff(array_keys(BattleGameCatalog::SET_LISTS[$list]['fields']), $cols($table))));
        }
    }

    public function testUnicodeSurvivesTheRoundTrip(): void
    {
        $title = "BGLTEST Ré-Äpfel 戦い ⚔️ ' \" \\ ? :name";
        $r = $this->make(['core' => ['title' => $title, 'rules_md' => "line \\ back\nslash ' quote"]]);
        $game = $this->bg()->get($r['Id'], $this->owner)['Game'];
        $this->assertSame($title, $game['core']['title']);
        $this->assertSame("line \\ back\nslash ' quote", $game['core']['rules_md']);
    }

    // ----------------------------------------------------------------- update

    public function testUpdateKeepsIdsAndDeletesMissingRows(): void
    {
        $r = $this->make([
            'core' => ['title' => 'BGLTEST Upd'],
            'teams' => [['key' => 'a', 'name' => 'One'], ['key' => 'b', 'name' => 'Two']],
            'roles' => [['key' => 'r', 'name' => 'Lead', 'team_id' => 'b']],
        ]);
        [$t1, $t2] = [$r['Ids']['teams']['a'], $r['Ids']['teams']['b']];
        $game = $this->bg()->get($r['Id'], $this->owner)['Game'];
        $doc = $this->docOf($game);

        // Drop team 2 while a role still points at it: refused, nothing changes.
        $bad = $doc;
        $bad['teams'] = [$doc['teams'][0]];
        $res = $this->bg()->update($r['Id'], $this->owner, $bad, 1);
        $this->assertSame(1, $res['Status']);
        $this->assertArrayHasKey('roles.0.team_id', $res['Errors']);
        $this->assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_team WHERE battlegame_id = {$r['Id']}"));
        $this->assertSame('1', (string) $this->gameRow($r['Id'])['rev']);

        $doc['teams'] = [['id' => $t1, 'name' => 'One renamed'], ['key' => 'n3', 'name' => 'Three']];
        $doc['roles'][0]['team_id'] = 'n3';
        $doc['core']['title'] = 'BGLTEST Upd 2';
        $res = $this->bg()->update($r['Id'], $this->owner, $doc, 1);
        $this->assertSame(0, $res['Status'], json_encode($res));
        $this->assertSame(2, $res['Rev']);
        $this->assertSame(0, $res['LayoutRefsCleared']);
        $this->assertArrayHasKey('n3', $res['Ids']['teams']);
        $after = $this->bg()->get($r['Id'], $this->owner)['Game'];
        $this->assertSame([$t1, $res['Ids']['teams']['n3']], array_column($after['teams'], 'id'));
        $this->assertSame(['One renamed', 'Three'], array_column($after['teams'], 'name'));
        $this->assertSame($res['Ids']['teams']['n3'], $after['roles'][0]['team_id']);
        $this->assertSame('BGLTEST Upd 2', $after['core']['title']);
        $this->assertSame(2, $after['rev']);
        $this->assertSame('0', (string) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_team WHERE team_id = $t2"));
        $this->assertSame('0', (string) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_activity WHERE subject_id = {$r['Id']} AND action <> 'create'"));
    }

    public function testUpdateKeepsRowOrderAsSort(): void
    {
        $r = $this->make(['core' => ['title' => 'BGLTEST Sort'], 'teams' => [['key' => 'a', 'name' => 'A'], ['key' => 'b', 'name' => 'B'], ['key' => 'c', 'name' => 'C']]]);
        $doc = $this->docOf($this->bg()->get($r['Id'], $this->owner)['Game']);
        $doc['teams'] = [$doc['teams'][2], $doc['teams'][0], $doc['teams'][1]];
        $this->assertSame(0, $this->bg()->update($r['Id'], $this->owner, $doc, 1)['Status']);
        $this->assertSame(['C', 'A', 'B'], array_column($this->bg()->get($r['Id'], $this->owner)['Game']['teams'], 'name'));
    }

    public function testUpdateRejectsForeignChildId(): void
    {
        $a = $this->make(['core' => ['title' => 'BGLTEST A'], 'teams' => [['key' => 'a', 'name' => 'Mine']]]);
        $b = $this->make(['core' => ['title' => 'BGLTEST B'], 'teams' => [['key' => 'a', 'name' => 'Theirs']]]);
        $foreign = $b['Ids']['teams']['a'];
        $doc = ['core' => ['title' => 'BGLTEST A changed'], 'teams' => [['id' => $foreign, 'name' => 'Hijacked']]];
        $res = $this->bg()->update($a['Id'], $this->owner, $doc, 1);
        $this->assertSame(1, $res['Status']);
        $this->assertArrayHasKey('teams.0', $res['Errors']);
        $this->assertSame('Theirs', $this->scalar("SELECT name FROM ork_battlegame_team WHERE team_id = $foreign"));
        $this->assertSame('BGLTEST A', $this->gameRow($a['Id'])['title']);
        $this->assertSame('1', (string) $this->gameRow($a['Id'])['rev']);
    }

    public function testUpdateStale(): void
    {
        $r = $this->make(['core' => ['title' => 'BGLTEST Stale']]);
        $first = $this->bg()->update($r['Id'], $this->owner, ['core' => ['title' => 'BGLTEST First']], 1);
        $this->assertSame(0, $first['Status']);
        $second = $this->bg()->update($r['Id'], $this->owner, ['core' => ['title' => 'BGLTEST Second']], 1);
        $this->assertSame(1, $second['Status']);
        $this->assertTrue($second['Stale']);
        $this->assertStringContainsString('changed somewhere else', $second['Error']);
        $row = $this->gameRow($r['Id']);
        $this->assertSame('BGLTEST First', $row['title']);
        $this->assertSame('2', (string) $row['rev']);
        // The row lock was released.
        $this->assertSame(0, $this->bg()->update($r['Id'], $this->owner, ['core' => ['title' => 'BGLTEST Third']], 2)['Status']);
    }

    public function testUpdateRollsBackOnFailure(): void
    {
        $r = $this->make(['core' => ['title' => 'BGLTEST Roll'], 'teams' => [['key' => 'a', 'name' => 'Before']]]);
        $doc = $this->docOf($this->bg()->get($r['Id'], $this->owner)['Game']);
        $doc['core']['title'] = 'BGLTEST Rolled';
        $doc['teams'][0]['name'] = 'After';
        $doc['zones'] = [['key' => 'z', 'kind' => 'base', 'name' => 'Boom']];
        $this->pdo->exec('RENAME TABLE ork_battlegame_zone TO ork_battlegame_zone_x');
        try {
            $res = @$this->bg()->update($r['Id'], $this->owner, $doc, 1);
        } finally {
            $this->pdo->exec('RENAME TABLE ork_battlegame_zone_x TO ork_battlegame_zone');
        }
        $this->assertSame(1, $res['Status']);
        $this->assertSame('Could not save the game.', $res['Error']);
        $this->assertSame('BGLTEST Roll', $this->gameRow($r['Id'])['title']);
        $this->assertSame('1', (string) $this->gameRow($r['Id'])['rev']);
        $this->assertSame('Before', $this->scalar("SELECT name FROM ork_battlegame_team WHERE battlegame_id = {$r['Id']}"));
        $this->assertSame(0, $this->bg()->update($r['Id'], $this->owner, ['core' => ['title' => 'BGLTEST Recovered']], 1)['Status']);
    }

    public function testSeamAbortsTheSave(): void
    {
        $r = $this->make(['core' => ['title' => 'BGLTEST Seam']]);
        $bg = new class () extends BattleGame {
            public function layoutRefsCleared(int $gameId, array $gone): int
            {
                return -1;
            }
        };
        $res = $bg->update($r['Id'], $this->owner, ['core' => ['title' => 'BGLTEST Seam 2']], 1);
        $this->assertSame(1, $res['Status']);
        $this->assertSame('BGLTEST Seam', $this->gameRow($r['Id'])['title']);
    }

    public function testOthersCannotEdit(): void
    {
        $r = $this->make(['core' => ['title' => 'BGLTEST Private']]);
        $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $this->bg()->update($r['Id'], $this->other, ['core' => ['title' => 'x']], 1));
        $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $this->bg()->delete($r['Id'], $this->other));
        $this->assertSame('BGLTEST Private', $this->gameRow($r['Id'])['title']);
        $this->assertSame('active', $this->gameRow($r['Id'])['status']);
    }

    public function testViewableNonOwnerGetsNotAuthorized(): void
    {
        $r = $this->make(['core' => ['title' => 'BGLTEST Shared']]);
        $this->pdo->exec("UPDATE ork_battlegame SET visibility = 'public' WHERE battlegame_id = {$r['Id']}");
        $this->assertSame(3, $this->bg()->update($r['Id'], $this->other, ['core' => ['title' => 'x']], 1)['Status']);
        $this->assertSame(3, $this->bg()->delete($r['Id'], $this->other)['Status']);
    }

    public function testReadOnlyOwner(): void
    {
        $sus = $this->player('sus', $this->parkA, $this->kingdomK, ['suspended' => 1]);
        $this->assertSame(3, $this->bg()->create($sus, ['core' => ['title' => 'BGLTEST x']])['Status']);
        $box = $this->player('box', $this->parkA, $this->kingdomK, ['penalty_box' => 1]);
        $this->assertSame(3, $this->bg()->create($box, ['core' => ['title' => 'BGLTEST x']])['Status']);
        $id = $this->game($sus);
        $this->assertSame(3, $this->bg()->update($id, $sus, ['core' => ['title' => 'BGLTEST y']], 1)['Status']);
        $this->assertSame(3, $this->bg()->delete($id, $sus)['Status']);
        // Reading is still allowed.
        $this->assertSame(0, $this->bg()->get($id, $sus)['Status']);
    }

    // ----------------------------------------------------------------- limits

    public function testDailyLimit(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->game($this->owner);
        }
        $r = $this->bg()->create($this->owner, ['core' => ['title' => 'BGLTEST one too many']]);
        $this->assertSame(1, $r['Status']);
        $this->assertSame("You've added 30 battle games today. Try again tomorrow.", $r['Error']);
        // Games created more than a day ago do not count against the day.
        $this->pdo->exec("UPDATE ork_battlegame SET created_at = '" . date('Y-m-d H:i:s', time() - 90000) . "' WHERE owner_mundane_id = {$this->owner}");
        $this->assertSame(0, $this->bg()->create($this->owner, ['core' => ['title' => 'BGLTEST allowed']])['Status']);
    }

    public function testActiveLimit(): void
    {
        $old = date('Y-m-d H:i:s', time() - 90000);
        $this->pdo->exec(
            "INSERT INTO ork_battlegame (owner_mundane_id, title, created_at, updated_at)
             SELECT {$this->owner}, CONCAT('BGLTEST bulk ', seq), '$old', '$old' FROM seq_1_to_300"
        );
        $r = $this->bg()->create($this->owner, ['core' => ['title' => 'BGLTEST one too many']]);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('You have reached the limit of 300 battle games. Delete one to add another.', $r['Error']);
        // A deleted game frees a slot.
        $this->pdo->exec("UPDATE ork_battlegame SET status = 'deleted' WHERE owner_mundane_id = {$this->owner} LIMIT 1");
        $this->assertSame(0, $this->bg()->create($this->owner, ['core' => ['title' => 'BGLTEST fits now']])['Status']);
    }

    // ------------------------------------------------------------ delete, get

    public function testDeleteSoft(): void
    {
        $r = $this->make(['core' => ['title' => 'BGLTEST Del']]);
        $this->assertSame(0, $this->bg()->delete($r['Id'], $this->owner)['Status']);
        $this->assertSame('deleted', $this->gameRow($r['Id'])['status']);
        $this->assertSame(['Status' => 1, 'Error' => 'Battle game not found.'], $this->bg()->get($r['Id'], $this->owner));
        $this->assertSame(1, $this->bg()->delete($r['Id'], $this->owner)['Status']);
        $this->assertSame('1', (string) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_activity WHERE subject_id = {$r['Id']} AND action = 'delete'"));
        $this->assertSame(1, $this->bg()->update($r['Id'], $this->owner, ['core' => ['title' => 'x']], 1)['Status']);
    }

    public function testGetHiddenAndMissingIdentical(): void
    {
        $r = $this->make(['core' => ['title' => 'BGLTEST Hidden']]);
        $hidden  = $this->bg()->get($r['Id'], $this->other);
        $missing = $this->bg()->get(999999999, $this->other);
        $this->assertSame($missing, $hidden);
        $this->assertSame(json_encode($missing), json_encode($hidden));
        $this->assertSame($missing, $this->bg()->get($r['Id'], 0));
    }

    // -------------------------------------------------------------- references

    public function testCheckReferences(): void
    {
        $inactive = $this->classRow('Retired', 0);
        $r = $this->bg()->create($this->owner, ['core' => ['title' => 'BGLTEST Refs'],
            'restrictions' => [['key' => 'a', 'kind' => 'class', 'class_id' => $inactive, 'rule' => 'banned']],
            'credits' => [['key' => 'c', 'role' => 'adapter', 'person_name' => 'X', 'park_id' => 999999999, 'kingdom_id' => $this->kingdomK, 'mundane_id' => 999999998]],
        ]);
        $this->assertSame(1, $r['Status']);
        $this->assertArrayHasKey('restrictions.0.class_id', $r['Errors']);
        $this->assertArrayHasKey('credits.0.park_id', $r['Errors']);
        $this->assertArrayHasKey('credits.0.mundane_id', $r['Errors']);
        $this->assertArrayNotHasKey('credits.0.kingdom_id', $r['Errors']);
        $this->assertSame('0', (string) $this->scalar("SELECT COUNT(*) FROM ork_battlegame WHERE owner_mundane_id = {$this->owner}"));
    }

    // ------------------------------------------------------- research fixtures

    public function testResearchExamplesSave(): void
    {
        $examples = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/battlegames/research-examples.json'), true);
        $byName = array_column($examples, null, 'name');
        foreach (['Castle Defense', 'Jugging', 'Phoenix Ball'] as $name) {
            $r = $this->make($byName[$name]['doc']);
            $row = $this->gameRow($r['Id']);
            $this->assertSame($byName[$name]['totals'][0], $row['total_min'] === null ? null : (int) $row['total_min'], $name);
            $this->assertSame($byName[$name]['totals'][1], $row['total_max'] === null ? null : (int) $row['total_max'], $name);
            $game = $this->bg()->get($r['Id'], $this->owner)['Game'];
            $this->assertSame($byName[$name]['line'], $game['summary_line'], $name);
        }
    }

    public function testEveryResearchExampleSaves(): void
    {
        foreach (json_decode((string) file_get_contents(__DIR__ . '/../fixtures/battlegames/research-examples.json'), true) as $ex) {
            $this->pdo->exec("UPDATE ork_battlegame SET created_at = '2020-01-01 00:00:00' WHERE owner_mundane_id = {$this->owner}");
            $r = $this->bg()->create($this->owner, $ex['doc']);
            $this->assertSame(0, $r['Status'], $ex['name'] . ' ' . json_encode($r));
            $this->trackGame($r['Id']);
        }
    }

    // ------------------------------------------------------------------ lists

    public function testListMine(): void
    {
        $a = $this->make(['core' => ['title' => 'BGLTEST List A', 'summary' => 'First', 'players_min' => 6]]);
        $b = $this->make(['core' => ['title' => 'BGLTEST List B']]);
        $this->pdo->exec("UPDATE ork_battlegame SET updated_at = '2020-01-01 00:00:00' WHERE battlegame_id = {$a['Id']}");
        $this->bg()->delete($b['Id'], $this->owner);
        $this->game($this->other);
        $res = $this->bg()->listMine($this->owner);
        $this->assertSame(0, $res['Status']);
        $this->assertSame(1, $res['Total']);
        $this->assertCount(1, $res['Rows']);
        $card = $res['Rows'][0];
        $keys = ['id', 'title', 'summary', 'summary_line', 'total_min', 'total_max', 'team_structure', 'is_modifier', 'modes', 'purposes', 'tags',
            'duration_min', 'complexity', 'intensity', 'visibility', 'owner', 'updated_at', 'copy_count', 'save_count', 'layout_count', 'is_mine', 'can_manage', 'saved', 'url'];
        $this->assertSame($keys, array_keys($card));
        $this->assertSame($a['Id'], $card['id']);
        $this->assertSame('6 or more players', $card['summary_line']);
        $this->assertTrue($card['is_mine']);
        $this->assertSame(['id' => $this->owner, 'persona' => 'BGLTEST owner', 'type' => 'player', 'label' => 'BGLTEST owner'], $card['owner']);
        $this->assertSame('index.php?Route=BattleGame/game/' . $a['Id'], $card['url']);
        $this->assertSame(3, $this->bg()->listMine(0)['Status']);
    }

    public function testListMinePagesAndOrders(): void
    {
        $ids = [];
        for ($i = 1; $i <= 3; $i++) {
            $ids[] = $this->game($this->owner, [], ['updated_at' => '2026-01-0' . $i . ' 10:00:00']);
        }
        $p1 = $this->bg()->listMine($this->owner, 0, 2);
        $this->assertSame(3, $p1['Total']);
        $this->assertSame([$ids[2], $ids[1]], array_column($p1['Rows'], 'id'));
        $this->assertSame([$ids[0]], array_column($this->bg()->listMine($this->owner, 2, 2)['Rows'], 'id'));
    }

    public function testActiveClasses(): void
    {
        $active = $this->classRow('Zed');
        $inactive = $this->classRow('Off', 0);
        $ids = array_column($this->bg()->activeClasses(), 'id');
        $this->assertContains($active, $ids);
        $this->assertNotContains($inactive, $ids);
    }

    public function testLegacyRowsStillBelongToTheirAuthor(): void
    {
        // A row written by pre-phase-11 code: owner_id 0 (D90). The author still owns, lists and is limited by it.
        $id = $this->legacyGame($this->owner, ['title' => 'BGLTEST legacy mine']);
        $this->assertSame(0, (int) $this->gameRow($id)['owner_id']);
        $this->assertSame(0, $this->bg()->get($id, $this->owner)['Status']);
        $this->assertTrue($this->bg()->get($id, $this->owner)['Game']['can_edit']);
        $this->assertSame(1, $this->bg()->get($id, $this->other)['Status']);
        $res = $this->bg()->listMine($this->owner);
        $this->assertContains($id, array_column($res['Rows'], 'id'));
        $this->assertSame(0, $this->bg()->update($id, $this->owner, ['core' => ['title' => 'BGLTEST legacy edited']], 1)['Status']);
        $this->assertSame($this->owner, (int) $this->gameRow($id)['updated_by']);
        $this->assertSame(1, $this->bg()->update($id, $this->other, ['core' => ['title' => 'x']], 2)['Status']);
    }
}
