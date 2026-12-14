<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Phase 3, Task 1: copy with lineage, id remapping, the credit line (README 5.12 copyLayouts seam). */
final class BattleGameCopyTest extends TestCase
{
    use BattleGameFixture;

    /** @var array<string, int> */
    private array $o;
    private int $classId;

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
        $this->o       = $this->shareOrg();
        $this->classId = $this->classRow('CopyBard');
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFixture();
    }

    private function bg(): BattleGame
    {
        return new BattleGame();
    }

    /** A park-shared source game made through the domain, with every child list and team references. */
    private function source(string $visibility = 'park'): int
    {
        $doc = [
            'core' => [
                'title' => 'BGLTEST Source', 'summary' => 'Capture the flag.', 'team_structure' => 'two_team', 'players_min' => 6,
                'lives_mode' => 'single', 'respawn_trigger' => 'none', 'rules_md' => 'Rules **here**', 'origin_text' => 'Old camp game',
            ],
            'modes'        => [['mode' => 'ditch', 'fit' => 'designed'], ['mode' => 'militia']],
            'purposes'     => ['casual'],
            'tags'         => ['flag', 'classic'],
            'teams'        => [['key' => 'n1', 'name' => 'Red', 'color' => 'red'], ['key' => 'n2', 'name' => 'Blue', 'color' => 'blue']],
            'roles'        => [['key' => 'r1', 'name' => 'Captain', 'team_id' => 'n1', 'count_mode' => 'per_team', 'count_value' => 1]],
            'objectives'   => [['key' => 'o1', 'type' => 'capture_flag', 'team_id' => 'n2', 'params' => ['flags_per_team' => 1, 'captures_to_win' => 3]]],
            'restrictions' => [['key' => 'x1', 'kind' => 'class', 'class_id' => $this->classId, 'rule' => 'banned', 'team_id' => 'n1']],
            'props'        => [['key' => 'p1', 'kind' => 'flag', 'label' => 'Flag', 'anchored' => 1, 'quantity' => 2]],
            'variants'     => [['key' => 'v1', 'title' => 'Hoarder', 'description_md' => 'Collect *tokens* too.']],
            'credits'      => [['key' => 'c1', 'role' => 'original_author', 'person_name' => 'Dex Alden']],
            'objects'      => [['key' => 'b1', 'name' => 'Crate', 'quantity' => 1]],
            'zones'        => [['key' => 'z1', 'kind' => 'base', 'name' => 'Red base', 'team_id' => 'n1']],
            'staff'        => [['key' => 's1', 'role' => 'head_reeve', 'quantity' => 1]],
        ];
        $r = $this->bg()->create($this->o['owner'], $doc);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $id = $r['Id'];
        $this->trackGame($id);
        if ($visibility === 'park') {
            $this->pdo->exec("UPDATE ork_battlegame SET visibility = 'park', scope_park_id = {$this->o['A']}, scope_kingdom_id = {$this->o['K']} WHERE battlegame_id = $id");
        } elseif ($visibility === 'public') {
            $this->pdo->exec("UPDATE ork_battlegame SET visibility = 'public' WHERE battlegame_id = $id");
        } elseif ($visibility === 'kingdom') {
            $this->pdo->exec("UPDATE ork_battlegame SET visibility = 'kingdom', scope_park_id = 0, scope_kingdom_id = {$this->o['K']} WHERE battlegame_id = $id");
        }
        return $id;
    }

    private function copyOf(int $id, string $who = 'aMate', ?string $slug = null): array
    {
        $r = $this->bg()->copy($id, $this->o[$who], $slug);
        if (($r['Status'] ?? 1) === 0) {
            $this->trackGame($r['Id']);
        }
        return $r;
    }

    /** @return list<array<string, mixed>> rows of a child table, ids and parent column removed, in sort order */
    private function rows(string $table, string $idCol, int $gameId): array
    {
        $out = [];
        foreach ($this->pdo->query("SELECT * FROM ork_$table WHERE battlegame_id = $gameId ORDER BY sort, $idCol")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            unset($r[$idCol], $r['battlegame_id']);
            $out[] = $r;
        }
        return $out;
    }

    public function testParkMateCopiesIntoAPrivateGameOfTheirOwn(): void
    {
        $id = $this->source();
        $this->pdo->exec("UPDATE ork_battlegame SET share_slug = 'abcdefghij012345', published_at = '2020-01-01 00:00:00', save_count = 4, layout_count = 1 WHERE battlegame_id = $id");
        $r = $this->copyOf($id);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $new = $this->gameRow($r['Id']);
        $src = $this->gameRow($id);
        $this->assertSame((string) $this->o['aMate'], (string) $new['owner_mundane_id']);
        $this->assertSame('private', $new['visibility']);
        $this->assertSame([0, 0], [(int) $new['scope_park_id'], (int) $new['scope_kingdom_id']]);
        $this->assertNull($new['share_slug']);
        $this->assertSame((string) $id, (string) $new['parent_id']);
        $this->assertSame((string) $id, (string) $new['root_id']);
        $this->assertSame('1', (string) $new['rev']);
        $this->assertSame('active', $new['status']);
        $this->assertNull($new['published_at']);
        $this->assertNull($new['hold_by']);
        $this->assertSame(['0', '0', '0'], [(string) $new['copy_count'], (string) $new['save_count'], (string) $new['layout_count']]);
        $this->assertSame($src['title'], $new['title'], 'the title is kept');
        foreach (array_keys(BattleGameCatalog::CORE_FIELDS) as $col) {
            $this->assertSame($src[$col], $new[$col], "core column $col is copied");
        }
        foreach (['total_min', 'total_max', 'anchored_props'] as $col) {
            $this->assertSame($src[$col], $new[$col], $col);
        }
        $this->assertSame('1', (string) $this->gameRow($id)['copy_count']);
        $act = $this->pdo->query("SELECT action, detail, mundane_id FROM ork_battlegame_activity WHERE subject_type = 'game' AND subject_id = {$r['Id']}")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([['action' => 'copy', 'detail' => "from #$id", 'mundane_id' => $this->o['aMate']]], $act);
    }

    public function testEveryChildListIsCopiedAndTeamReferencesPointAtTheCopy(): void
    {
        $id = $this->source();
        $r  = $this->copyOf($id);
        $new = $r['Id'];
        $lists = [
            'battlegame_team' => 'team_id', 'battlegame_role' => 'role_id', 'battlegame_objective' => 'objective_id',
            'battlegame_restriction' => 'restriction_id', 'battlegame_prop' => 'prop_id', 'battlegame_variant' => 'variant_id',
            'battlegame_credit' => 'credit_id', 'battlegame_object' => 'object_id', 'battlegame_zone' => 'zone_id', 'battlegame_staff' => 'staff_id',
        ];
        foreach ($lists as $table => $idCol) {
            $a = $this->rows($table, $idCol, $id);
            $b = $this->rows($table, $idCol, $new);
            $this->assertNotEmpty($a, $table);
            $this->assertSame(count($a), count($b), $table . ' row count');
            foreach ($a as $i => $row) {
                unset($row['team_id'], $b[$i]['team_id']);
                $x = $row;
                $y = $b[$i];
                $this->assertSame($x, $y, $table . ' row ' . $i);
            }
        }
        $srcTeams = array_map('intval', $this->pdo->query("SELECT team_id FROM ork_battlegame_team WHERE battlegame_id = $id")->fetchAll(PDO::FETCH_COLUMN));
        $newTeams = array_map('intval', $this->pdo->query("SELECT team_id FROM ork_battlegame_team WHERE battlegame_id = $new ORDER BY sort")->fetchAll(PDO::FETCH_COLUMN));
        $this->assertCount(2, $newTeams);
        $this->assertSame([], array_intersect($srcTeams, $newTeams));
        foreach (['battlegame_role', 'battlegame_objective', 'battlegame_restriction', 'battlegame_zone'] as $t) {
            $refs = $this->pdo->query("SELECT team_id FROM ork_$t WHERE battlegame_id = $new")->fetchAll(PDO::FETCH_COLUMN);
            $this->assertNotEmpty($refs);
            foreach ($refs as $ref) {
                $this->assertContains((int) $ref, $newTeams, "$t.team_id points at the copy's own team");
            }
        }
        // The Red team is first in both games: the role, restriction and zone still sit on Red, the objective on Blue.
        $name = fn(int $teamId): string => (string) $this->scalar("SELECT name FROM ork_battlegame_team WHERE team_id = $teamId");
        $this->assertSame('Red', $name((int) $this->scalar("SELECT team_id FROM ork_battlegame_role WHERE battlegame_id = $new")));
        $this->assertSame('Blue', $name((int) $this->scalar("SELECT team_id FROM ork_battlegame_objective WHERE battlegame_id = $new")));
        $this->assertSame('Red', $name((int) $this->scalar("SELECT team_id FROM ork_battlegame_zone WHERE battlegame_id = $new")));

        foreach (['battlegame_mode' => 'mode', 'battlegame_purpose' => 'purpose', 'battlegame_tag' => 'tag'] as $t => $col) {
            $a = $this->pdo->query("SELECT $col FROM ork_$t WHERE battlegame_id = $id ORDER BY $col")->fetchAll(PDO::FETCH_COLUMN);
            $b = $this->pdo->query("SELECT $col FROM ork_$t WHERE battlegame_id = $new ORDER BY $col")->fetchAll(PDO::FETCH_COLUMN);
            $this->assertSame($a, $b, $t);
        }
        $this->assertSame(
            $this->scalar("SELECT GROUP_CONCAT(fit ORDER BY mode) FROM ork_battlegame_mode WHERE battlegame_id = $id"),
            $this->scalar("SELECT GROUP_CONCAT(fit ORDER BY mode) FROM ork_battlegame_mode WHERE battlegame_id = $new")
        );
        $this->assertSame('Dex Alden', $this->scalar("SELECT person_name FROM ork_battlegame_credit WHERE battlegame_id = $new"), 'the original author stays credited');
    }

    public function testCopyOfACopyKeepsTheRootAndCountsOnTheRootOnly(): void
    {
        $id  = $this->source();
        $one = $this->copyOf($id)['Id'];
        $this->pdo->exec("UPDATE ork_battlegame SET visibility = 'public' WHERE battlegame_id = $one");
        $two = $this->copyOf($one, 'kMate');
        $this->assertSame(0, $two['Status'], json_encode($two));
        $row = $this->gameRow($two['Id']);
        $this->assertSame([(string) $one, (string) $id], [(string) $row['parent_id'], (string) $row['root_id']]);
        $this->assertSame('2', (string) $this->gameRow($id)['copy_count']);
        $this->assertSame('0', (string) $this->gameRow($one)['copy_count']);
    }

    public function testHiddenGamesAreNotFoundAndASlugCountsOnlyWhenItIsTheRows(): void
    {
        $id = $this->source('private');
        foreach (['aMate', 'outsider'] as $who) {
            $r = $this->copyOf($id, $who);
            $this->assertSame([1, 'Battle game not found.'], [$r['Status'], $r['Error']], $who);
        }
        $slug = $this->bg()->setShareLink($id, $this->o['owner'], 'on');
        $this->assertSame(0, $slug['Status'], json_encode($slug));
        $wrong = $this->copyOf($id, 'outsider', 'zzzzzzzzzzzzzzzz');
        $this->assertSame([1, 'Battle game not found.'], [$wrong['Status'], $wrong['Error']]);
        $ok = $this->copyOf($id, 'outsider', $slug['Slug']);
        $this->assertSame(0, $ok['Status'], json_encode($ok));
        $this->assertSame('private', $this->gameRow($ok['Id'])['visibility']);
        $this->assertNull($this->gameRow($ok['Id'])['share_slug'], 'a copy never inherits the link');
    }

    public function testDeletedOrRemovedSourcesAreNotCopyableEvenByAnAdmin(): void
    {
        $id = $this->source('public');
        $this->pdo->exec("UPDATE ork_battlegame SET status = 'removed' WHERE battlegame_id = $id");
        $r = $this->copyOf($id, 'admin');
        $this->assertSame([1, 'Battle game not found.'], [$r['Status'], $r['Error']]);
        $this->pdo->exec("UPDATE ork_battlegame SET status = 'deleted' WHERE battlegame_id = $id");
        $r = $this->copyOf($id, 'owner');
        $this->assertSame([1, 'Battle game not found.'], [$r['Status'], $r['Error']]);
    }

    public function testSuspendedAndSignedOutCannotCopyAndMissingIsNotFound(): void
    {
        $id = $this->source('public');
        $sus = $this->player('suspended', $this->o['A'], $this->o['K'], ['suspended' => 1]);
        $r = $this->bg()->copy($id, $sus);
        $this->assertSame([3, "Your account can't copy battle games right now."], [$r['Status'], $r['Error']]);
        $this->assertSame(3, $this->bg()->copy($id, 0)['Status'], 'signed out is refused (the controller answers 5)');
        $r = $this->bg()->copy(99999999, $this->o['aMate']);
        $this->assertSame([1, 'Battle game not found.'], [$r['Status'], $r['Error']]);
        $this->assertSame('0', (string) $this->scalar("SELECT COUNT(*) FROM ork_battlegame WHERE parent_id = $id"));
    }

    public function testLimitsApplyToCopiesToo(): void
    {
        $id = $this->source('public');
        $lim = BattleGameCatalog::LIMITS['creates_per_day'];
        for ($i = 0; $i < $lim; $i++) {
            $this->game($this->o['aMate']);
        }
        $r = $this->bg()->copy($id, $this->o['aMate']);
        $this->assertSame(1, $r['Status']);
        $this->assertStringContainsString('today', $r['Error']);
        $this->assertSame('0', (string) $this->scalar("SELECT copy_count FROM ork_battlegame WHERE battlegame_id = $id"));
    }

    public function testFailureRollsBackTheWholeCopy(): void
    {
        $id = $this->source();
        $before = (int) $this->scalar('SELECT COUNT(*) FROM ork_battlegame');
        $this->pdo->exec('RENAME TABLE ork_battlegame_zone TO ork_battlegame_zone_x');
        try {
            $r = @$this->bg()->copy($id, $this->o['aMate']);
        } finally {
            $this->pdo->exec('RENAME TABLE ork_battlegame_zone_x TO ork_battlegame_zone');
        }
        $this->assertSame(1, $r['Status']);
        $this->assertSame($before, (int) $this->scalar('SELECT COUNT(*) FROM ork_battlegame'), 'no new game row');
        $this->assertSame('0', (string) $this->gameRow($id)['copy_count']);
        $this->assertSame('0', (string) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_activity WHERE action = 'copy' AND detail = 'from #$id'"));
    }

    public function testCreditLineNamesTheParentOnlyWhileTheViewerMaySeeIt(): void
    {
        $id  = $this->source();
        $new = $this->copyOf($id)['Id'];
        $g   = $this->bg()->get($new, $this->o['aMate'])['Game'];
        $this->assertSame('Copied from “BGLTEST Source” by ' . $this->bg()->persona($this->o['owner']), $g['credit']['text']);
        $this->assertSame($id, $g['credit']['game_id']);
        $this->pdo->exec("UPDATE ork_battlegame SET visibility = 'private' WHERE battlegame_id = $id");
        $g = $this->bg()->get($new, $this->o['aMate'])['Game'];
        $this->assertSame('Copied from another game', $g['credit']['text']);
        $this->assertNull($g['credit']['game_id']);
        $this->assertStringNotContainsString('Source', json_encode($g['credit']));
        $plain = $this->bg()->get($this->source('public'), $this->o['aMate'])['Game'];
        $this->assertNull($plain['credit']);
    }

    public function testGetCarriesCanCopyAndCanSave(): void
    {
        $id = $this->source('public');
        $by = fn(int $uid) => $this->bg()->get($id, $uid)['Game'];
        $g = $by($this->o['aMate']);
        $this->assertSame([true, true, false], [$g['can_copy'], $g['can_save'], $g['saved']]);
        $g = $by($this->o['owner']);
        $this->assertSame([true, false], [$g['can_copy'], $g['can_save']], 'an owner may copy but not save their own game');
        $g = $this->bg()->get($id, 0)['Game'];
        $this->assertSame([false, false], [$g['can_copy'], $g['can_save']]);
        $sus = $this->player('suspended2', $this->o['A'], $this->o['K'], ['suspended' => 1]);
        $g = $by($sus);
        $this->assertSame([false, false], [$g['can_copy'], $g['can_save']]);
    }

    public function testLayoutSeamFailureAbortsTheCopy(): void
    {
        $id = $this->source();
        $stub = new class extends BattleGame {
            public array $seen = [];
            public function copyLayouts(int $fromId, int $toId, array $maps): bool
            {
                $this->seen = [$fromId, $toId, $maps];
                return false;
            }
        };
        $before = (int) $this->scalar('SELECT COUNT(*) FROM ork_battlegame');
        $r = $stub->copy($id, $this->o['aMate']);
        $this->assertSame(1, $r['Status']);
        $this->assertSame($before, (int) $this->scalar('SELECT COUNT(*) FROM ork_battlegame'));
        [$from, $to, $maps] = $stub->seen;
        $this->assertSame($id, $from);
        $this->assertSame(['team', 'objective', 'zone'], array_slice(array_keys($maps), 0, 3));
        $this->assertCount(2, $maps['team']);
        $this->assertCount(1, $maps['objective']);
        $this->assertCount(1, $maps['zone']);
    }
}
