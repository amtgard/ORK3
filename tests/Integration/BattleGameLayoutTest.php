<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Phase 6, Task 4: layout storage, pinning, site rules, roll-up and the hooks other classes call. */
final class BattleGameLayoutTest extends TestCase
{
    use BattleGameFieldFixture;

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFieldFixture();
    }

    private function l(): BattleGameLayout
    {
        return new BattleGameLayout();
    }

    private function f(): BattleGameField
    {
        return new BattleGameField();
    }

    private function viewerOf(int $uid): array
    {
        return (new BattleGame())->viewer($uid);
    }

    private function myGame(array $core = []): int
    {
        return $this->completeGame($this->o['owner'], $core);
    }

    private function base(string $doc = 'field-valid-rect', array $set = []): int
    {
        return $this->fieldRowInsert($this->o['owner'], $set, $doc);
    }

    private function layout(int $gameId, ?int $fieldId, string $kind = 'site'): int
    {
        $r = $this->l()->create($gameId, $this->o['owner'], 'BGLTEST layout', $kind, $fieldId, $fieldId === null ? ['w' => 12, 'h' => 8] : null, null);
        $this->assertSame(0, $r['Status'], json_encode($r));
        return $r['Id'];
    }

    private function row(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'battlegame_layout WHERE layout_id = ?');
        $st->execute([$id]);
        return array_map(static fn ($v) => $v === null ? null : (string) $v, $st->fetch(PDO::FETCH_ASSOC) ?: []);
    }

    private function docOf(int $id): array
    {
        return json_decode($this->row($id)['doc'], true);
    }

    /** The stored document with one marker added. */
    private function withMarker(int $id, array $marker): string
    {
        $d = $this->docOf($id);
        $d['layers'][2]['elements'][] = $marker;
        return json_encode($d);
    }

    private function marker(int $x, int $y, string $type = 'reeve', array $extra = []): array
    {
        return ['id' => 'm1', 'type' => $type, 'shape' => ['kind' => 'point', 'x' => $x, 'y' => $y]] + $extra;
    }

    private function rollUp(int $gameId): array
    {
        $st = $this->pdo->prepare('SELECT rule, layouts FROM ' . DB_PREFIX . 'battlegame_site_rule WHERE battlegame_id = ? ORDER BY rule');
        $st->execute([$gameId]);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function layoutCount(int $gameId): int
    {
        return (int) $this->pdo->query('SELECT layout_count FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . $gameId)->fetchColumn();
    }

    // ------------------------------------------------------------------ create

    public function testCreateOnAViewableBasePinsItsCurrentVersion(): void
    {
        $g = $this->myGame();
        $f = $this->base();
        $id = $this->layout($g, $f);
        $row = $this->row($id);
        $this->assertSame([(string) $f, '1', '20', '14', '1', 'site', '1'], [$row['base_field_id'], $row['base_version'], $row['grid_w'], $row['grid_h'], $row['rev'], $row['kind'], (string) $this->layoutCount($g)]);
        $this->assertSame(['field_id' => $f, 'version' => 1], $this->docOf($id)['base']);
    }

    public function testCreateOnAHiddenBaseIsNotFound(): void
    {
        $g = $this->myGame();
        $theirs = $this->fieldRowInsert($this->o['outsider']);
        $r = $this->l()->create($g, $this->o['owner'], 'BGLTEST x', 'site', $theirs, null, null);
        $this->assertSame([1, 'Field not found.'], [$r['Status'], $r['Error']]);
    }

    public function testOnlyTheOwnerCreatesAndStrangersSeeNothing(): void
    {
        $g = $this->myGame();
        $r = $this->l()->create($g, $this->o['outsider'], 'BGLTEST x', 'site', null, ['w' => 10, 'h' => 10], null);
        $this->assertSame([1, 'Game not found.'], [$r['Status'], $r['Error']]);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame SET visibility = 'public' WHERE battlegame_id = $g");
        $r = $this->l()->create($g, $this->o['outsider'], 'BGLTEST x', 'site', null, ['w' => 10, 'h' => 10], null);
        $this->assertSame(3, $r['Status']);
    }

    public function testASeventhLayoutAndASecondGenericAreRefused(): void
    {
        $g = $this->myGame();
        $this->layout($g, null, 'generic');
        $r = $this->l()->create($g, $this->o['owner'], 'BGLTEST again', 'generic', null, ['w' => 10, 'h' => 10], null);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('This game already has a map with no field.', $r['Error']);
        for ($i = 0; $i < 5; $i++) {
            $this->layout($g, null);
        }
        $r = $this->l()->create($g, $this->o['owner'], 'BGLTEST seventh', 'site', null, ['w' => 10, 'h' => 10], null);
        $this->assertSame(1, $r['Status']);
        $this->assertSame(6, $this->layoutCount($g));
    }

    public function testFreeGridNeedsAGridInRange(): void
    {
        $g = $this->myGame();
        $r = $this->l()->create($g, $this->o['owner'], 'BGLTEST x', 'site', null, ['w' => 3, 'h' => 10], null);
        $this->assertSame(1, $r['Status']);
        $this->assertSame(0, $this->layoutCount($g));
    }

    // ------------------------------------------------------------------ save

    public function testSaveRefusesAMarkerInANoGoZoneAndStoresAGoodOne(): void
    {
        $g = $this->myGame();
        $f = $this->base('field-valid-l-shape');
        $id = $this->layout($g, $f);
        $bad = $this->l()->saveDoc($id, $this->o['owner'], $this->withMarker($id, $this->marker(3, 14)), 1);
        $this->assertSame(1, $bad['Status']);
        $this->assertContains('in_nogo layers[2].elements[0].shape', $bad['Errors']);
        $this->assertSame('1', $this->row($id)['rev']);
        $ok = $this->l()->saveDoc($id, $this->o['owner'], $this->withMarker($id, $this->marker(3, 4)), 1);
        $this->assertSame(0, $ok['Status'], json_encode($ok));
        $this->assertSame(2, $ok['Rev']);
        $this->assertSame('1', $this->row($id)['element_count']);
    }

    public function testStaleRevIsRefusedAndNothingIsWritten(): void
    {
        $g = $this->myGame();
        $id = $this->layout($g, $this->base());
        $raw = $this->withMarker($id, $this->marker(3, 4));
        $this->assertSame(0, $this->l()->saveDoc($id, $this->o['owner'], $raw, 1)['Status']);
        $before = $this->row($id)['doc'];
        $r = $this->l()->saveDoc($id, $this->o['owner'], $this->withMarker($id, $this->marker(5, 5, 'item')), 1);
        $this->assertSame([1, true], [$r['Status'], $r['Stale']]);
        $this->assertSame($before, $this->row($id)['doc']);
    }

    public function testBadReferencesAreRefused(): void
    {
        $g = $this->myGame();
        $id = $this->layout($g, $this->base());
        $r = $this->l()->saveDoc($id, $this->o['owner'], $this->withMarker($id, $this->marker(3, 4, 'spawn', ['team_id' => 999999])), 1);
        $this->assertContains('bad_team_ref layers[2].elements[0].team_id', $r['Errors']);
        $team = $this->child('teams', $g, ['name' => 'BGLTEST red']);
        $r = $this->l()->saveDoc($id, $this->o['owner'], $this->withMarker($id, $this->marker(3, 4, 'spawn', ['team_id' => $team])), 1);
        $this->assertSame(0, $r['Status'], json_encode($r));
    }

    /** Review game-wright-22: a marker linked to a staged objective is stored with the stage as its seq unless it names one. */
    public function testAMarkerOnAStagedObjectiveIsStoredWithTheStageAsItsSeq(): void
    {
        $g = $this->myGame();
        $id = $this->layout($g, $this->base());
        $staged = $this->child('objectives', $g, ['type' => 'capture_flag', 'role' => 'win', 'stage' => 3]);
        $plain  = $this->child('objectives', $g, ['type' => 'capture_flag', 'role' => 'win']);
        $r = $this->l()->saveDoc($id, $this->o['owner'], $this->withMarker($id, $this->marker(3, 4, 'objective', ['objective_id' => $staged])), 1);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame(3, $this->docOf($id)['layers'][2]['elements'][0]['seq']);
        $d = $this->docOf($id);
        $d['layers'][2]['elements'][0] = $this->marker(3, 4, 'objective', ['objective_id' => $staged, 'seq' => 1]);
        $this->assertSame(0, $this->l()->saveDoc($id, $this->o['owner'], json_encode($d), 2)['Status']);
        $this->assertSame(1, $this->docOf($id)['layers'][2]['elements'][0]['seq'], 'a seq of its own wins');
        $d['layers'][2]['elements'][0] = $this->marker(3, 4, 'objective', ['objective_id' => $plain]);
        $this->assertSame(0, $this->l()->saveDoc($id, $this->o['owner'], json_encode($d), 3)['Status']);
        $this->assertArrayNotHasKey('seq', $this->docOf($id)['layers'][2]['elements'][0], 'no stage, no seq');
    }

    public function testTheBaseCannotBeChangedBySave(): void
    {
        $g = $this->myGame();
        $id = $this->layout($g, $this->base());
        $d = $this->docOf($id);
        $d['base']['version'] = 5;
        $r = $this->l()->saveDoc($id, $this->o['owner'], json_encode($d), 1);
        $this->assertSame(1, $r['Status']);
        $this->assertContains('bad_base base', $r['Errors']);
    }

    // ------------------------------------------------------------------ versions and rebase

    public function testFieldSavePinnedByALayoutMakesANewVersionAndTheLayoutKeepsV1(): void
    {
        $g = $this->myGame();
        $f = $this->base();
        $id = $this->layout($g, $f);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame_field SET rev = 1 WHERE field_id = $f");
        $doc = $this->mapDoc();
        $doc['playable'] = array_slice($doc['playable'], 0, 5);
        $r = $this->f()->saveDoc($f, $this->o['owner'], json_encode($doc), 1);
        $this->assertSame([0, 2, true], [$r['Status'], $r['Version'], $r['Created']], json_encode($r));
        $list = $this->l()->listForGame($g, $this->viewerOf($this->o['owner']));
        $lay = $list['Layouts'][0];
        $this->assertSame(1, $lay['base']['version']);
        $this->assertSame($this->mapDoc()['playable'], $lay['base']['doc']['playable'], 'the layout still renders v1');
        $this->assertTrue($lay['base_newer']);
        $this->assertSame(2, $lay['base']['current_version']);
        $this->assertSame(1, $this->f()->get($f, $this->o['owner'])['Field']['pinned_by']);

        // Dismissing hides the notice.
        $this->assertSame(0, $this->l()->dismissRebase($id, $this->o['owner'])['Status']);
        $lay = $this->l()->listForGame($g, $this->viewerOf($this->o['owner']))['Layouts'][0];
        $this->assertFalse($lay['base_newer']);
    }

    public function testPreviewRebaseWritesNothing(): void
    {
        $g = $this->myGame();
        $f = $this->base();
        $id = $this->layout($g, $f);
        $this->assertSame(0, $this->l()->saveDoc($id, $this->o['owner'], $this->withMarker($id, $this->marker(15, 10, 'team_start')), 1)['Status']);   // a reeve marker may stand on context ground, a team start may not
        $doc = $this->mapDoc();
        $doc['playable'] = array_map(static fn ($r) => [$r[0], $r[1], 9], $doc['playable']);   // the right half goes
        $this->assertSame(0, $this->f()->saveDoc($f, $this->o['owner'], json_encode($doc), 1)['Status']);
        $before = $this->row($id);
        $p = $this->l()->previewRebase($id, $this->o['owner'], 2);
        $this->assertSame(0, $p['Status'], json_encode($p));
        $this->assertContains('outside_playable layers[2].elements[0].shape', $p['Errors']);
        // The review draws the new base next to the old one, so the preview carries the new version's drawing.
        $this->assertSame($doc['playable'], $p['NewBase']['playable']);
        $this->assertSame($this->mapDoc()['grid'], $p['NewBase']['grid']);
        $after = $this->row($id);
        $this->assertSame([$before['rev'], $before['updated_at'], $before['base_version'], $before['doc']], [$after['rev'], $after['updated_at'], $after['base_version'], $after['doc']]);
    }

    public function testRebaseMovesThePinAndRefusesADifferentGrid(): void
    {
        $g = $this->myGame();
        $f = $this->base();
        $id = $this->layout($g, $f);
        $this->assertSame(0, $this->f()->saveDoc($f, $this->o['owner'], $this->mapRaw(), 1)['Status']);
        $d = $this->docOf($id);
        $d['base']['version'] = 2;
        $r = $this->l()->rebase($id, $this->o['owner'], 2, json_encode($d), 1);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame('2', $this->row($id)['base_version']);
        $this->assertSame('2', $this->row($id)['rev']);
        // A bigger drawing on v3 has another grid.
        $big = $this->mapDoc('field-valid-l-shape');
        $this->assertSame(0, $this->f()->saveDoc($f, $this->o['owner'], json_encode($big), 2)['Status']);
        $r = $this->l()->rebase($id, $this->o['owner'], 3, json_encode($d), 2);
        $this->assertSame(1, $r['Status']);
        $this->assertContains('grid_mismatch grid', $r['Errors']);
    }

    // ------------------------------------------------------------------ visibility of the base

    public function testAViewerGetsTheBaseDrawingButNotItsNameWhenTheFieldIsPrivate(): void
    {
        $g = $this->myGame(['visibility' => 'public']);
        $f = $this->base();
        $this->layout($g, $f);
        $out = $this->l()->listForGame($g, $this->viewerOf($this->o['outsider']));
        $this->assertSame(0, $out['Status']);
        $b = $out['Layouts'][0]['base'];
        $this->assertFalse($b['can_view']);
        $this->assertArrayNotHasKey('name', $b);
        $this->assertNotNull($b['doc']);
        // The owner sees the name.
        $b = $this->l()->listForGame($g, $this->viewerOf($this->o['owner']))['Layouts'][0]['base'];
        $this->assertTrue($b['can_view']);
        $this->assertArrayHasKey('name', $b);
        // A deleted field reads the same for the viewer.
        $this->assertSame(0, $this->f()->delete($f, $this->o['owner'])['Status']);
        $b = $this->l()->listForGame($g, $this->viewerOf($this->o['owner']))['Layouts'][0]['base'];
        $this->assertFalse($b['can_view']);
        $this->assertNotNull($b['doc']);
    }

    /** Review gatekeeper-01: a removed field, or one held where the viewer cannot release it, is never drawn under a layout. */
    public function testRemovedAndHeldFieldsAreWithheldFromReaders(): void
    {
        $g = $this->myGame(['visibility' => 'public']);
        $f = $this->base();
        $this->layout($g, $f);
        $outsider = $this->viewerOf($this->o['outsider']);
        $this->assertNotNull($this->l()->listForGame($g, $outsider)['Layouts'][0]['base']['doc']);
        // Held by an admin: an outsider and the owner (who cannot release it) get a blank grid.
        $this->pdo->exec("UPDATE ork_battlegame_field SET hold_by = " . (int) $this->o['owner'] . ", hold_level = 'admin', hold_at = NOW() WHERE field_id = $f");
        foreach (['outsider', 'owner'] as $who) {
            $b = $this->l()->listForGame($g, $this->viewerOf($this->o[$who]))['Layouts'][0]['base'];
            $this->assertNull($b['doc'], $who . ' held');
            $this->assertTrue($b['withheld']);
            $this->assertSame(['w' => 20, 'h' => 14], $b['grid'], 'the grid size stays so the layout still draws');
        }
        // Removed by a moderator.
        $this->pdo->exec("UPDATE ork_battlegame_field SET hold_by = NULL, hold_level = NULL, hold_at = NULL, status = 'removed' WHERE field_id = $f");
        $b = $this->l()->listForGame($g, $outsider)['Layouts'][0]['base'];
        $this->assertNull($b['doc']);
        $this->assertTrue($b['withheld']);
    }

    /** Review domain-engineer-04: the acknowledgements name a player and go to editors only. */
    public function testAcksReachEditorsOnly(): void
    {
        $g = $this->myGame(['visibility' => 'public']);
        $f = $this->base();
        $id = $this->layout($g, $f);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame_layout SET acks = '[{\"rule\":\"no_siege\",\"sig\":\"|\",\"by\":" . (int) $this->o['owner'] . ",\"at\":\"x\"}]' WHERE layout_id = $id");
        $this->assertCount(1, $this->l()->listForGame($g, $this->viewerOf($this->o['owner']))['Layouts'][0]['acks']);
        $this->assertSame([], $this->l()->listForGame($g, $this->viewerOf($this->o['outsider']))['Layouts'][0]['acks']);
        $this->assertSame([], $this->l()->listForGame($g, $this->bg()->viewer(0))['Layouts'][0]['acks'], 'signed out');
    }

    /** Review gatekeeper-02: the pinned field's labels and names are checked before they travel with a shared game. */
    public function testPinnedFieldTextIsCheckedWhenAGameIsSharedOrSaved(): void
    {
        $dirty = $this->mapDoc();
        $dirty['labels'] = [['id' => 'fl1', 'text' => 'Fuck pit', 'at' => [2.5, 2.5], 'size' => 'm', 'rot' => 0]];
        $f = $this->base();
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame_field_version SET doc = '" . str_replace("'", "''", json_encode($dirty)) . "' WHERE field_id = $f");
        $g = $this->myGame();
        $id = $this->layout($g, $f);
        $r = $this->bg()->setVisibility($g, $this->o['owner'], 'public');
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], json_encode($r));
        $this->assertArrayHasKey('layouts.' . $id . '.base.labels.0.text', $r['Errors']);
        $this->assertSame('private', $this->gameRow($g)['visibility']);
        // On a game that is already shared, saving a layout pinned to such a field is refused too.
        $pub = $this->myGame(['visibility' => 'public']);
        $clean = $this->base();
        $lid = $this->layout($pub, $clean);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame_field_version SET doc = '" . str_replace("'", "''", json_encode($dirty)) . "' WHERE field_id = $clean");
        $d = $this->docOf($lid);
        $r = $this->l()->saveDoc($lid, $this->o['owner'], json_encode($d), 1);
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], json_encode($r));
        $this->assertArrayHasKey('base.labels.0.text', $r['Errors']);
    }

    /** Phase 6 review I1: a copied layout pinned to somebody else's private field leaks neither its name nor its rule texts. */
    public function testACopiedLayoutOnAPrivateFieldHidesTheFieldNameAndRuleTexts(): void
    {
        $g = $this->myGame(['visibility' => 'public', 'projectiles' => 'required']);
        $f = $this->fieldRowInsert($this->o['owner'], ['name' => 'BGLTEST SecretName']);
        $r = $this->f()->setRules($f, $this->o['owner'], [
            ['rule' => 'no_projectiles', 'note' => 'gate code 4321'], ['rule' => 'other', 'value_text' => 'secret lot B'], ['rule' => 'max_players', 'value_int' => 40],
        ]);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->layout($g, $f);
        $copy = $this->bg()->copy($g, $this->o['outsider']);
        $this->assertSame(0, $copy['Status'], json_encode($copy));
        $this->trackGame($copy['Id']);
        $lid = (int) $this->pdo->query('SELECT layout_id FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . $copy['Id'])->fetchColumn();
        $this->assertGreaterThan(0, $lid);
        $secrets = ['SecretName', 'gate code', '4321', 'secret lot'];
        $leaks = static function ($v) use ($secrets): array {
            $json = json_encode($v);
            return array_values(array_filter($secrets, static fn ($s) => stripos($json, $s) !== false));
        };
        $ctx = $this->l()->editorContext($lid, $this->o['outsider']);
        $this->assertSame([], $leaks($ctx), 'editorContext');
        $this->assertNull($ctx['site']['name']);
        $this->assertSame(['max_players', 'no_projectiles', 'other'], array_column($ctx['site']['rules'], 'rule'), 'keys and values still reach the editor');
        $this->assertSame(40, $ctx['site']['rules'][0]['value_int']);
        $this->assertNotEmpty($ctx['conflicts']);
        $this->assertSame([], $leaks($ctx['conflicts']), 'conflicts');
        // The owner of the field still sees everything.
        $own = $this->l()->editorContext($this->layout($g, $f), $this->o['owner']);
        $this->assertSame('BGLTEST SecretName', $own['site']['name']);
        $this->assertSame('gate code 4321', $own['site']['rules'][1]['note']);
        // A save blocked by the conflict names no field either.
        $d = $this->docOf($lid);
        $d['layers'][2]['elements'][] = $this->marker(3, 4);
        $save = $this->l()->saveDoc($lid, $this->o['outsider'], json_encode($d), 1);
        $this->assertSame(1, $save['Status'], json_encode($save));
        $this->assertNotEmpty($save['Conflicts']);
        $this->assertSame([], $leaks($save), 'layout_save');
        // And so does a rebase preview (which refuses outright).
        $this->assertSame([], $leaks($this->l()->previewRebase($lid, $this->o['outsider'], 1)), 'preview');
    }

    /** Phase 7 review M7: the pinned drawing of a field the viewer cannot see ships without its notes (names and labels are drawn, so they stay). */
    public function testTheListStripsNotesFromABaseDrawingTheViewerCannotSee(): void
    {
        $g = $this->myGame(['visibility' => 'public']);
        $f = $this->fieldRowInsert($this->o['owner'], ['name' => 'BGLTEST SecretName', 'grid_w' => 24, 'grid_h' => 16], 'field-valid-l-shape');
        $doc = json_decode((string) $this->pdo->query('SELECT doc FROM ' . DB_PREFIX . 'battlegame_field_version WHERE field_id = ' . $f . ' AND version = 1')->fetchColumn(), true);
        $doc['layers'][1]['elements'][0]['note'] = 'Lockbox code 9911';
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'battlegame_field_version SET doc = ? WHERE field_id = ? AND version = 1')->execute([json_encode($doc), $f]);
        $this->layout($g, $f);
        $notes = ['Cars. Stay out.', 'Lockbox code 9911'];
        $out = $this->l()->listForGame($g, $this->viewerOf($this->o['outsider']));
        $this->assertSame(0, $out['Status'], json_encode($out));
        $base = $out['Layouts'][0]['base'];
        $this->assertFalse($base['can_view']);
        $json = json_encode($base);
        foreach ($notes as $n) {
            $this->assertStringNotContainsString($n, $json, 'note shipped to a viewer who cannot see the field');
        }
        $this->assertStringNotContainsString('SecretName', $json);
        $this->assertSame('Parking lot', $base['doc']['nogo'][0]['name'], 'drawn names stay');
        $this->assertSame('Chain fence', $base['doc']['layers'][1]['elements'][1]['name']);
        // The field's manager still gets the notes.
        $own = json_encode($this->l()->listForGame($g, $this->viewerOf($this->o['owner']))['Layouts'][0]['base']);
        foreach ($notes as $n) {
            $this->assertStringContainsString($n, $own);
        }
    }

    /** Phase 6 review M3: layout text of a shared game goes through the profanity filter (name, labels, element names, notes, rename). */
    public function testLayoutTextOfASharedGameIsCheckedForProfanity(): void
    {
        $bad = 'Fuck pit';
        $priv = $this->myGame();
        $pub = $this->myGame(['visibility' => 'public']);
        $linked = $this->myGame(['share_slug' => 'bgltest' . substr(md5((string) $priv), 0, 9)]);
        // Private drafts are not checked.
        $this->assertSame(0, $this->l()->create($priv, $this->o['owner'], $bad, 'site', null, ['w' => 12, 'h' => 8], null)['Status']);
        // Create.
        $r = $this->l()->create($pub, $this->o['owner'], $bad, 'site', null, ['w' => 12, 'h' => 8], null);
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']]);
        $this->assertSame(0, $this->layoutCount($pub));
        $r = $this->l()->create($linked, $this->o['owner'], $bad, 'site', null, ['w' => 12, 'h' => 8], null);
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], 'a game with a share link counts as shared');
        // Save: label text, element name and note.
        $id = $this->layout($pub, null);
        $d = $this->docOf($id);
        $variants = [
            function (array $d) use ($bad) {
                $d['labels'] = [['id' => 'l1', 'text' => $bad, 'at' => [2.5, 2.5], 'size' => 'm', 'rot' => 0]];
                return $d;
            },
            function (array $d) use ($bad) {
                $d['layers'][2]['elements'][] = $this->marker(3, 4) + ['name' => $bad];
                return $d;
            },
            function (array $d) use ($bad) {
                $d['layers'][2]['elements'][] = $this->marker(3, 4) + ['note' => $bad];
                return $d;
            },
        ];
        foreach ($variants as $i => $mk) {
            $r = $this->l()->saveDoc($id, $this->o['owner'], json_encode($mk($d)), 1);
            $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], 'variant ' . $i . ' ' . json_encode($r));
            $this->assertSame('1', $this->row($id)['rev']);
        }
        $ok = $d;
        $ok['layers'][2]['elements'][] = $this->marker(3, 4) + ['name' => 'Fine pit'];
        $this->assertSame(0, $this->l()->saveDoc($id, $this->o['owner'], json_encode($ok), 1)['Status']);
        // Rename.
        $r = $this->l()->rename($id, $this->o['owner'], 'Fuck layout');
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']]);
        $this->assertSame('BGLTEST layout', $this->row($id)['name']);
        $pl = $this->layout($priv, null);
        $this->assertSame(0, $this->l()->rename($pl, $this->o['owner'], 'Fuck layout')['Status'], 'private games are not checked');
    }

    /** Phase 7 review M8: a private game's layout text gets the profanity check when the game is later shared (visibility or link). */
    public function testSharingAPrivateGameChecksItsLayoutText(): void
    {
        $bad = 'Fuck pit';
        $g = $this->myGame(['summary' => 'BGLTEST one line', 'rules_md' => 'BGLTEST rules']);   // what a link needs, so the text check is reached
        $id = $this->layout($g, null);
        $d = $this->docOf($id);
        $d['labels'] = [['id' => 'l1', 'text' => $bad, 'at' => [2.5, 2.5], 'size' => 'm', 'rot' => 0]];
        $this->assertSame(0, $this->l()->saveDoc($id, $this->o['owner'], json_encode($d), 1)['Status'], 'a private draft may hold anything');
        $bg = new BattleGame();
        $r = $bg->setVisibility($g, $this->o['owner'], 'public');
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], json_encode($r));
        $this->assertSame('private', $this->gameRow($g)['visibility']);
        $r = $bg->setShareLink($g, $this->o['owner'], 'on');
        $this->assertSame([1, ProfanityFilter::ERROR_MESSAGE], [$r['Status'], $r['Error']], json_encode($r));
        $this->assertNull($this->gameRow($g)['share_slug']);
        // The layout's own name counts too.
        $d['labels'] = [];
        $this->assertSame(0, $this->l()->saveDoc($id, $this->o['owner'], json_encode($d), 2)['Status']);
        $this->assertSame(0, $this->l()->rename($id, $this->o['owner'], 'Fuck layout')['Status']);
        $this->assertSame(1, $bg->setVisibility($g, $this->o['owner'], 'public')['Status']);
        $this->assertSame(0, $this->l()->rename($id, $this->o['owner'], 'Fine layout')['Status']);
        $ok = $bg->setVisibility($g, $this->o['owner'], 'public');
        $this->assertSame(0, $ok['Status'], json_encode($ok));
    }

    public function testAHiddenGameListsNothing(): void
    {
        $g = $this->myGame();
        $r = $this->l()->listForGame($g, $this->viewerOf($this->o['outsider']));
        $this->assertSame([1, 'Game not found.'], [$r['Status'], $r['Error']]);
    }

    // ------------------------------------------------------------------ site rules

    private function noArchery(int $f, array $more = []): void
    {
        $r = $this->f()->setRules($f, $this->o['owner'], array_merge([['rule' => 'no_projectiles']], $more));
        $this->assertSame(0, $r['Status'], json_encode($r));
    }

    public function testASiteConflictBlocksSaveUntilAcknowledged(): void
    {
        $g = $this->myGame(['projectiles' => 'required']);
        $f = $this->base();
        $this->noArchery($f);
        $created = $this->l()->create($g, $this->o['owner'], 'BGLTEST site', 'site', $f, null, null);
        $this->assertSame(0, $created['Status']);
        $id = $created['Id'];
        $this->assertSame('conflict', $created['Conflicts'][0]['level']);
        $this->assertSame('no_projectiles', $this->row($id)['site_rules']);
        $this->assertSame(['no_projectiles' => 1], array_map('intval', $this->rollUp($g)));
        $raw = $this->withMarker($id, $this->marker(3, 4));
        $r = $this->l()->saveDoc($id, $this->o['owner'], $raw, 1);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('no_projectiles', $r['Conflicts'][0]['rule']);
        $this->assertSame('1', $this->row($id)['rev']);

        $a = $this->l()->ack($id, $this->o['owner'], 'no_projectiles', true);
        $this->assertSame(0, $a['Status'], json_encode($a));
        $this->assertSame('no_projectiles', $a['Acks'][0]['rule']);
        $this->assertSame(0, $this->l()->saveDoc($id, $this->o['owner'], $raw, 1)['Status']);

        // Changing only the note keeps the ack; the layout does not need review.
        $this->noArchery($f, []);
        $this->assertSame('no_projectiles', json_decode($this->row($id)['acks'], true)[0]['rule']);
        $this->assertSame('0', $this->row($id)['needs_review']);
    }

    /** Phase 6 review N2: the last acknowledgement clears "needs review" (unless a marker is still unassigned). */
    public function testTheLastAcknowledgementClearsNeedsReview(): void
    {
        $g = $this->myGame(['projectiles' => 'required']);
        $f = $this->base();
        $this->noArchery($f);
        $id = $this->layout($g, $f);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame_layout SET needs_review = 1 WHERE layout_id = $id");
        $this->assertSame(0, $this->l()->ack($id, $this->o['owner'], 'no_projectiles', true)['Status']);
        $this->assertSame('0', $this->row($id)['needs_review']);
        // An unassigned spawn keeps it flagged.
        $this->assertSame(0, $this->l()->ack($id, $this->o['owner'], 'no_projectiles', false)['Status']);
        $d = $this->docOf($id);
        $d['layers'][2]['elements'][] = $this->marker(3, 4, 'spawn');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'battlegame_layout SET needs_review = 1, doc = ? WHERE layout_id = ' . $id)->execute([json_encode($d)]);
        $this->assertSame(0, $this->l()->ack($id, $this->o['owner'], 'no_projectiles', true)['Status']);
        $this->assertSame('1', $this->row($id)['needs_review']);
    }

    public function testAckOnlyForARealConflictAndOwnerOnly(): void
    {
        $g = $this->myGame(['projectiles' => 'none']);
        $f = $this->base();
        $this->noArchery($f);
        $id = $this->layout($g, $f);
        $r = $this->l()->ack($id, $this->o['owner'], 'no_projectiles', true);
        $this->assertSame(1, $r['Status']);
        $r = $this->l()->ack($id, $this->o['outsider'], 'no_projectiles', true);
        $this->assertNotSame(0, $r['Status']);
    }

    public function testChangingMaxPlayersDropsItsAck(): void
    {
        $g = $this->myGame(['total_min' => 20, 'total_max' => 30]);
        $f = $this->base();
        $this->assertSame(0, $this->f()->setRules($f, $this->o['owner'], [['rule' => 'max_players', 'value_int' => 16]])['Status']);
        $id = $this->layout($g, $f);
        $this->assertSame(0, $this->l()->ack($id, $this->o['owner'], 'max_players', true)['Status']);
        $this->assertCount(1, json_decode($this->row($id)['acks'], true));
        $this->assertSame(0, $this->f()->setRules($f, $this->o['owner'], [['rule' => 'max_players', 'value_int' => 20]])['Status']);
        $this->assertSame([], json_decode($this->row($id)['acks'], true));
        // total_min 20 is not above 20, so no conflict now; the adjust note remains.
        $this->assertSame('0', $this->row($id)['needs_review']);
    }

    public function testSetRulesRefreshesSnapshotsRollUpAndReview(): void
    {
        $g = $this->myGame(['projectiles' => 'required']);
        $f = $this->base();
        $id = $this->layout($g, $f);
        $this->assertSame('', $this->row($id)['site_rules']);
        $this->assertSame([], $this->rollUp($g));
        $r = $this->f()->setRules($f, $this->o['owner'], [['rule' => 'no_projectiles'], ['rule' => 'quiet_hours', 'value_text' => 'after 9']]);
        $this->assertSame([0, 1, 1], [$r['Status'], $r['LayoutsAffected'], $r['NewConflicts']], json_encode($r));
        $row = $this->row($id);
        $this->assertSame(['no_projectiles,quiet_hours', '1'], [$row['site_rules'], $row['needs_review']]);
        $this->assertSame(['no_projectiles' => 1, 'quiet_hours' => 1], array_map('intval', $this->rollUp($g)));
        $this->assertSame(0, $this->f()->setRules($f, $this->o['owner'], [])['Status']);
        $this->assertSame([], $this->rollUp($g));
        $this->assertSame('', $this->row($id)['site_rules']);
    }

    public function testSiteNotesCountLayoutsPerRestrictedSwitch(): void
    {
        $g = $this->myGame();
        $f = $this->base();
        $this->noArchery($f);
        $this->layout($g, $f);
        $this->layout($g, $f);
        $this->layout($g, null);
        $this->assertSame(['projectiles' => 2], $this->l()->siteNotesForGame($g));
    }

    public function testSuitabilityChangeMarksConflictingLayouts(): void
    {
        $g = $this->myGame(['projectiles' => 'none']);
        $f = $this->base();
        $this->noArchery($f);
        $id = $this->layout($g, $f);
        $this->assertSame([], $this->l()->onGameSuitabilityChanged($g));
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame SET projectiles = 'required' WHERE battlegame_id = $g");
        $this->assertSame([$id], $this->l()->onGameSuitabilityChanged($g));
        $this->assertSame('1', $this->row($id)['needs_review']);
        $this->assertSame([$id], $this->l()->onGameSuitabilityChanged($g), 'already marked layouts in conflict are still named (review N3)');
    }

    // ------------------------------------------------------------------ delete, rename, reorder

    public function testDeleteUpdatesCountAndRollUp(): void
    {
        $g = $this->myGame();
        $f = $this->base();
        $this->noArchery($f);
        $a = $this->layout($g, $f);
        $b = $this->layout($g, null);
        $this->assertSame([2, ['no_projectiles' => 1]], [$this->layoutCount($g), array_map('intval', $this->rollUp($g))]);
        $this->assertSame(0, $this->l()->delete($a, $this->o['owner'])['Status']);
        $this->assertSame([1, []], [$this->layoutCount($g), $this->rollUp($g)]);
        $this->assertNull($this->l()->getRow($a));
        $this->assertNotNull($this->l()->getRow($b));
    }

    public function testRenameAndReorder(): void
    {
        $g = $this->myGame();
        $a = $this->layout($g, null);
        $b = $this->layout($g, null);
        $this->assertSame(0, $this->l()->rename($a, $this->o['owner'], "  Big\tmap  ")['Status']);
        $this->assertSame('Big map', $this->row($a)['name']);
        $this->assertSame(1, $this->l()->rename($a, $this->o['owner'], '   ')['Status']);
        $this->assertSame(1, $this->l()->reorder($g, $this->o['owner'], [$a])['Status']);
        $this->assertSame(0, $this->l()->reorder($g, $this->o['owner'], [$b, $a])['Status']);
        $ids = array_column($this->l()->listForGame($g, $this->viewerOf($this->o['owner']))['Layouts'], 'id');
        $this->assertSame([$b, $a], $ids);
    }

    // ------------------------------------------------------------------ hooks

    public function testGameRowsDeletedClearReferencesAndBumpRev(): void
    {
        $g = $this->myGame();
        $team = $this->child('teams', $g, ['name' => 'BGLTEST red']);
        $id = $this->layout($g, $this->base());
        $this->assertSame(0, $this->l()->saveDoc($id, $this->o['owner'], $this->withMarker($id, $this->marker(3, 4, 'spawn', ['team_id' => $team])), 1)['Status']);
        $this->assertSame(0, $this->l()->onGameRowsDeleted($g, []));
        $this->assertSame(1, $this->l()->onGameRowsDeleted($g, ['team' => [$team], 'objective' => [], 'zone' => []]));
        $row = $this->row($id);
        $this->assertSame(['1', '3'], [$row['needs_review'], $row['rev']]);
        $this->assertStringNotContainsString('team_id', $row['doc']);
    }

    public function testCopyForGameKeepsPinsDropsAcksAndRemapsRefs(): void
    {
        $g = $this->myGame(['projectiles' => 'required']);
        $team = $this->child('teams', $g, ['name' => 'BGLTEST red']);
        $f = $this->base();
        $this->noArchery($f);
        $id = $this->layout($g, $f);
        $this->l()->ack($id, $this->o['owner'], 'no_projectiles', true);
        $this->assertSame(0, $this->l()->saveDoc($id, $this->o['owner'], $this->withMarker($id, $this->marker(3, 4, 'spawn', ['team_id' => $team])), 1)['Status']);
        $copy = $this->myGame(['projectiles' => 'required']);
        $newTeam = $this->child('teams', $copy, ['name' => 'BGLTEST red']);
        $this->assertTrue($this->l()->copyForGame($g, $copy, ['team' => [$team => $newTeam], 'objective' => [], 'zone' => []]));
        $rows = array_map(static fn ($r) => array_map(static fn ($v) => $v === null ? null : (string) $v, $r), $this->pdo->query('SELECT * FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . $copy)->fetchAll(PDO::FETCH_ASSOC));
        $this->assertCount(1, $rows);
        $r = $rows[0];
        $this->assertSame([(string) $f, '1', 'no_projectiles', '[]', '1'], [$r['base_field_id'], $r['base_version'], $r['site_rules'], $r['acks'], $r['rev']]);
        $this->assertSame('1', $r['needs_review'], 'the ack was not carried, so the conflict needs a look');
        $this->assertStringContainsString('"team_id":' . $newTeam, $r['doc']);
        $this->assertSame(1, $this->layoutCount($copy));
        $this->assertSame(['no_projectiles' => 1], array_map('intval', $this->rollUp($copy)));
    }

    public function testRecomputeRollUpIsAnUpsertNotADeleteAll(): void
    {
        $g = $this->myGame();
        $f = $this->base();
        $this->noArchery($f);
        $this->layout($g, $f);
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "battlegame_site_rule (battlegame_id, rule, layouts) VALUES ($g, 'no_siege', 3)");
        $this->assertTrue($this->l()->recomputeRollUp($g));
        $this->assertSame(['no_projectiles' => 1], array_map('intval', $this->rollUp($g)));
    }

    // ------------------------------------------------------------------ core integration (Task 5)

    private function bg(): BattleGame
    {
        return new BattleGame();
    }

    /** The shape update() takes, from a get() payload. */
    private function docFor(int $gameId): array
    {
        $g = $this->bg()->get($gameId, $this->o['owner'])['Game'];
        $doc = ['core' => $g['core']];
        foreach (['modes', 'purposes', 'tags', 'teams', 'roles', 'objectives', 'restrictions', 'props', 'variants', 'credits', 'objects', 'zones', 'staff'] as $l) {
            $doc[$l] = $g[$l];
        }
        return $doc;
    }

    public function testUpdateDeletingATeamClearsReferencesInEveryLayout(): void
    {
        $g = $this->myGame();
        $t1 = $this->child('teams', $g, ['name' => 'BGLTEST one']);
        $t2 = $this->child('teams', $g, ['name' => 'BGLTEST two', 'sort' => 1]);
        $f = $this->base();
        $a = $this->layout($g, $f);
        $b = $this->layout($g, null);
        $d = $this->docOf($a);
        $d['layers'][2]['elements'] = [$this->marker(3, 4, 'spawn', ['team_id' => $t1]), ['id' => 'm2', 'type' => 'spawn', 'team_id' => $t1, 'shape' => ['kind' => 'point', 'x' => 5, 'y' => 4]]];
        $this->assertSame(0, $this->l()->saveDoc($a, $this->o['owner'], json_encode($d), 1)['Status']);
        $d = $this->docOf($b);
        $d['layers'][2]['elements'] = [['id' => 'm1', 'type' => 'team_start', 'team_id' => $t1, 'shape' => ['kind' => 'point', 'x' => 1, 'y' => 1]], ['id' => 'm2', 'type' => 'team_start', 'team_id' => $t2, 'shape' => ['kind' => 'point', 'x' => 2, 'y' => 2]]];
        $this->assertSame(0, $this->l()->saveDoc($b, $this->o['owner'], json_encode($d), 1)['Status']);

        // Renaming a team clears nothing.
        $doc = $this->docFor($g);
        $doc['teams'][0]['name'] = 'BGLTEST renamed';
        $r = $this->bg()->update($g, $this->o['owner'], $doc, 1);
        $this->assertSame([0, 0], [$r['Status'], $r['LayoutRefsCleared']], json_encode($r));
        $this->assertSame('0', $this->row($a)['needs_review']);

        // Deleting team one clears three references and keeps the positions.
        $doc = $this->docFor($g);
        $doc['teams'] = [$doc['teams'][1]];
        $r = $this->bg()->update($g, $this->o['owner'], $doc, 2);
        $this->assertSame([0, 3, []], [$r['Status'], $r['LayoutRefsCleared'], $r['LayoutsNeedingReview']], json_encode($r));
        foreach ([$a, $b] as $id) {
            $this->assertSame('1', $this->row($id)['needs_review']);
        }
        $after = $this->docOf($a)['layers'][2]['elements'];
        $this->assertSame([[3, 4], [5, 4]], array_map(static fn ($e) => [$e['shape']['x'], $e['shape']['y']], $after));
        $this->assertStringNotContainsString('team_id', $this->row($a)['doc']);
        $this->assertStringContainsString('"team_id":' . $t2, $this->row($b)['doc']);
    }

    public function testUpdateChangingSuitabilityNamesTheLayoutsToReview(): void
    {
        $g = $this->myGame(['siege' => 'none']);
        $f = $this->base();
        $this->assertSame(0, $this->f()->setRules($f, $this->o['owner'], [['rule' => 'no_siege']])['Status']);
        $id = $this->layout($g, $f);
        $doc = $this->docFor($g);
        $doc['core']['summary'] = 'BGLTEST changed words only';
        $r = $this->bg()->update($g, $this->o['owner'], $doc, 1);
        $this->assertSame([0, []], [$r['Status'], $r['LayoutsNeedingReview']]);
        $doc = $this->docFor($g);
        $doc['core']['siege'] = 'required';
        $r = $this->bg()->update($g, $this->o['owner'], $doc, 2);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame([['id' => $id, 'name' => 'BGLTEST layout']], $r['LayoutsNeedingReview']);
        $this->assertSame('1', $this->row($id)['needs_review']);
    }

    /** Runs $fn with a trigger that makes every UPDATE of a layout row that sets needs_review = 1 fail. Always removes it. */
    private function withFailingReviewMark(callable $fn)
    {
        $p = DB_PREFIX;
        $this->pdo->exec("DROP TRIGGER IF EXISTS bgltest_no_review");
        $this->pdo->exec("CREATE TRIGGER bgltest_no_review BEFORE UPDATE ON {$p}battlegame_layout FOR EACH ROW BEGIN IF NEW.needs_review = 1 AND OLD.needs_review = 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bgltest'; END IF; END");
        try {
            return $fn();
        } finally {
            $this->pdo->exec("DROP TRIGGER IF EXISTS bgltest_no_review");
        }
    }

    /** Phase 6 review M2: a failed needs_review UPDATE aborts the game save instead of being skipped. */
    public function testAFailedReviewMarkAbortsTheGameUpdate(): void
    {
        $g = $this->myGame(['siege' => 'none']);
        $f = $this->base();
        $this->assertSame(0, $this->f()->setRules($f, $this->o['owner'], [['rule' => 'no_siege']])['Status']);
        $id = $this->layout($g, $f);
        $doc = $this->docFor($g);
        $doc['core']['siege'] = 'required';
        $r = $this->withFailingReviewMark(fn () => $this->bg()->update($g, $this->o['owner'], $doc, 1));
        $this->assertSame(1, $r['Status'], json_encode($r));
        $this->assertSame('Could not save the game.', $r['Error']);
        $this->assertSame('none', $this->gameRow($g)['siege'], 'the game save rolled back');
        $this->assertSame('0', $this->row($id)['needs_review']);
        // Without the fault the same save goes through and names the layout.
        $r = $this->bg()->update($g, $this->o['owner'], $doc, 1);
        $this->assertSame([0, [['id' => $id, 'name' => 'BGLTEST layout']]], [$r['Status'], $r['LayoutsNeedingReview']]);
    }

    /** Phase 6 review N3: layouts already flagged are still named when they are in conflict. */
    public function testAlreadyFlaggedLayoutsInConflictAreStillNamed(): void
    {
        $g = $this->myGame(['siege' => 'none']);
        $f = $this->base();
        $this->assertSame(0, $this->f()->setRules($f, $this->o['owner'], [['rule' => 'no_siege']])['Status']);
        $id = $this->layout($g, $f);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame_layout SET needs_review = 1 WHERE layout_id = $id");
        $doc = $this->docFor($g);
        $doc['core']['siege'] = 'required';
        $r = $this->bg()->update($g, $this->o['owner'], $doc, 1);
        $this->assertSame([['id' => $id, 'name' => 'BGLTEST layout']], $r['LayoutsNeedingReview']);
    }

    /** Phase 6 review M4(a): when the layout reference rewrite fails, the game update's child rows roll back with it. */
    public function testAFailingLayoutRefRewriteRollsBackTheGameUpdate(): void
    {
        $g = $this->myGame();
        $t1 = $this->child('teams', $g, ['name' => 'BGLTEST one']);
        $t2 = $this->child('teams', $g, ['name' => 'BGLTEST two']);
        $id = $this->layout($g, null);
        $d = $this->docOf($id);
        $d['layers'][2]['elements'] = [$this->marker(3, 4, 'spawn', ['team_id' => $t1])];
        $this->assertSame(0, $this->l()->saveDoc($id, $this->o['owner'], json_encode($d), 1)['Status']);
        $doc = $this->docFor($g);
        $doc['teams'] = [$doc['teams'][1]];
        $r = $this->withFailingReviewMark(fn () => $this->bg()->update($g, $this->o['owner'], $doc, 1));
        $this->assertSame(1, $r['Status'], json_encode($r));
        $this->assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_team WHERE battlegame_id = ' . $g), 'both teams survive');
        $this->assertSame(1, (int) $this->gameRow($g)['rev']);
        $this->assertStringContainsString('"team_id":' . $t1, $this->row($id)['doc']);
    }

    /** Phase 6 review M4(b): setRules aborts, and the rules stay as they were, when the roll-up cannot be rebuilt. */
    public function testSetRulesAbortsWhenTheRollUpFails(): void
    {
        $g = $this->myGame();
        $f = $this->base();
        $this->noArchery($f);
        $this->layout($g, $f);
        $p = DB_PREFIX;
        $this->pdo->exec("RENAME TABLE {$p}battlegame_site_rule TO {$p}battlegame_site_rule_away");
        try {
            $r = $this->f()->setRules($f, $this->o['owner'], [['rule' => 'no_thrown']]);
        } finally {
            $this->pdo->exec("RENAME TABLE {$p}battlegame_site_rule_away TO {$p}battlegame_site_rule");
        }
        $this->assertSame(1, $r['Status'], json_encode($r));
        $this->assertSame(['no_projectiles'], $this->pdo->query("SELECT rule FROM {$p}battlegame_field_rule WHERE field_id = $f")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testCopyRemapsReferencesKeepsPinsAndSetsLayoutCount(): void
    {
        $g = $this->myGame(['visibility' => 'public']);
        $t1 = $this->child('teams', $g, ['name' => 'BGLTEST one']);
        $f = $this->base();
        $id = $this->layout($g, $f);
        $d = $this->docOf($id);
        $d['layers'][2]['elements'] = [$this->marker(3, 4, 'spawn', ['team_id' => $t1])];
        $this->assertSame(0, $this->l()->saveDoc($id, $this->o['owner'], json_encode($d), 1)['Status']);
        $r = $this->bg()->copy($g, $this->o['owner']);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->trackGame($r['Id']);
        $copy = $r['Id'];
        $newTeam = (int) $this->pdo->query('SELECT team_id FROM ' . DB_PREFIX . 'battlegame_team WHERE battlegame_id = ' . $copy)->fetchColumn();
        $this->assertNotSame($t1, $newTeam);
        $row = $this->pdo->query('SELECT * FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . $copy)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame([$f, 1], [(int) $row['base_field_id'], (int) $row['base_version']]);
        $this->assertStringContainsString('"team_id":' . $newTeam, $row['doc']);
        $this->assertStringNotContainsString('"team_id":' . $t1, $row['doc']);
        $this->assertSame(1, $this->layoutCount($copy));
    }

    public function testACopyThatCannotCopyItsLayoutsRollsBack(): void
    {
        $g = $this->myGame(['visibility' => 'public']);
        $this->layout($g, null);
        $p = DB_PREFIX;
        $before = (int) $this->pdo->query("SELECT COUNT(*) FROM {$p}battlegame WHERE owner_mundane_id = " . $this->o['owner'])->fetchColumn();
        $this->pdo->exec("RENAME TABLE {$p}battlegame_site_rule TO {$p}battlegame_site_rule_away");
        try {
            $r = $this->bg()->copy($g, $this->o['owner']);
        } finally {
            $this->pdo->exec("RENAME TABLE {$p}battlegame_site_rule_away TO {$p}battlegame_site_rule");
        }
        $this->assertNotSame(0, $r['Status']);
        $this->assertSame($before, (int) $this->pdo->query("SELECT COUNT(*) FROM {$p}battlegame WHERE owner_mundane_id = " . $this->o['owner'])->fetchColumn());
    }

    public function testGetCarriesTheLayoutSummaryAndSiteNotes(): void
    {
        $g = $this->myGame();
        $f = $this->base();
        $this->noArchery($f);
        $id = $this->layout($g, $f);
        $game = $this->bg()->get($g, $this->o['owner'])['Game'];
        $this->assertSame([['id' => $id, 'name' => 'BGLTEST layout', 'kind' => 'site', 'site_rules' => ['no_projectiles']]], $game['layouts_summary']);
        $this->assertSame(['projectiles' => 1], $game['site_notes']);
    }

    public function testSearchFiltersByLayoutAndSiteRuleAndCardsCarryBadges(): void
    {
        $with = $this->myGame(['title' => 'BGLTEST with layout', 'visibility' => 'public']);
        $plain = $this->myGame(['title' => 'BGLTEST plain', 'visibility' => 'public']);
        $free = $this->myGame(['title' => 'BGLTEST free grid', 'visibility' => 'public']);
        $f = $this->base();
        $this->noArchery($f);
        $this->layout($with, $f);
        $this->layout($free, null);
        $viewer = $this->viewerOf($this->o['outsider']);
        $names = function (array $filters) use ($viewer): array {
            $r = $this->bg()->search($viewer, $filters + ['q' => 'BGLTEST']);
            $this->assertSame(0, $r['Status']);
            $n = array_column($r['Rows'], 'title');
            sort($n);
            $this->assertSame(count($n), $r['Total']);
            return $n;
        };
        $this->assertSame(['BGLTEST free grid', 'BGLTEST plain', 'BGLTEST with layout'], $names([]));
        $this->assertSame(['BGLTEST free grid', 'BGLTEST with layout'], $names(['has_layout' => '1']));
        $this->assertSame(['BGLTEST with layout'], $names(['site_rule' => ['no_projectiles']]));
        $this->assertSame(['BGLTEST with layout'], $names(['has_layout' => '1', 'site_rule' => ['no_projectiles', 'not_a_rule']]));
        $r = $this->bg()->search($viewer, ['q' => 'BGLTEST']);
        $byTitle = array_column($r['Rows'], null, 'title');
        $this->assertSame([['rule' => 'no_projectiles', 'layouts' => 1]], $byTitle['BGLTEST with layout']['site_rules']);
        $this->assertSame([], $byTitle['BGLTEST plain']['site_rules']);
        // Normalising twice gives the same filters.
        $n = BattleGame::normalizeFilters(['has_layout' => 'on', 'site_rule' => ['no_projectiles']]);
        $this->assertSame($n, BattleGame::normalizeFilters($n));
    }
}
