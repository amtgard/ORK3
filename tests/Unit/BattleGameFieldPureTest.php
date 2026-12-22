<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Phase 5, Task 4: the pure parts of BattleGameField (no database). */
final class BattleGameFieldPureTest extends TestCase
{
    private static function viewer(array $o = []): array
    {
        return $o + BattleGame::emptyViewer();
    }

    private static function row(string $visibility, array $o = []): array
    {
        return $o + ['status' => 'active', 'visibility' => $visibility, 'scope_park_id' => 5, 'scope_kingdom_id' => 2, 'share_slug' => 'abcdefghij012345'];
    }

    public function testCanViewFieldMatrix(): void
    {
        $in = self::viewer(['uid' => 9, 'park_id' => 5, 'kingdom_id' => 2, 'kingdom_match_ids' => [2]]);
        $sameKingdom = self::viewer(['uid' => 8, 'park_id' => 6, 'kingdom_id' => 2, 'kingdom_match_ids' => [2]]);
        $other = self::viewer(['uid' => 7, 'park_id' => 50, 'kingdom_id' => 20, 'kingdom_match_ids' => [20]]);
        $officer = self::viewer(['uid' => 6, 'park_id' => 70, 'kingdom_id' => 30, 'kingdom_match_ids' => [30], 'officer_park_ids' => [5]]);
        $kingOfficer = self::viewer(['uid' => 5, 'park_id' => 70, 'kingdom_id' => 30, 'kingdom_match_ids' => [30], 'officer_kingdom_ids' => [2]]);
        $admin = self::viewer(['uid' => 4, 'park_id' => 70, 'kingdom_id' => 30, 'kingdom_match_ids' => [30], 'is_admin' => true]);
        $out = BattleGame::emptyViewer();

        // private: managers only (and a matching link)
        $priv = self::row('private');
        $this->assertTrue(BattleGameField::canViewField($priv, $in, true));
        foreach ([$in, $sameKingdom, $other, $officer, $kingOfficer, $admin, $out] as $i => $v) {
            $this->assertFalse(BattleGameField::canViewField($priv, $v, false), 'private viewer ' . $i . ' (an admin reads no private field)');
        }
        $this->assertTrue(BattleGameField::canViewField($priv, array_merge($out, ['via_slug' => 'abcdefghij012345']), false));
        $this->assertFalse(BattleGameField::canViewField($priv, array_merge($out, ['via_slug' => 'zzzzzzzzzzzzzzzz']), false));
        // park: park-mates, officers of the park or of its kingdom
        $park = self::row('park');
        $this->assertTrue(BattleGameField::canViewField($park, $in, false));
        $this->assertTrue(BattleGameField::canViewField($park, $officer, false));
        $this->assertTrue(BattleGameField::canViewField($park, $kingOfficer, false));
        foreach ([$sameKingdom, $other, $admin, $out] as $i => $v) {
            $this->assertFalse(BattleGameField::canViewField($park, $v, false), 'park viewer ' . $i);
        }
        // kingdom: the kingdom's players and park-mates, officers of the kingdom
        $king = self::row('kingdom');
        $this->assertTrue(BattleGameField::canViewField($king, $in, false));
        $this->assertTrue(BattleGameField::canViewField($king, $sameKingdom, false));
        $this->assertTrue(BattleGameField::canViewField($king, $kingOfficer, false));
        $this->assertFalse(BattleGameField::canViewField($king, $officer, false), 'a park officer does not see a kingdom share');
        $this->assertFalse(BattleGameField::canViewField($king, $other, false));
        // a principality child and its parent see each other's kingdom shares
        $child = self::viewer(['uid' => 3, 'kingdom_id' => 21, 'kingdom_match_ids' => [21, 2]]);
        $this->assertTrue(BattleGameField::canViewField($king, $child, false));
        // public: everyone, signed out too
        $pub = self::row('public');
        foreach ([$in, $other, $out] as $v) {
            $this->assertTrue(BattleGameField::canViewField($pub, $v, false));
        }
        // deleted and removed: admins only, a manager included not
        foreach (['deleted', 'removed'] as $st) {
            $r = self::row('public', ['status' => $st]);
            $this->assertTrue(BattleGameField::canViewField($r, $admin, false), $st);
            $this->assertFalse(BattleGameField::canViewField($r, $in, true), $st . ' even for its manager');
            $this->assertFalse(BattleGameField::canViewField($r, $out, false), $st);
        }
    }

    public function testScopeFor(): void
    {
        $this->assertSame([0, 0], BattleGameField::scopeFor('player', 9, 5, 2, 'private'));
        $this->assertSame([5, 2], BattleGameField::scopeFor('player', 9, 5, 2, 'park'));
        $this->assertSame([5, 2], BattleGameField::scopeFor('player', 9, 5, 2, 'public'));
        $this->assertSame([7, 2], BattleGameField::scopeFor('park', 7, 5, 2, 'park'), 'a park field uses its own park, whoever the caller is');
        $this->assertSame([7, 2], BattleGameField::scopeFor('park', 7, 99, 2, 'kingdom'));
        $this->assertSame([0, 4], BattleGameField::scopeFor('kingdom', 4, 5, 2, 'kingdom'));
        $this->assertSame([0, 4], BattleGameField::scopeFor('kingdom', 4, 5, 2, 'public'));
    }

    public function testNormalizeMeta(): void
    {
        [$m, $e] = BattleGameField::normalizeMeta(['name' => "  City\x01 Park  ", 'address' => '1 Main', 'notes' => "line1\r\nline2", 'surface' => 'grass', 'environment' => 'indoor', 'park_id' => '12']);
        $this->assertSame([], $e);
        $this->assertSame(['name' => 'City Park', 'address' => '1 Main', 'notes' => "line1\nline2", 'surface' => 'grass', 'environment' => 'indoor', 'park_id' => 12], $m);
        [, $e] = BattleGameField::normalizeMeta([]);
        $this->assertSame(['name'], array_keys($e));
        [, $e] = BattleGameField::normalizeMeta(['name' => str_repeat('x', 121)]);
        $this->assertArrayHasKey('name', $e);
        [, $e] = BattleGameField::normalizeMeta(['name' => 'ok', 'address' => str_repeat('x', 201), 'notes' => str_repeat('x', 1001)]);
        $this->assertSame(['address', 'notes'], array_keys($e));
        [$m, $e] = BattleGameField::normalizeMeta(['name' => 'ok', 'surface' => 'lava', 'environment' => 'moon', 'park_id' => 'abc']);
        $this->assertSame(['surface', 'environment', 'park_id'], array_keys($e));
        [$m] = BattleGameField::normalizeMeta(['name' => 'ok']);
        $this->assertSame(['unset', 'outdoor', 0], [$m['surface'], $m['environment'], $m['park_id']]);
        [, $e] = BattleGameField::normalizeMeta(['name' => ['x']]);
        $this->assertArrayHasKey('name', $e, 'a non-string name is empty');
    }

    public function testNormalizeRules(): void
    {
        [$r, $e] = BattleGameField::normalizeRules([
            ['rule' => 'no_projectiles', 'note' => 'City ordinance'],
            ['rule' => 'max_players', 'value_int' => '40'],
            ['rule' => 'quiet_hours', 'value_text' => ' after 9 pm '],
        ]);
        $this->assertSame([], $e);
        $this->assertSame([['rule' => 'no_projectiles', 'value_int' => null, 'value_text' => '', 'note' => 'City ordinance'],
            ['rule' => 'max_players', 'value_int' => 40, 'value_text' => '', 'note' => ''],
            ['rule' => 'quiet_hours', 'value_int' => null, 'value_text' => 'after 9 pm', 'note' => '']], $r);
        $bad = [
            [['rule' => 'nope'], 'rules.0.rule'],
            [['rule' => 'max_players'], 'rules.0.value_int'],
            [['rule' => 'max_players', 'value_int' => 0], 'rules.0.value_int'],
            [['rule' => 'max_players', 'value_int' => 2001], 'rules.0.value_int'],
            [['rule' => 'quiet_hours', 'value_text' => str_repeat('x', 121)], 'rules.0.value_text'],
            [['rule' => 'quiet_hours', 'value_text' => ''], 'rules.0.value_text'],
            [['rule' => 'no_fire', 'note' => str_repeat('x', 201)], 'rules.0.note'],
        ];
        foreach ($bad as [$one, $key]) {
            [, $e] = BattleGameField::normalizeRules([$one]);
            $this->assertArrayHasKey($key, $e, json_encode($one));
        }
        [, $e] = BattleGameField::normalizeRules([['rule' => 'no_fire'], ['rule' => 'no_fire']]);
        $this->assertArrayHasKey('rules.1.rule', $e, 'a rule twice');
        $many = array_map(static fn($k) => ['rule' => $k, 'value_int' => 5, 'value_text' => 'x'], array_slice(array_keys(BattleGameCatalog::SITE_RULES), 0, 15));
        [, $e] = BattleGameField::normalizeRules(array_merge($many, $many));
        $this->assertArrayHasKey('rules', $e, 'more than 20');
        [, $e] = BattleGameField::normalizeRules(['x' => ['rule' => 'no_fire']]);
        $this->assertArrayHasKey('rules', $e, 'not a list');
        [$r] = BattleGameField::normalizeRules([['rule' => 'no_fire', 'value_int' => 5, 'value_text' => 'ignored']]);
        $this->assertSame([null, ''], [$r[0]['value_int'], $r[0]['value_text']], 'a rule without a value ignores one');
    }

    public function testDocumentTextsCollectEveryShortText(): void
    {
        $doc = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/field-valid-l-shape.json'), true)['doc'];
        $t = BattleGameField::documentTexts(['name' => 'Park'], $doc);
        $this->assertSame('Park', $t['name']);
        $this->assertSame('Parking lot', $t['nogo.0.name']);
        $this->assertSame('Cars. Stay out.', $t['nogo.0.note']);
        $this->assertSame('Chain fence', $t['layers.1.elements.1.name']);
        $this->assertSame('Field 3', $t['labels.0.text']);
    }

    public function testHoldRulesApplyToFieldRows(): void
    {
        // Fields reuse the pure hold rules on their scope columns.
        $row = ['status' => 'active', 'visibility' => 'park', 'scope_park_id' => 5, 'scope_kingdom_id' => 2, 'hold_by' => null];
        $this->assertSame('park', BattleGame::holdLevelFor($row, self::viewer(['uid' => 1, 'officer_park_ids' => [5]])));
        $this->assertNull(BattleGame::holdLevelFor($row, self::viewer(['uid' => 1, 'officer_park_ids' => [6]])));
        $held = ['hold_by' => 1, 'hold_level' => 'park', 'visibility' => 'private'] + $row;
        $this->assertTrue(BattleGame::canRelease($held, self::viewer(['uid' => 1, 'officer_park_ids' => [5]])));
        $this->assertTrue(BattleGame::mayReadHeld($held, self::viewer(['uid' => 1, 'officer_park_ids' => [5]])));
        $this->assertFalse(BattleGame::mayReadHeld($held, self::viewer(['uid' => 1, 'is_admin' => true])), 'an admin does not read a park-held field');
        $adminHeld = ['hold_level' => 'admin'] + $held;
        $this->assertTrue(BattleGame::mayReadHeld($adminHeld, self::viewer(['uid' => 1, 'is_admin' => true])));
        $this->assertFalse(BattleGame::mayReadHeld($adminHeld, self::viewer(['uid' => 1, 'officer_park_ids' => [5]])));
    }
}
