<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Phase 5, Task 4: field storage, versions, sharing, clone, transfer, moderation. */
final class BattleGameFieldTest extends TestCase
{
    use BattleGameFieldFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        $this->o['a2Officer'] = $this->player('a2off', $this->o['XP'], $this->o['X']);
        $this->officer($this->o['a2Officer'], 'park', $this->o['A2']);
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFieldFixture();
    }

    private function f(): BattleGameField
    {
        return new BattleGameField();
    }

    private function notFound(array $r, string $msg = ''): void
    {
        $this->assertSame([1, 'Field not found.'], [$r['Status'], $r['Error']], $msg . ' ' . json_encode($r));
    }

    private function make(int $uid, string $type = 'player', ?int $ownerId = null, string $doc = 'field-valid-rect'): int
    {
        $r = $this->f()->create($uid, $type, $ownerId ?? $uid, $this->fieldMeta(), $this->mapRaw($doc));
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->trackField($r['Id']);
        return $r['Id'];
    }

    // ------------------------------------------------------------------ create and read

    public function testPersonalCreateIsPrivateAndHiddenFromOthers(): void
    {
        $id = $this->make($this->o['owner']);
        $row = $this->fieldRow($id);
        $this->assertSame(['player', (string) $this->o['owner'], 'private', '1', '20', '14', '160', '0'], [$row['owner_type'], $row['owner_id'], $row['visibility'], $row['current_version'], $row['grid_w'], $row['grid_h'], $row['playable_cells'], $row['nogo_cells']]);
        $g = $this->f()->get($id, $this->o['owner']);
        $this->assertSame(0, $g['Status']);
        $this->assertTrue($g['Field']['can_manage']);
        $this->assertSame('private', $g['Field']['visibility']);
        $this->assertSame(160, $g['Field']['summary']['playable_cells']);
        $this->assertSame(4000, $g['Field']['summary']['playable_sqft']);
        $this->assertSame($this->mapDoc()['grid'], $g['Field']['doc']['grid']);
        $this->assertSame([['version' => 1, 'created_at' => $g['Field']['versions'][0]['created_at'], 'change_note' => 'First drawing']], $g['Field']['versions']);
        $missing = $this->f()->get(99999999, $this->o['aMate']);
        $other = $this->f()->get($id, $this->o['aMate']);
        $this->notFound($other, 'another player');
        $this->assertSame($missing, $other, 'a hidden field answers exactly like a missing one');
        $this->assertSame($missing, $this->f()->get($id, 0));
        $this->assertSame($missing, $this->f()->get($id, $this->o['admin']), 'an admin reads no private field');
        $this->assertSame(['create'], $this->pdo->query("SELECT action FROM ork_battlegame_activity WHERE subject_type = 'field' AND subject_id = $id")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testCreateValidatesMetaAndDrawing(): void
    {
        $r = $this->f()->create($this->o['owner'], 'player', $this->o['owner'], ['name' => ''], $this->mapRaw());
        $this->assertSame([1, ['name']], [$r['Status'], array_keys($r['Errors'])]);
        $r = $this->f()->create($this->o['owner'], 'player', $this->o['owner'], array_merge($this->fieldMeta(), ['park_id' => 99999999]), $this->mapRaw());
        $this->assertArrayHasKey('park_id', $r['Errors']);
        $r = $this->f()->create($this->o['owner'], 'player', $this->o['owner'], $this->fieldMeta(), $this->mapRaw('field-err-nogo-overlap'));
        $this->assertSame(1, $r['Status']);
        $this->assertSame(['nogo_overlap nogo[0]'], $r['Errors']);
        $r = $this->f()->create($this->o['owner'], 'player', $this->o['owner'], $this->fieldMeta(), '{');
        $this->assertSame(['bad_json'], $r['Errors']);
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_field WHERE created_by = {$this->o['owner']}"), 'nothing was stored');
    }

    public function testWarningsComeBackWithoutBlocking(): void
    {
        $r = $this->f()->create($this->o['owner'], 'player', $this->o['owner'], $this->fieldMeta(), $this->mapRaw('field-warn-disconnected'));
        $this->assertSame(0, $r['Status']);
        $this->trackField($r['Id']);
        $this->assertSame(['playable_disconnected playable'], $r['Warnings']);
    }

    public function testSuspendedAndPenaltyBoxedCannotCreateButCanRead(): void
    {
        $sus = $this->player('susp', $this->o['A'], $this->o['K']);
        $id = $this->make($sus);
        $this->pdo->exec("UPDATE ork_mundane SET suspended = 1 WHERE mundane_id = $sus");
        $r = $this->f()->create($sus, 'player', $sus, $this->fieldMeta(), $this->mapRaw());
        $this->assertSame(3, $r['Status']);
        $this->assertSame(0, $this->f()->get($id, $sus)['Status'], 'a read-only player still reads their own field');
        $this->assertFalse($this->f()->get($id, $sus)['Field']['can_manage']);
        $this->assertSame(3, $this->f()->saveDoc($id, $sus, $this->mapRaw(), 1)['Status']);
        $this->assertSame(3, $this->f()->create(0, 'player', 0, $this->fieldMeta(), $this->mapRaw())['Status'], 'signed out');
    }

    public function testFieldLimitPerPlayer(): void
    {
        $p = $this->player('limit', $this->o['A'], $this->o['K']);
        for ($i = 0; $i < 50; $i++) {
            $this->fieldRowInsert($p);
        }
        // The daily cap counts rows made in the last 24 hours; these were "made" long ago so the per-player cap is what answers.
        $this->pdo->exec("UPDATE ork_battlegame_field SET created_at = created_at - INTERVAL 3 DAY WHERE owner_id = $p");
        $r = $this->f()->create($p, 'player', $p, $this->fieldMeta(), $this->mapRaw());
        $this->assertSame(1, $r['Status'], json_encode($r));
        $this->assertStringContainsString('50 fields', $r['Error']);
        $this->pdo->exec("UPDATE ork_battlegame_field SET status = 'deleted' WHERE owner_id = $p LIMIT 1");
        $this->assertSame(0, $this->f()->create($p, 'player', $p, $this->fieldMeta(), $this->mapRaw())['Status'], 'a deleted field frees a slot');
    }

    /** Review gatekeeper-14: a daily create cap, counted by who made the rows (any status), and a cap on versions per field. */
    public function testDailyCreateCapAndVersionCap(): void
    {
        $p = $this->player('daily', $this->o['A'], $this->o['K']);
        $perDay = (int) (BattleGameCatalog::LIMITS['fields_per_day'] ?? 20);
        for ($i = 0; $i < $perDay; $i++) {
            $this->fieldRowInsert($p);
        }
        $this->pdo->exec("UPDATE ork_battlegame_field SET status = 'deleted' WHERE created_by = $p");   // create, delete, create again does not dodge it
        $r = $this->f()->create($p, 'player', $p, $this->fieldMeta(), $this->mapRaw());
        $this->assertSame(1, $r['Status'], json_encode($r));
        $this->assertStringContainsString('in the last day', $r['Error']);
        $this->pdo->exec("UPDATE ork_battlegame_field SET created_at = created_at - INTERVAL 2 DAY WHERE created_by = $p");
        $ok = $this->f()->create($p, 'player', $p, $this->fieldMeta(), $this->mapRaw());
        $this->assertSame(0, $ok['Status'], json_encode($ok));
        $this->trackField($ok['Id']);
        // A pinned current version makes every save a new version; the cap refuses the one past it.
        $id = $ok['Id'];
        $max = (int) (BattleGameCatalog::LIMITS['field_versions_max'] ?? 200);
        $this->pdo->exec("INSERT INTO ork_battlegame_field_version (field_id, version, doc, doc_schema, change_note, created_by, created_at)
            SELECT $id, seq.n, v.doc, 1, '', $p, NOW() FROM ork_battlegame_field_version v
            JOIN (SELECT a.n + b.n * 10 + c.n * 100 + 2 AS n FROM (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) a,
                (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) b,
                (SELECT 0 n UNION SELECT 1 UNION SELECT 2) c) seq ON seq.n <= $max
            WHERE v.field_id = $id AND v.version = 1");
        $f = new class () extends BattleGameField {
            protected function pinnedVersions(int $fieldId): array
            {
                return [(int) (new BattleGameField())->getRow($fieldId)['current_version']];
            }
        };
        $row = $this->fieldRow($id);
        $r = $f->saveDoc($id, $p, $this->mapRaw('field-valid-l-shape'), (int) $row['rev']);
        $this->assertSame([1, 'This field has too many versions; clone it to start fresh.'], [$r['Status'], $r['Error']], json_encode($r));
        $this->assertSame($row['rev'], $this->fieldRow($id)['rev'], 'nothing was written');
    }

    /** Review gatekeeper-06: a field shared only by its link is shared text, so later saves are checked. */
    public function testLinkOnFieldChecksProfanityOnLaterSaves(): void
    {
        $o = $this->o['owner'];
        $id = $this->make($o);
        $this->assertSame(0, $this->f()->setShareLink($id, $o, 'on')['Status']);
        $this->assertSame('private', $this->fieldRow($id)['visibility']);
        $dirty = $this->mapDoc('field-valid-l-shape');
        $dirty['nogo'][0]['name'] = 'Fuck pit';
        $r = $this->f()->saveDoc($id, $o, json_encode($dirty), (int) $this->fieldRow($id)['rev']);
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], json_encode($r));
        $r = $this->f()->updateMeta($id, $o, array_merge($this->fieldMeta(), ['notes' => 'Fuck lane']));
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], json_encode($r));
        $r = $this->f()->setRules($id, $o, [['rule' => 'no_projectiles', 'note' => 'Fuck lane']]);
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], json_encode($r));
        // With the link off it is a private draft again.
        $this->assertSame(0, $this->f()->setShareLink($id, $o, 'off')['Status']);
        $this->assertSame(0, $this->f()->saveDoc($id, $o, json_encode($dirty), (int) $this->fieldRow($id)['rev'])['Status']);
    }

    /** Review gatekeeper-16: visibility and link changes re-check who manages the locked row. */
    public function testVisibilityAndLinkNeedManagementOfTheLockedRow(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../system/lib/ork3/class.BattleGameField.php');
        $this->assertSame(0, preg_match("/SELECT status, hold_by FROM/", $src), 'the bare locked SELECT is gone');
        $this->assertGreaterThanOrEqual(4, substr_count($src, 'lockManaged($id, $uid)'));
    }

    /** Review domain-engineer-16: the viewer's own manage_park_ids are used when present. */
    public function testOfficerParkIdsUseTheViewersManageParkIds(): void
    {
        $f = $this->f();
        $m = new ReflectionMethod($f, 'officerParkIds');
        $m->setAccessible(true);
        $this->assertSame([5, 9], $m->invoke($f, ['uid' => 777001, 'manage_park_ids' => [5, 9], 'officer_kingdom_ids' => [1]], false));
    }

    // ------------------------------------------------------------------ owners and who manages

    public function testParkOfficerMakesParkFieldsOtherOfficersCannot(): void
    {
        $id = $this->make($this->o['parkOfficer'], 'park', $this->o['A']);
        $row = $this->fieldRow($id);
        $this->assertSame(['park', (string) $this->o['A']], [$row['owner_type'], $row['owner_id']]);
        // An officer of another park, a plain player and a player for the wrong owner id are refused.
        foreach (['a2Officer', 'aMate', 'owner'] as $who) {
            $r = $this->f()->create($this->o[$who], 'park', $this->o['A'], $this->fieldMeta(), $this->mapRaw());
            $this->assertSame(3, $r['Status'], $who);
        }
        $this->assertSame(3, $this->f()->create($this->o['owner'], 'player', $this->o['aMate'], $this->fieldMeta(), $this->mapRaw())['Status'], 'someone else as player owner');
        // The kingdom officer of the park's kingdom manages it; another park's officer sees nothing.
        $this->assertTrue($this->f()->canManage($this->o['kingOfficer'], $this->fieldRow($id)));
        $this->assertTrue($this->f()->canManage($this->o['parkOfficer'], $this->fieldRow($id)));
        $this->assertFalse($this->f()->canManage($this->o['a2Officer'], $this->fieldRow($id)));
        $this->assertFalse($this->f()->canManage($this->o['aMate'], $this->fieldRow($id)));
        $this->assertSame(0, $this->f()->saveDoc($id, $this->o['kingOfficer'], $this->mapRaw(), 1)['Status']);
        $this->notFound($this->f()->saveDoc($id, $this->o['a2Officer'], $this->mapRaw(), 1), 'a hidden private field is missing, not forbidden');
        // A former officer loses access.
        $this->pdo->exec("DELETE FROM ork_authorization WHERE mundane_id = {$this->o['parkOfficer']}");
        $this->assertFalse($this->f()->canManage($this->o['parkOfficer'], $this->fieldRow($id)));
        $this->notFound($this->f()->get($id, $this->o['parkOfficer']), 'the former officer');
    }

    public function testOwnersFor(): void
    {
        $owners = $this->f()->ownersFor($this->o['kingOfficer']);
        $types = array_map(static fn ($o) => $o['type'] . ':' . $o['id'], $owners);
        $this->assertContains('player:' . $this->o['kingOfficer'], $types);
        $this->assertContains('kingdom:' . $this->o['K'], $types);
        $this->assertContains('kingdom:' . $this->o['P'], $types, 'a principality');
        foreach (['A', 'A2', 'B'] as $park) {
            $this->assertContains('park:' . $this->o[$park], $types, 'every park of the kingdom and its principality: ' . $park);
        }
        $po = array_map(static fn ($o) => $o['type'] . ':' . $o['id'], $this->f()->ownersFor($this->o['parkOfficer']));
        $this->assertSame(['player:' . $this->o['parkOfficer'], 'park:' . $this->o['A']], $po);
        $this->assertSame([], $this->f()->ownersFor(0));
    }

    // ------------------------------------------------------------------ versions

    public function testSaveOverwritesUnpinnedVersionsAndMetaNeverVersions(): void
    {
        $id = $this->make($this->o['owner']);
        $r = $this->f()->saveDoc($id, $this->o['owner'], $this->mapRaw('field-valid-l-shape'), 1, 'Added the lot');
        $this->assertSame([0, 1, false], [$r['Status'], $r['Version'], $r['Created']], json_encode($r));
        $this->assertSame('1', (string) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_field_version WHERE field_id = $id"));
        $row = $this->fieldRow($id);
        $this->assertSame(['24', '16', '144', '12'], [$row['grid_w'], $row['grid_h'], $row['playable_cells'], $row['nogo_cells']], 'summary columns follow the drawing');
        $this->assertSame('Added the lot', $this->scalar("SELECT change_note FROM ork_battlegame_field_version WHERE field_id = $id AND version = 1"));
        $m = $this->f()->updateMeta($id, $this->o['owner'], array_merge($this->fieldMeta(), ['name' => 'BGLTEST renamed', 'surface' => 'sand']));
        $this->assertSame(0, $m['Status']);
        $this->assertSame(['1', 'BGLTEST renamed', 'sand'], [$this->fieldRow($id)['current_version'], $this->fieldRow($id)['name'], $this->fieldRow($id)['surface']]);
    }

    public function testPinnedVersionsGetANewVersionAndStaleSavesAreRefused(): void
    {
        $id = $this->make($this->o['owner']);
        $pinned = new class () extends BattleGameField {
            protected function pinnedVersions(int $fieldId): array
            {
                return [1];
            }
        };
        $r = $pinned->saveDoc($id, $this->o['owner'], $this->mapRaw('field-valid-l-shape'), 1, 'v2');
        $this->assertSame([0, 2, true], [$r['Status'], $r['Version'], $r['Created']], json_encode($r));
        $this->assertSame('2', (string) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_field_version WHERE field_id = $id"));
        $this->assertSame('2', $this->fieldRow($id)['current_version']);
        $this->assertSame('20', (string) $this->scalar("SELECT JSON_EXTRACT(doc, '$.grid.w') FROM ork_battlegame_field_version WHERE field_id = $id AND version = 1"), 'version 1 is untouched');
        $this->assertSame('24', (string) $this->scalar("SELECT JSON_EXTRACT(doc, '$.grid.w') FROM ork_battlegame_field_version WHERE field_id = $id AND version = 2"));
        // Version 2 is not pinned: overwritten in place. Saving against version 1 is stale.
        $this->assertSame([0, 2, false], array_values(array_intersect_key($pinned->saveDoc($id, $this->o['owner'], $this->mapRaw(), 2), ['Status' => 1, 'Version' => 1, 'Created' => 1])));
        $s = $this->f()->saveDoc($id, $this->o['owner'], $this->mapRaw(), 1);
        $this->assertSame([1, true], [$s['Status'], $s['Stale']]);
        $this->assertSame('This field was changed elsewhere. Reload to see it.', $s['Error']);
        // A manager reads an older version; a viewer of a shared field reads only the current one.
        $old = $this->f()->get($id, $this->o['owner'], null, 1);
        $this->assertSame([0, 1], [$old['Status'], $old['Field']['version']]);
        $this->f()->setVisibility($id, $this->o['owner'], 'public');
        $this->notFound($this->f()->get($id, $this->o['outsider'], null, 1), 'a version nobody manages is not for viewers');
        $this->assertSame(2, $this->f()->get($id, $this->o['outsider'])['Field']['version']);
    }

    public function testSaveRefusesBadDrawingsAndKeepsTheOldOne(): void
    {
        $id = $this->make($this->o['owner']);
        $r = $this->f()->saveDoc($id, $this->o['owner'], $this->mapRaw('field-err-out-of-grid'), 1);
        $this->assertSame([1, ['out_of_grid playable[0]']], [$r['Status'], $r['Errors']]);
        $this->assertSame('160', $this->fieldRow($id)['playable_cells']);
        $this->assertSame(1, $this->f()->saveDoc($id, $this->o['owner'], str_repeat('x', 300000), 1)['Status']);
    }

    /** Review I1: two managers load the same field and both save; the second must be told, not overwrite. */
    public function testTwoManagersWhoLoadedTheSameRevisionCannotBothSave(): void
    {
        $id = $this->make($this->o['parkOfficer'], 'park', $this->o['A']);
        $a = $this->f()->get($id, $this->o['parkOfficer']);
        $b = $this->f()->get($id, $this->o['kingOfficer']);
        $this->assertSame([0, 0, 1, 1], [$a['Status'], $b['Status'], $a['Field']['rev'], $b['Field']['rev']], 'get returns the revision');
        $first = $this->f()->saveDoc($id, $this->o['parkOfficer'], $this->mapRaw('field-valid-l-shape'), $a['Field']['rev']);
        $this->assertSame([0, 2], [$first['Status'], $first['Rev']], json_encode($first));
        $second = $this->f()->saveDoc($id, $this->o['kingOfficer'], $this->mapRaw('field-valid-rect'), $b['Field']['rev']);
        $this->assertSame([1, true], [$second['Status'], $second['Stale']], 'the second save carries the old revision: ' . json_encode($second));
        $this->assertSame('24', (string) $this->scalar("SELECT JSON_EXTRACT(doc, '$.grid.w') FROM ork_battlegame_field_version WHERE field_id = $id AND version = 1"), 'the first save survived');
        // Reloading gives the new revision, and the same manager can then save again.
        $b2 = $this->f()->get($id, $this->o['kingOfficer']);
        $this->assertSame(2, $b2['Field']['rev']);
        $this->assertSame(0, $this->f()->saveDoc($id, $this->o['kingOfficer'], $this->mapRaw('field-valid-rect'), $b2['Field']['rev'])['Status']);
        $this->assertSame('3', (string) $this->fieldRow($id)['rev']);
    }

    public function testRevCountsEveryDrawingSaveButNotMetaOrRules(): void
    {
        $id = $this->make($this->o['owner']);
        $this->assertSame('1', (string) $this->fieldRow($id)['rev']);
        $this->assertSame(0, $this->f()->updateMeta($id, $this->o['owner'], array_merge($this->fieldMeta(), ['name' => 'BGLTEST rev']))['Status']);
        $this->assertSame(0, $this->f()->setRules($id, $this->o['owner'], [])['Status']);
        $this->assertSame('1', (string) $this->fieldRow($id)['rev']);
        $this->assertSame(0, $this->f()->saveDoc($id, $this->o['owner'], $this->mapRaw(), 1)['Status']);
        $this->assertSame(0, $this->f()->saveDoc($id, $this->o['owner'], $this->mapRaw(), 2)['Status']);
        $this->assertSame('3', (string) $this->fieldRow($id)['rev']);
        // A refused (invalid) drawing does not move it.
        $this->assertSame(1, $this->f()->saveDoc($id, $this->o['owner'], $this->mapRaw('field-err-out-of-grid'), 3)['Status']);
        $this->assertSame('3', (string) $this->fieldRow($id)['rev']);
    }

    // ------------------------------------------------------------------ rules

    public function testSetRulesReplacesAndReportsLayoutEffects(): void
    {
        $id = $this->make($this->o['owner']);
        $r = $this->f()->setRules($id, $this->o['owner'], [['rule' => 'no_projectiles', 'note' => 'City'], ['rule' => 'max_players', 'value_int' => 40]]);
        $this->assertSame([0, 0, 0, 2], [$r['Status'], $r['LayoutsAffected'], $r['NewConflicts'], count($r['Rules'])], json_encode($r));
        $r = $this->f()->setRules($id, $this->o['owner'], [['rule' => 'no_fire']]);
        $this->assertSame(['no_fire'], array_column($this->f()->get($id, $this->o['owner'])['Field']['rules'], 'rule'));
        $bad = $this->f()->setRules($id, $this->o['owner'], [['rule' => 'max_players']]);
        $this->assertSame([1, ['rules.0.value_int']], [$bad['Status'], array_keys($bad['Errors'])]);
        $this->assertSame(['no_fire'], array_column($this->f()->get($id, $this->o['owner'])['Field']['rules'], 'rule'), 'a refused list changes nothing');
        $this->notFound($this->f()->setRules($id, $this->o['aMate'], []));
    }

    // ------------------------------------------------------------------ visibility, scope, agreement

    public function testParkFieldIsVisibleToThatParkOnly(): void
    {
        $id = $this->make($this->o['owner']);
        $r = $this->f()->setVisibility($id, $this->o['owner'], 'park');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $row = $this->fieldRow($id);
        $this->assertSame([(string) $this->o['A'], (string) $this->o['K']], [$row['scope_park_id'], $row['scope_kingdom_id']]);
        $this->assertSame(0, $this->f()->get($id, $this->o['aMate'])['Status'], 'a park-mate');
        $this->notFound($this->f()->get($id, $this->o['kMate']), 'a player of another park');
        $this->notFound($this->f()->get($id, $this->o['outsider']));
        $this->assertSame(0, $this->f()->get($id, $this->o['parkOfficer'])['Status'], 'the park officer');
        $this->assertSame(0, $this->f()->get($id, $this->o['kingOfficer'])['Status'], 'the kingdom officer');
        $this->notFound($this->f()->get($id, $this->o['a2Officer']), 'an officer of another park');
        // The snapshot survives the owner moving house.
        $this->pdo->exec("UPDATE ork_mundane SET park_id = {$this->o['XP']}, kingdom_id = {$this->o['X']} WHERE mundane_id = {$this->o['owner']}");
        $this->assertSame(0, (new BattleGameField())->get($id, $this->o['aMate'])['Status']);
        $this->assertSame((string) $this->o['A'], $this->fieldRow($id)['scope_park_id']);
        $this->assertSame('private', $this->f()->setVisibility($id, $this->o['owner'], 'private')['Visibility']);
        $this->notFound($this->f()->get($id, $this->o['aMate']), 'private again');
    }

    public function testVisibilityNeedsAHomeAndCleanText(): void
    {
        $nomad = $this->o['homeless'];
        $id = $this->make($nomad);
        $this->assertSame(1, $this->f()->setVisibility($id, $nomad, 'park')['Status']);
        $this->assertSame(1, $this->f()->setVisibility($id, $nomad, 'kingdom')['Status']);
        $this->assertSame(0, $this->f()->setVisibility($id, $nomad, 'public')['Status'], 'public needs no home');
        // Profanity in a no-go name stops raising visibility.
        $dirty = $this->mapDoc('field-valid-l-shape');
        $dirty['nogo'][0]['name'] = 'Fuck pit';
        $d = $this->make($this->o['owner']);
        $this->assertSame(0, $this->f()->saveDoc($d, $this->o['owner'], json_encode($dirty), 1)['Status'], 'private drafts may say anything');
        $r = $this->f()->setVisibility($d, $this->o['owner'], 'public');
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], json_encode($r));
        $this->assertArrayHasKey('nogo.0.name', $r['Errors']);
        $this->assertSame('private', $this->fieldRow($d)['visibility']);
        $this->assertSame(1, $this->f()->setShareLink($d, $this->o['owner'], 'on')['Status'], 'and so does the link');
    }

    /** Review m7: address, notes and site-rule texts are shared text too. */
    public function testSharingChecksAddressNotesAndRuleTextAndSetRulesChecksSharedFields(): void
    {
        $dirty = 'Fuck lane';
        $ok = array_merge($this->fieldMeta(), ['address' => '1 Main St']);
        foreach (['address' => ['address' => $dirty], 'notes' => ['notes' => $dirty]] as $key => $over) {
            $id = $this->make($this->o['owner']);
            $this->assertSame(0, $this->f()->updateMeta($id, $this->o['owner'], array_merge($ok, $over))['Status'], 'a private draft may say anything');
            $r = $this->f()->setVisibility($id, $this->o['owner'], 'public');
            $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], $key . ' ' . json_encode($r));
            $this->assertArrayHasKey($key, $r['Errors']);
            $this->assertSame(1, $this->f()->setShareLink($id, $this->o['owner'], 'on')['Status'], $key . ' blocks the link too');
            $this->assertSame('private', $this->fieldRow($id)['visibility']);
        }
        $id = $this->make($this->o['owner']);
        $this->assertSame(0, $this->f()->setRules($id, $this->o['owner'], [['rule' => 'no_projectiles', 'note' => $dirty]])['Status'], 'a private field may say anything in a rule note');
        $r = $this->f()->setVisibility($id, $this->o['owner'], 'public');
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], json_encode($r));
        $this->assertArrayHasKey('rules.0.note', $r['Errors']);
        $this->assertSame(1, $this->f()->setShareLink($id, $this->o['owner'], 'on')['Status']);
        $this->assertSame(0, $this->f()->setRules($id, $this->o['owner'], [['rule' => 'no_projectiles', 'note' => 'Archery is on the other field']])['Status']);
        $this->assertSame(0, $this->f()->setVisibility($id, $this->o['owner'], 'public')['Status']);
        // Once shared, setRules checks the new text too, and a refusal changes nothing.
        $r = $this->f()->setRules($id, $this->o['owner'], [['rule' => 'no_projectiles', 'note' => 'Fine'], ['rule' => 'max_players', 'value_int' => 20, 'note' => $dirty]]);
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], json_encode($r));
        $this->assertArrayHasKey('rules.1.note', $r['Errors']);
        $this->assertSame(['no_projectiles'], array_column($this->f()->get($id, $this->o['owner'])['Field']['rules'], 'rule'));
        $r = $this->f()->setRules($id, $this->o['owner'], [['rule' => 'other', 'value_text' => $dirty]]);
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], json_encode($r));
        $this->assertArrayHasKey('rules.0.value_text', $r['Errors']);
    }

    /** Review n6: a retired park's fields stay manageable by its kingdom's officers (and so stay in their "mine" list). */
    public function testKingdomOfficersKeepManagingFieldsOfRetiredParks(): void
    {
        $id = $this->fieldRowInsert($this->o['owner'], ['owner_type' => 'park', 'owner_id' => $this->o['A2']]);
        $this->pdo->exec("UPDATE ork_park SET active = 'Retired' WHERE park_id = {$this->o['A2']}");
        $viewer = (new BattleGame())->viewer($this->o['kingOfficer']);
        $row = $this->f()->getRow($id);
        $this->assertTrue($this->f()->administers($viewer, $row), 'the kingdom officer still manages it');
        $mine = $this->f()->listFor($viewer, ['scope' => 'mine'], 0, 50);
        $this->assertContains($id, array_column($mine['Rows'], 'id'), 'and the SQL side agrees');
        $this->assertSame(0, $this->f()->setRules($id, $this->o['kingOfficer'], [])['Status']);
        // It is not offered as a place to make new fields.
        $this->assertNotContains($this->o['A2'], array_column(array_filter($this->f()->ownersFor($this->o['kingOfficer']), static fn ($o) => $o['type'] === 'park'), 'id'));
    }

    public function testListAgreesWithTheViewRule(): void
    {
        $o = $this->o;
        $ids = [
            'priv'    => $this->fieldRowInsert($o['owner']),
            'park'    => $this->fieldRowInsert($o['owner'], ['visibility' => 'park', 'scope_park_id' => $o['A'], 'scope_kingdom_id' => $o['K']]),
            'king'    => $this->fieldRowInsert($o['owner'], ['visibility' => 'kingdom', 'scope_park_id' => $o['A'], 'scope_kingdom_id' => $o['K']]),
            'pub'     => $this->fieldRowInsert($o['owner'], ['visibility' => 'public']),
            'deleted' => $this->fieldRowInsert($o['owner'], ['visibility' => 'public', 'status' => 'deleted']),
            'removed' => $this->fieldRowInsert($o['owner'], ['visibility' => 'public', 'status' => 'removed']),
            'orgPark' => $this->fieldRowInsert($o['owner'], ['owner_type' => 'park', 'owner_id' => $o['A']]),
            'orgKing' => $this->fieldRowInsert($o['owner'], ['owner_type' => 'kingdom', 'owner_id' => $o['K'], 'visibility' => 'kingdom', 'scope_kingdom_id' => $o['K']]),
            'pBranch' => $this->fieldRowInsert($o['pMember'], ['visibility' => 'kingdom', 'scope_park_id' => $o['B'], 'scope_kingdom_id' => $o['P']]),
            'slug'    => $this->fieldRowInsert($o['owner'], ['share_slug' => 'abcdefghij012345']),
        ];
        foreach (['owner', 'aMate', 'kMate', 'pMember', 'outsider', 'parkOfficer', 'kingOfficer', 'a2Officer', 'admin', 'homeless'] as $who) {
            $f = $this->f();
            $bg = new BattleGame();
            $viewer = $bg->viewer($o[$who]);
            $expected = [];
            foreach ($ids as $key => $id) {
                $row = $this->fieldRow($id);
                if ($row['status'] === 'active' && BattleGameField::canViewField($row, $viewer, $f->administers($viewer, $row))) {
                    $expected[] = $id;
                }
            }
            $res = $f->listFor($viewer, ['scope' => 'all'], 0, 100);
            $mine = array_values(array_intersect(array_column($res['Rows'], 'id'), array_values($ids)));
            sort($expected);
            sort($mine);
            $this->assertSame($expected, $mine, $who . ' list vs rule');
            $this->assertSame(count($expected), $res['Total'], $who . ' total (only fixture rows exist for these players)');
        }
        // The signed-out visitor sees only public active fields, and a slug never lists.
        $res = $this->f()->listFor(BattleGame::emptyViewer(), ['scope' => 'all'], 0, 100);
        $this->assertSame([$ids['pub']], array_values(array_intersect(array_column($res['Rows'], 'id'), array_values($ids))));
    }

    public function testListScopesSearchAndPaging(): void
    {
        $o = $this->o;
        $a = $this->fieldRowInsert($o['owner'], ['name' => 'BGLTEST Riverside meadow', 'visibility' => 'park', 'scope_park_id' => $o['A'], 'scope_kingdom_id' => $o['K'], 'address' => '12 Elm Street']);
        $b = $this->fieldRowInsert($o['owner'], ['name' => 'BGLTEST Hilltop', 'visibility' => 'public']);
        $c = $this->fieldRowInsert($o['aMate'], ['name' => 'BGLTEST Mine only']);
        $bg = new BattleGame();
        $v = $bg->viewer($o['aMate']);
        $ids = fn (array $filters) => array_values(array_intersect(array_column($this->f()->listFor($v, $filters, 0, 100)['Rows'], 'id'), [$a, $b, $c]));
        $this->assertSame([$a], $ids(['scope' => 'park']), 'park scope lists park shares');
        $this->assertSame([$c], $ids(['scope' => 'mine']));
        $this->assertSame([$b], $ids(['scope' => 'public']));
        $this->assertSame([$a], $ids(['q' => 'riverside']));
        $this->assertSame([$a], $ids(['q' => 'elm street']));
        $this->assertSame([$b], $ids(['q' => 'Hil']), 'under 3 letters or no match falls back to a prefix');
        $this->assertSame([], $ids(['q' => '100%']));
        $page = $this->f()->listFor($v, ['scope' => 'all'], 0, 1);
        $this->assertCount(1, $page['Rows']);
        $this->assertGreaterThanOrEqual(3, $page['Total']);
        $this->assertSame(['id', 'name', 'owner_label', 'owner_type', 'grid_w', 'grid_h', 'playable_sqft', 'visibility', 'version', 'updated_at', 'is_mine', 'url'], array_keys($page['Rows'][0]));
        // The park filter finds fields linked to a park or owned by it.
        $d = $this->fieldRowInsert($o['aMate'], ['park_id' => $o['A2'], 'name' => 'BGLTEST linked', 'visibility' => 'public']);
        $this->assertSame([$d], array_values(array_intersect(array_column($this->f()->listFor($v, ['park_id' => $o['A2']], 0, 100)['Rows'], 'id'), [$a, $b, $c, $d])));
    }

    // ------------------------------------------------------------------ share link

    public function testShareLinkOnOffRegenerate(): void
    {
        $id = $this->make($this->o['owner']);
        $on = $this->f()->setShareLink($id, $this->o['owner'], 'on');
        $this->assertSame(0, $on['Status'], json_encode($on));
        $slug = $on['Slug'];
        $this->assertMatchesRegularExpression('/^[a-z0-9]{16}$/', $slug);
        $this->assertSame($slug, $this->f()->setShareLink($id, $this->o['owner'], 'on')['Slug'], 'on twice keeps the link');
        $this->assertSame(0, $this->f()->get($id, 0, $slug)['Status'], 'a private field resolves by its slug, signed out');
        $this->notFound($this->f()->get($id, 0, 'zzzzzzzzzzzzzzzz'));
        $this->assertSame($id, (int) $this->f()->getBySlug($slug)['field_id']);
        $new = $this->f()->setShareLink($id, $this->o['owner'], 'regenerate')['Slug'];
        $this->assertNotSame($slug, $new);
        $this->notFound($this->f()->get($id, 0, $slug), 'the old slug stops resolving');
        $this->assertNull($this->f()->getBySlug($slug));
        $this->assertNull($this->f()->setShareLink($id, $this->o['owner'], 'off')['Slug']);
        $this->notFound($this->f()->get($id, 0, $new));
        $this->assertNull($this->f()->setShareLink($id, $this->o['owner'], 'off')['Slug'], 'off twice is fine');
        $this->assertSame(['link_on', 'link_regen', 'link_off'], array_slice($this->pdo->query("SELECT action FROM ork_battlegame_activity WHERE subject_type = 'field' AND subject_id = $id ORDER BY activity_id")->fetchAll(PDO::FETCH_COLUMN), 1));
        // Only managers see the link in the payload.
        $this->f()->setShareLink($id, $this->o['owner'], 'on');
        $this->assertArrayHasKey('share_slug', $this->f()->get($id, $this->o['owner'])['Field']);
        $this->assertArrayNotHasKey('share_slug', $this->f()->get($id, 0, $this->fieldRow($id)['share_slug'])['Field']);
    }

    // ------------------------------------------------------------------ clone and transfer

    public function testCloneCopiesCurrentVersionAndRulesAsAPrivateField(): void
    {
        $id = $this->make($this->o['owner'], 'player', null, 'field-valid-l-shape');
        $this->f()->setRules($id, $this->o['owner'], [['rule' => 'no_fire']]);
        $this->f()->setVisibility($id, $this->o['owner'], 'public');
        $this->pdo->exec("UPDATE ork_battlegame_field SET share_slug = 'abcdefghij012345' WHERE field_id = $id");
        $r = $this->f()->cloneField($id, $this->o['outsider'], 'player', $this->o['outsider']);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->trackField($r['Id']);
        $row = $this->fieldRow($r['Id']);
        $this->assertSame(['private', (string) $id, '1', null, 'active'], [$row['visibility'], $row['parent_id'], $row['current_version'], $row['share_slug'], $row['status']]);
        $this->assertSame((string) $this->o['outsider'], $row['owner_id']);
        $this->assertSame('1', (string) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_field_version WHERE field_id = {$r['Id']}"));
        $copy = $this->f()->get($r['Id'], $this->o['outsider']);
        $this->assertSame(['no_fire'], array_column($copy['Field']['rules'], 'rule'));
        $this->assertSame($this->mapDoc('field-valid-l-shape')['grid'], $copy['Field']['doc']['grid']);
        $this->assertSame($id, $copy['Field']['parent']['id'], 'named while the source is viewable');
        $this->assertSame(['copy'], array_slice($this->pdo->query("SELECT action FROM ork_battlegame_activity WHERE subject_type = 'field' AND subject_id = {$r['Id']}")->fetchAll(PDO::FETCH_COLUMN), -1));
        // The clone of a clone, and the source going private again, hide the lineage.
        $this->f()->setVisibility($id, $this->o['owner'], 'private');
        $this->assertNull($this->f()->get($r['Id'], $this->o['outsider'])['Field']['parent']);
        $this->notFound($this->f()->cloneField($id, $this->o['aMate'], 'player', $this->o['aMate']), 'a hidden field cannot be cloned');
    }

    public function testCloneViaLinkAndIntoAnOrg(): void
    {
        $id = $this->make($this->o['owner']);
        $slug = $this->f()->setShareLink($id, $this->o['owner'], 'on')['Slug'];
        $r = $this->f()->cloneField($id, $this->o['parkOfficer'], 'park', $this->o['A'], $slug);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->trackField($r['Id']);
        $this->assertSame(['park', (string) $this->o['A']], [$this->fieldRow($r['Id'])['owner_type'], $this->fieldRow($r['Id'])['owner_id']]);
        $this->assertSame(3, $this->f()->cloneField($id, $this->o['aMate'], 'park', $this->o['A'], $slug)['Status'], 'a plain player cannot clone into a park');
        $this->assertSame(3, $this->f()->cloneField($id, 0, 'player', 0, $slug)['Status'], 'signed out');
    }

    public function testTransferToAnOrgThePlayerOfficers(): void
    {
        $id = $this->make($this->o['parkOfficer']);
        $this->assertSame(3, $this->f()->transfer($id, $this->o['parkOfficer'], 'park', $this->o['A2'])['Status'], 'not their park');
        $this->assertSame(3, $this->f()->transfer($id, $this->o['parkOfficer'], 'kingdom', $this->o['K'])['Status']);
        $this->assertSame(0, $this->f()->transfer($id, $this->o['parkOfficer'], 'park', $this->o['A'])['Status']);
        $this->assertSame(['park', (string) $this->o['A']], [$this->fieldRow($id)['owner_type'], $this->fieldRow($id)['owner_id']]);
        $this->assertSame(3, $this->f()->transfer($id, $this->o['parkOfficer'], 'kingdom', $this->o['K'])['Status'], 'only a player-owned field moves');
        // A shared field is re-snapshotted for its new owner.
        $mine = $this->make($this->o['owner']);
        $this->f()->setVisibility($mine, $this->o['owner'], 'park');
        $self = $this->player('both', $this->o['XP'], $this->o['X']);
        $this->officer($self, 'park', $this->o['A2']);
        $theirs = $this->make($self);
        $this->f()->setVisibility($theirs, $self, 'public');
        $this->assertSame(0, $this->f()->transfer($theirs, $self, 'park', $this->o['A2'])['Status']);
        $row = $this->fieldRow($theirs);
        $this->assertSame([(string) $this->o['A2'], (string) $this->o['K'], 'public'], [$row['scope_park_id'], $row['scope_kingdom_id'], $row['visibility']]);
    }

    public function testMoveBetweenPersonalParkAndKingdomAndLoseAccessWhenNoLongerAnOfficer(): void
    {
        $id = $this->make($this->o['kingOfficer']);
        $this->assertSame(0, $this->f()->transfer($id, $this->o['kingOfficer'], 'park', $this->o['A'])['Status'], 'kingdom officer reaches the kingdom\'s park');
        $this->assertSame(0, $this->f()->transfer($id, $this->o['kingOfficer'], 'kingdom', $this->o['K'])['Status'], 'park to kingdom');
        $this->assertTrue($this->f()->get($id, $this->o['kingOfficer'])['Field']['created_by_me']);
        $this->assertNotSame(0, $this->f()->transfer($id, $this->o['parkOfficer'], 'player', $this->o['parkOfficer'])['Status'], 'a park officer neither manages a kingdom field nor takes it');
        $this->assertSame(0, $this->f()->transfer($id, $this->o['kingOfficer'], 'player', $this->o['kingOfficer'])['Status'], 'the maker takes it back');
        $this->assertSame(['player', (string) $this->o['kingOfficer']], [$this->fieldRow($id)['owner_type'], $this->fieldRow($id)['owner_id']]);
        // A field a park officer put in the park stops being theirs to edit once they stop officering it.
        $mine = $this->make($this->o['parkOfficer']);
        $this->assertSame(0, $this->f()->transfer($mine, $this->o['parkOfficer'], 'park', $this->o['A'])['Status']);
        $this->assertNotSame(0, $this->f()->transfer($mine, $this->o['aMate'], 'player', $this->o['aMate'])['Status'], 'not an officer, not the maker');
    }

    public function testDeleteKeepsVersions(): void
    {
        $id = $this->make($this->o['owner']);
        $this->assertSame(0, $this->f()->delete($id, $this->o['owner'])['Status']);
        $this->assertSame('deleted', $this->fieldRow($id)['status']);
        $this->assertSame('1', (string) $this->scalar("SELECT COUNT(*) FROM ork_battlegame_field_version WHERE field_id = $id"));
        $this->notFound($this->f()->get($id, $this->o['owner']));
        $this->notFound($this->f()->delete($id, $this->o['owner']), 'twice');
        $this->notFound($this->f()->saveDoc($id, $this->o['owner'], $this->mapRaw(), 1));
    }

    // ------------------------------------------------------------------ moderation (subject 'field')

    private function shared(string $visibility = 'park'): int
    {
        $set = $visibility === 'public' ? ['visibility' => 'public'] : ['visibility' => $visibility, 'scope_park_id' => $this->o['A'], 'scope_kingdom_id' => $this->o['K']];
        return $this->fieldRowInsert($this->o['owner'], $set);
    }

    public function testOfficerUnsharesAndReleasesAField(): void
    {
        $id = $this->shared();
        $bg = fn () => new BattleGame();
        $this->assertSame(3, $bg()->unshare($id, $this->o['aMate'], 'Reason', 'field')['Status'], 'a park-mate may not');
        $this->notFound($bg()->unshare($id, $this->o['a2Officer'], 'Reason', 'field'));
        $r = $bg()->unshare($id, $this->o['parkOfficer'], '  Not for the park  ', 'field');
        $this->assertSame([0, 'private', 'active'], [$r['Status'], $r['Visibility'], $r['GameStatus']], json_encode($r));
        $row = $this->fieldRow($id);
        $this->assertSame(['private', 'park', 'Not for the park', null], [$row['visibility'], $row['hold_level'], $row['hold_reason'], $row['share_slug']]);
        $this->assertSame(1, $bg()->unshare($id, $this->o['kingOfficer'], 'Again', 'field')['Status'], 'already unshared');
        // The owner reads the hold; the officer reads the held field; nobody else does.
        $g = $this->f()->get($id, $this->o['owner']);
        $this->assertSame('park', $g['Field']['hold']['level']);
        $this->assertFalse($g['Field']['can_clone'], 'a held field cannot be cloned');
        $this->assertSame(0, $this->f()->get($id, $this->o['parkOfficer'])['Status']);
        $this->assertTrue($this->f()->get($id, $this->o['parkOfficer'])['Field']['can_release']);
        $this->notFound($this->f()->get($id, $this->o['aMate']));
        $this->notFound($this->f()->get($id, $this->o['admin']), 'an admin reads no park-held field');
        // The hold stops the owner sharing and cloning.
        $this->assertSame(3, $this->f()->setVisibility($id, $this->o['owner'], 'park')['Status']);
        $this->assertSame(3, $this->f()->setShareLink($id, $this->o['owner'], 'on')['Status']);
        $this->assertSame(3, $this->f()->cloneField($id, $this->o['owner'], 'player', $this->o['owner'])['Status']);
        $this->assertSame(3, $this->f()->cloneField($id, $this->o['parkOfficer'], 'player', $this->o['parkOfficer'])['Status']);
        // Release: only an officer of that level or above.
        $this->notFound($bg()->release($id, $this->o['a2Officer'], 'field'));
        $this->assertSame(3, $bg()->release($id, $this->o['owner'], 'field')['Status'], 'the owner can see the held field, so this is "not allowed", not "missing" (review m1)');
        $this->assertSame(0, $bg()->release($id, $this->o['kingOfficer'], 'field')['Status']);
        $this->assertNull($this->fieldRow($id)['hold_by']);
        $this->assertSame(0, $this->f()->setVisibility($id, $this->o['owner'], 'park')['Status']);
        $this->assertSame(['visibility', 'release', 'unshare'], array_slice(array_reverse($this->pdo->query("SELECT action FROM ork_battlegame_activity WHERE subject_type = 'field' AND subject_id = $id ORDER BY activity_id")->fetchAll(PDO::FETCH_COLUMN)), 0, 3));
        // The activity of a field is not the activity of a game with the same id.
        $act = $bg()->activity($id, $this->o['parkOfficer'], 'field');
        $this->assertSame(['visibility', 'release', 'unshare'], array_slice(array_column($act['Rows'], 'action'), 0, 3));
        $this->notFound($bg()->activity($id, $this->o['aMate'], 'field'));
    }

    /** Review 11, m-1 / README D109: holds on org-kept fields follow D92, as holds on games do. */
    public function testOrgFieldOfficersCannotHoldTheirOwnField(): void
    {
        $bg = new BattleGame();
        $o  = $this->o;
        // A park-kept field shared with the park: its own officer is refused (they manage it, they simply change who sees it).
        $pf = $this->fieldRowInsert($o['parkOfficer'], ['owner_type' => 'park', 'owner_id' => $o['A'], 'visibility' => 'park', 'scope_park_id' => $o['A'], 'scope_kingdom_id' => $o['K']]);
        $this->assertSame(3, $bg->unshare($pf, $o['parkOfficer'], 'Own park', 'field')['Status']);
        $this->assertFalse($this->f()->get($pf, $o['parkOfficer'])['Field']['can_unshare']);
        $this->assertNull($this->fieldRow($pf)['hold_by'], 'nothing changed');
        // The kingdom above may hold it, at kingdom level.
        $this->assertTrue($this->f()->get($pf, $o['kingOfficer'])['Field']['can_unshare']);
        $this->assertSame(0, $bg->unshare($pf, $o['kingOfficer'], 'Kingdom policy', 'field')['Status']);
        $this->assertSame('kingdom', $this->fieldRow($pf)['hold_level']);
        // A kingdom-kept field shared with the kingdom: its kingdom officer is refused too.
        $kf = $this->fieldRowInsert($o['kingOfficer'], ['owner_type' => 'kingdom', 'owner_id' => $o['K'], 'visibility' => 'kingdom', 'scope_park_id' => 0, 'scope_kingdom_id' => $o['K']]);
        $this->assertSame(3, $bg->unshare($kf, $o['kingOfficer'], 'Own kingdom', 'field')['Status']);
        $this->assertNull($this->fieldRow($kf)['hold_by']);
        // A player-kept field keeps every level (unchanged).
        $this->assertSame(0, $bg->unshare($this->shared(), $o['parkOfficer'], 'Not for the park', 'field')['Status']);
    }

    /** Review m1: a park officer who can read a field held at kingdom level is refused, not told it is missing. */
    public function testReleaseTellsAVisibleManagerWhyNotAndStaysNotFoundForOthers(): void
    {
        $id = $this->fieldRowInsert($this->o['parkOfficer'], ['owner_type' => 'park', 'owner_id' => $this->o['A'], 'visibility' => 'park', 'scope_park_id' => $this->o['A'], 'scope_kingdom_id' => $this->o['K']]);
        $bg = new BattleGame();
        $this->assertSame(0, $bg->unshare($id, $this->o['kingOfficer'], 'Kingdom policy', 'field')['Status']);
        $this->assertSame('kingdom', $this->fieldRow($id)['hold_level']);
        $this->assertSame(0, $this->f()->get($id, $this->o['parkOfficer'])['Status'], 'the park officer manages it');
        $r = $bg->release($id, $this->o['parkOfficer'], 'field');
        $this->assertSame(3, $r['Status'], json_encode($r));
        $this->assertStringContainsString('kingdom officer', $r['Error']);
        $this->notFound($bg->release($id, $this->o['outsider'], 'field'));
        $this->notFound($bg->release($id, $this->o['a2Officer'], 'field'));
        $this->assertNotNull($this->fieldRow($id)['hold_by'], 'nothing changed');
        // A visible field that is not held at all.
        $plain = $this->fieldRowInsert($this->o['owner']);
        $this->assertSame(1, $bg->release($plain, $this->o['owner'], 'field')['Status']);
    }

    public function testAdminHoldOnAPublicFieldHasAReleasePath(): void
    {
        $id = $this->shared('public');
        $bg = new BattleGame();
        $this->assertSame(0, $bg->unshare($id, $this->o['admin'], 'Policy', 'field')['Status']);
        $this->assertSame('admin', $this->fieldRow($id)['hold_level']);
        $g = $this->f()->get($id, $this->o['admin']);
        $this->assertSame(0, $g['Status'], 'an admin reads the field they held');
        $this->assertTrue($g['Field']['can_release']);
        $held = (new BattleGameField())->listFor((new BattleGame())->viewer($this->o['admin']), ['scope' => 'held'], 0, 50);
        $this->assertContains($id, array_column($held['Rows'], 'id'));
        $none = (new BattleGameField())->listFor((new BattleGame())->viewer($this->o['kingOfficer']), ['scope' => 'held'], 0, 50);
        $this->assertSame(0, $none['Total']);
        $this->assertSame(0, (new BattleGame())->release($id, $this->o['admin'], 'field')['Status']);
        // Admin authority alone opens no private field and cannot hold one.
        $priv = $this->fieldRowInsert($this->o['owner']);
        $this->notFound((new BattleGame())->unshare($priv, $this->o['admin'], 'Peek', 'field'));
        $this->notFound($this->f()->get($priv, $this->o['admin']));
    }

    public function testAdminRemovesAndRestoresAField(): void
    {
        $id = $this->shared('public');
        $bg = new BattleGame();
        $this->assertSame(3, $bg->remove($id, $this->o['kingOfficer'], 'Reason', 'field')['Status'], 'an officer may not remove');
        $this->assertSame(3, $bg->remove($id, $this->o['aMate'], 'Reason', 'field')['Status'], 'a non-admin who can see it may not remove it');
        $this->pdo->exec("UPDATE ork_battlegame_field SET share_slug = 'abcdefghij012345' WHERE field_id = $id");
        $r = (new BattleGame())->remove($id, $this->o['admin'], 'Rules', 'field');
        $this->assertSame([0, 'removed'], [$r['Status'], $r['GameStatus']], json_encode($r));
        $this->assertSame(['removed', null], [$this->fieldRow($id)['status'], $this->fieldRow($id)['share_slug']]);
        $this->notFound($this->f()->get($id, $this->o['owner']), 'the owner');
        $this->notFound($this->f()->get($id, $this->o['outsider']));
        $this->assertSame(0, $this->f()->get($id, $this->o['admin'])['Status'], 'an admin reads a removed field');
        $this->assertTrue($this->f()->get($id, $this->o['admin'])['Field']['can_restore']);
        $this->notFound($this->f()->cloneField($id, $this->o['outsider'], 'player', $this->o['outsider']));
        $list = $this->f()->listFor((new BattleGame())->viewer($this->o['admin']), ['scope' => 'removed'], 0, 50);
        $this->assertContains($id, array_column($list['Rows'], 'id'));
        $this->assertSame(0, $this->f()->listFor((new BattleGame())->viewer($this->o['owner']), ['scope' => 'removed'])['Total']);
        $again = (new BattleGame())->restore($id, $this->o['admin'], 'field');
        $this->assertSame(0, $again['Status']);
        $this->assertSame([1, 'Only removed fields can be restored.'], [(new BattleGame())->restore($id, $this->o['admin'], 'field')['Status'], (new BattleGame())->restore($id, $this->o['admin'], 'field')['Error']]);
    }

    public function testAdminRestore(): void
    {
        $id = $this->shared('public');
        $this->assertSame(0, (new BattleGame())->remove($id, $this->o['admin'], 'Rules', 'field')['Status']);
        $this->notFound((new BattleGame())->restore($id, $this->o['kingOfficer'], 'field'), 'a removed field is not visible to officers');
        $r = (new BattleGame())->restore($id, $this->o['admin'], 'field');
        $this->assertSame([0, 'active'], [$r['Status'], $r['GameStatus']]);
        $this->assertSame('active', $this->fieldRow($id)['status']);
        $this->assertSame(1, (new BattleGame())->restore($id, $this->o['admin'], 'field')['Status'], 'not removed any more');
        $this->assertSame(0, $this->f()->get($id, $this->o['outsider'])['Status']);
    }

    public function testBadSubjectAndGameRowsStayApart(): void
    {
        $game = $this->completeGame($this->o['owner'], [], ['visibility' => 'park', 'scope_park_id' => $this->o['A'], 'scope_kingdom_id' => $this->o['K']]);
        $bg = new BattleGame();
        $this->assertSame([1, 'Not available.'], array_values(array_intersect_key($bg->unshare($game, $this->o['parkOfficer'], 'Reason', 'bogus'), ['Status' => 1, 'Error' => 1])));
        // A game id is not a field id: the field path never touches a game row.
        $fieldId = $this->shared('public');
        $r = $bg->unshare($fieldId + 100000, $this->o['kingOfficer'], 'Reason', 'field');
        $this->notFound($r);
        $this->assertNull($this->gameRow($game)['hold_by']);
    }
}
