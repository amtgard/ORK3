<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * RulesOfPlay: the public, read-only rules API.
 *
 * The rows are made up, inserted in a transaction and rolled back, so the test
 * needs the tables (db-migrations/2026-12-23-rules-of-play.sql) but no data.
 */
final class RulesOfPlayTest extends TestCase
{
    private RulesOfPlay $rules;
    private int $base = 0;

    protected function setUp(): void
    {
        global $DB;
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $DB->Clear();
        $DB->BeginTrans();
        // Row ids are written #1, #2 ... and start after whatever is loaded
        foreach (['edition' => 'edition_id', 'class' => 'rop_class_id', 'ability' => 'rop_ability_id', 'class_choice' => 'class_choice_id', 'class_ability' => 'class_ability_id',
            'modifier' => 'modifier_id', 'modifier_effect' => 'modifier_effect_id', 'modifier_note' => 'modifier_note_id'] as $table => $id) {
            $DB->Clear();
            $set = $DB->DataSet("SELECT MAX($id) AS id FROM ork_rop_$table");
            $this->base = max($this->base, $set->Next() ? (int) $set->CurrentFieldSet()['id'] : 0);
        }
        $this->run_sql('UPDATE ork_rop_edition SET is_current = 0');
        foreach ([['#1', '9.10', '2099-01-01', 1], ['#2', '9.20', '2099-02-01', 0]] as [$id, $version, $date, $current]) {
            $this->run_sql("INSERT INTO ork_rop_edition VALUES ($id, '$version', 'V$version \"Test\"', '$date', $current, '1.0.0', 5, 1, 'points', 'spreads', 'c')");
            $this->run_sql("INSERT INTO ork_rop_class (rop_class_id, edition_id, class_id, sort_order, slug, name, kind, description, examples, garb_text,
                sash_color, armor_max_points, shield_max_size, ltp_text, ltp_magic_points, printed_pages, source_file) VALUES
                ($id, $id, 777, 1, 'test-mage', 'Test Mage', 'magic-user', 'd', 'e', 'g', 'plaid', 0, NULL, '1 extra', 1, '1-2', 'x.md')");
            $this->run_sql("INSERT INTO ork_rop_class_weapon VALUES ($id, 'dagger', 1)");
        }
        $this->run_sql("INSERT INTO ork_rop_ability (rop_ability_id, edition_id, ability_id, slug, name, kind, type, school, effect, incantation_text, incantation_repeat,
            incantation_raw, material_text, material_kind, material_colors, source_file) VALUES
            (#1, #1, 60501, 'zap', 'Zap', 'ability', 'Verbal', 'Flame', 'Ouch — \"é\"', 'zap', 3, '\"zap\" x3', NULL, NULL, NULL, 'x.md'),
            (#2, #1, 60502, 'glow', 'Glow', 'ability', 'Enchantment', 'Sorcery', 'Shiny', NULL, NULL, NULL, 'Red strip', 'strip', '[\"red\"]', 'x.md'),
            (#3, #1, 60503, 'zapper', 'Zapper', 'ability', 'Archetype', 'Neutral', 'Zaps are cheaper', NULL, NULL, NULL, NULL, NULL, NULL, 'x.md'),
            (#4, #2, 60501, 'zap', 'Zap', 'ability', 'Verbal', 'Flame', 'New text', NULL, NULL, NULL, NULL, NULL, NULL, 'x.md')");
        $this->run_sql("INSERT INTO ork_rop_class_choice VALUES (#1, #1, 'test-mage/2/pick', 1, 2, 1, 1)");
        $this->run_sql("INSERT INTO ork_rop_class_ability (class_ability_id, rop_class_id, rop_ability_id, class_choice_id, slug, source, sort_order, level, cost,
            max_purchases, category, freq_text, freq_per, freq_uses, freq_charge, carry_count, carry_unit, range_text, is_ambulant) VALUES
            (#1, #1, #1, NULL, 'test-mage/1/zap', 'purchase', 1, 1, 2, 4, 'magical', '1/Life Charge x3', 'life', 1, 3, NULL, NULL, '20''', 0),
            (#2, #1, #3, NULL, 'test-mage/5/zapper', 'purchase', 2, 5, 1, 1, 'archetype', NULL, NULL, NULL, NULL, NULL, NULL, NULL, 0),
            (#3, #1, #2, #1, 'test-mage/2/glow', 'class', 1, 2, NULL, NULL, 'magical', '2 Balls / Unlimited', 'unlimited', NULL, NULL, 2, 'ball', 'Self', 1)");
        $this->run_sql('INSERT INTO ork_rop_modifier VALUES (#1, #3, 2)');
        $this->run_sql('INSERT INTO ork_rop_modifier_class VALUES (#1, #1)');
        $this->run_sql("INSERT INTO ork_rop_modifier_effect VALUES (#1, #1, 1, 'multiply', 'Half price', NULL, NULL, NULL, '{\"field\":\"cost\",\"by\":2}'),
            (#2, #1, 2, 'gain', 'Gain Glow', #2, NULL, NULL, '{}')");
        $this->run_sql('INSERT INTO ork_rop_modifier_effect_row VALUES (#1, #1)');
        $this->run_sql("INSERT INTO ork_rop_modifier_note VALUES (#1, #1, 1, 'play_rule', 'Wear goggles'), (#2, #1, 1, 'unclear', 'Which goggles?')");
        $this->rules = new RulesOfPlay();
    }

    protected function tearDown(): void
    {
        global $DB;
        if ($DB->InTrans()) {
            $DB->RollbackTrans();
        }
    }

    private function run_sql(string $sql): void
    {
        global $DB;
        $DB->Clear();
        $sql = preg_replace_callback('/#(\d+)/', fn ($m) => (string) ($this->base + (int) $m[1]), $sql);
        $this->assertTrue($DB->ExecuteChecked($sql), 'Fixture failed (is the migration applied?): ' . substr($sql, 0, 60));
    }

    public function testEditionDefaultsToCurrentAndCanBeNamed(): void
    {
        $this->assertSame(['V9.20', 'V9.10'], array_slice(array_column($this->rules->GetEditions()['Editions'], 'Edition'), 0, 2));
        $this->assertSame('V9.10', $this->rules->GetClasses()['Edition']['Edition']);
        foreach (['V9.20', '9.20', ' v9.20 '] as $asked) {
            $this->assertSame('V9.20', $this->rules->GetClasses(['Edition' => $asked])['Edition']['Edition']);
        }
        $this->assertSame(ServiceErrorIds::InvalidParameter, $this->rules->GetClasses(['Edition' => 'V1.00'])['Status']['Status']);
        $this->run_sql('UPDATE ork_rop_edition SET is_current = 0');
        $this->assertSame(ServiceErrorIds::ProcessingError, $this->rules->GetClasses()['Status']['Status']);
    }

    /** JsonServer::Encode turns numeric strings into numbers; '9.10' would reach the client as 9.1. */
    public function testEditionSurvivesTheGatewayEncoder(): void
    {
        $sent = json_decode(JsonServer::Encode($this->rules->GetClasses()), true);
        $this->assertSame('V9.10', $sent['Edition']['Edition']);
    }

    public function testGetClass(): void
    {
        $byName = $this->rules->GetClass(['Class' => 'Test Mage']);
        $this->assertSame($byName, $this->rules->GetClass(['Class' => 'test-mage']));
        $this->assertSame($byName, $this->rules->GetClass(['ClassId' => '777']));
        $this->assertSame(0, $byName['Status']['Status']);
        $this->assertSame(['dagger'], $byName['Class']['Equipment']['Weapons']);
        $this->assertSame(['test-mage/1/zap', 'test-mage/5/zapper'], array_column($byName['Purchases'], 'Row'));
        $this->assertSame(['Text' => '1/Life Charge x3', 'Per' => 'life', 'Uses' => 1, 'Charge' => 3, 'Carry' => null], $byName['Purchases'][0]['Frequency']);
        $this->assertSame([2, 4, 60501], [$byName['Purchases'][0]['Cost'], $byName['Purchases'][0]['MaxPurchases'], $byName['Purchases'][0]['AbilityId']]);
        $this->assertNull($byName['Purchases'][1]['Frequency']);
        $this->assertSame(['Count' => 2, 'Unit' => 'ball'], $byName['Abilities'][0]['Frequency']['Carry']);
        $this->assertTrue($byName['Abilities'][0]['IsAmbulant']);
        $this->assertSame('test-mage/2/pick', $byName['Abilities'][0]['Choice']);
        $this->assertSame(['test-mage/2/glow'], $byName['Choices'][0]['Options']);
    }

    public function testLevelLimitsRowsAndIsChecked(): void
    {
        $first = $this->rules->GetClass(['Class' => 'test-mage', 'Level' => '1']);
        $this->assertSame(['test-mage/1/zap'], array_column($first['Purchases'], 'Row'));
        $this->assertSame([[], []], [$first['Abilities'], $first['Choices']]);
        foreach (['0', '7', '2.5', 'x', '1 OR 1=1'] as $bad) {
            $this->assertSame(ServiceErrorIds::InvalidParameter, $this->rules->GetClass(['Class' => 'test-mage', 'Level' => $bad])['Status']['Status'], $bad);
        }
    }

    public function testBadInputIsAnErrorNotAGuess(): void
    {
        foreach ([[], ['Class' => 'nobody'], ['Class' => ['test-mage']], ['ClassId' => '-1'], ['Class' => "x' OR '1'='1"]] as $request) {
            $out = $this->rules->GetClass($request);
            $this->assertSame(['Status'], array_keys($out));
            $this->assertSame(ServiceErrorIds::InvalidParameter, $out['Status']['Status']);
        }
        foreach ([[], ['Ability' => 'nothing'], ['AbilityId' => '999999'], ['Ability' => "x' OR '1'='1"]] as $request) {
            $this->assertSame(ServiceErrorIds::InvalidParameter, $this->rules->GetAbility($request)['Status']['Status']);
        }
    }

    public function testGetAbilities(): void
    {
        $names = fn (array $request): array => array_column($this->rules->GetAbilities($request)['Abilities'], 'Ability');
        $this->assertSame(['glow', 'zap', 'zapper'], $names([]));
        $this->assertSame(['zap'], $names(['Type' => 'Verbal']));
        $this->assertSame(['zap'], $names(['School' => 'flame', 'Class' => 'test-mage']));
        $this->assertSame([], $names(['Class' => 'test-mage', 'Edition' => 'V9.20']));
        $this->assertSame([], $names(['Type' => "x' OR '1'='1"]));
    }

    public function testGetAbility(): void
    {
        $zap = $this->rules->GetAbility(['Ability' => 'Zap']);
        $this->assertSame('Ouch — "é"', $zap['Ability']['Effect']);
        $this->assertSame(['Text' => 'zap', 'Repetitions' => 3, 'Raw' => '"zap" x3'], $zap['Ability']['Incantation']);
        $this->assertSame([[777, 'test-mage', 1]], array_map(fn ($c) => [$c['ClassId'], $c['Class'], $c['Level']], $zap['Classes']));
        $glow = $this->rules->GetAbility(['Ability' => 'glow']);
        $this->assertSame(['zapper'], array_column($glow['GrantedBy'], 'Ability'));
        $this->assertSame(['red'], $glow['Ability']['Materials']['Colors']);
        // The same id is the same ability in every edition
        $this->assertSame($zap, $this->rules->GetAbility(['AbilityId' => '60501']));
        $new = $this->rules->GetAbility(['AbilityId' => 60501, 'Edition' => 'V9.20']);
        $this->assertSame(['V9.20', 'New text'], [$new['Edition']['Edition'], $new['Ability']['Effect']]);
        $this->assertSame(ServiceErrorIds::InvalidParameter, $this->rules->GetAbility(['AbilityId' => 60502, 'Edition' => 'V9.20'])['Status']['Status']);
    }

    public function testHistoryShowsWhatChangedBetweenEditions(): void
    {
        // Renamed, reworded, and cheaper at another level
        $this->run_sql("UPDATE ork_rop_ability SET slug = 'big-zap', name = 'Big Zap' WHERE rop_ability_id = #4");
        $this->run_sql("INSERT INTO ork_rop_class_ability (class_ability_id, rop_class_id, rop_ability_id, slug, source, sort_order, level, cost, category, range_text)
            VALUES (#4, #2, #4, 'test-mage/2/big-zap', 'purchase', 1, 2, 1, 'magical', '20''')");
        $versions = $this->rules->GetAbilityHistory(['AbilityId' => 60501])['Versions'];
        $this->assertSame(['V9.10', 'V9.20'], array_column($versions, 'Edition'));
        $this->assertSame([true, false], array_column($versions, 'IsCurrent'));
        $this->assertSame(['Ouch — "é"', 'New text'], array_map(fn ($v) => $v['Ability']['Effect'], $versions));
        $this->assertSame([], $versions[0]['Changes']);
        $changes = array_column($versions[1]['Changes'], null, 'Field');
        $this->assertSame(['Name', 'Incantation', 'Effect', 'Classes'], array_keys($changes));
        $this->assertSame(['Zap', 'Big Zap'], [$changes['Name']['From'], $changes['Name']['To']]);
        $this->assertSame('test-mage', $changes['Classes']['Class']);
        $this->assertSame([[1, 2]], array_map(fn ($l) => [$l['Level'], $l['Cost']], $changes['Classes']['From']));
        $this->assertSame([[2, 1]], array_map(fn ($l) => [$l['Level'], $l['Cost']], $changes['Classes']['To']));

        // An ability that a later edition drops
        $gone = $this->rules->GetAbilityHistory(['AbilityId' => 60502])['Versions'];
        $this->assertNull($gone[1]['Ability']);
        $this->assertSame([['Field' => 'Ability', 'Class' => null, 'From' => 'Glow', 'To' => null]], $gone[1]['Changes']);
        // One that a later edition adds starts there
        $this->run_sql("INSERT INTO ork_rop_ability (rop_ability_id, edition_id, ability_id, slug, name, kind, type, school, effect, source_file)
            VALUES (#5, #2, 60504, 'new', 'New', 'ability', 'Verbal', 'Flame', 'x', 'x.md')");
        $this->assertSame(['V9.20'], array_column($this->rules->GetAbilityHistory(['AbilityId' => 60504])['Versions'], 'Edition'));
        foreach ([[], ['AbilityId' => 999999], ['Ability' => 'zap']] as $request) {
            $this->assertSame(ServiceErrorIds::InvalidParameter, $this->rules->GetAbilityHistory($request)['Status']['Status']);
        }
    }

    public function testGetModifiers(): void
    {
        $out = $this->rules->GetModifiers(['Class' => 'test-mage'])['Modifiers'];
        $this->assertCount(1, $out);
        $this->assertSame($out[0]['Classes'], ['test-mage']);
        $this->assertSame(['multiply', 'gain'], array_column($out[0]['Effects'], 'Op'));
        $this->assertSame(['test-mage/1/zap'], $out[0]['Effects'][0]['Rows']);
        $this->assertSame(2, $out[0]['Effects'][0]['Settings']->by);
        $this->assertSame('glow', $out[0]['Effects'][1]['Ability']);
        $this->assertSame([['Wear goggles'], ['Which goggles?']], [$out[0]['PlayRules'], $out[0]['Unclear']]);
        $this->assertSame([], $this->rules->GetModifiers(['Class' => 'test-mage', 'Edition' => 'V9.20'])['Modifiers']);
    }

    public function testOnlyTheServiceMethodsAreReachable(): void
    {
        $public = array_values(array_filter(get_class_methods('RulesOfPlay'), fn ($m) => JsonServer::IsExposed('RulesOfPlay', $m)));
        $this->assertSame(['GetEditions', 'GetClasses', 'GetClass', 'GetAbilities', 'GetAbility', 'GetAbilityHistory', 'GetModifiers'], $public);
    }
}
