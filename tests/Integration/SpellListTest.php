<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * SpellList: the public list check, and the anonymous reports from generators.
 *
 * The rules are made up, inserted in a transaction and rolled back, so the test
 * needs the tables (db-migrations/2026-12-23*.sql) but no data.
 */
final class SpellListTest extends TestCase
{
    private const KEY = '3f0c9a52-6f0e-4a55-9b7e-000000000001';

    private SpellList $lists;
    private int $base = 0;

    protected function setUp(): void
    {
        global $DB;
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SERVER['HTTP_X_ORK_CLIENT']);
        $DB->Clear();
        $DB->BeginTrans();
        // Fixture ids are written #1, #2 ... and start after whatever is loaded
        foreach (['edition' => 'edition_id', 'class' => 'rop_class_id', 'ability' => 'rop_ability_id', 'class_choice' => 'class_choice_id',
            'class_ability' => 'class_ability_id', 'modifier' => 'modifier_id', 'modifier_effect' => 'modifier_effect_id'] as $table => $id) {
            $this->base = max($this->base, (int) $this->select("SELECT MAX($id) AS id FROM ork_rop_$table")[0]['id']);
        }
        $this->run_sql('UPDATE ork_rop_edition SET is_current = 0');
        $this->run_sql("INSERT INTO ork_rop_edition VALUES (#1, '9.10', 'V9.10 \"Test\"', '2099-01-01', 1, '1.0.0', 5, 1, 'points', 'spreads', 'c')");
        $this->run_sql("INSERT INTO ork_rop_class (rop_class_id, edition_id, class_id, sort_order, slug, name, kind, description, examples, garb_text,
            sash_color, armor_max_points, shield_max_size, ltp_text, ltp_magic_points, ltp_choose, printed_pages, source_file) VALUES
            (#1, #1, 777, 1, 'test-mage', 'Test Mage', 'magic-user', 'd', 'e', 'g', 'plaid', 0, NULL, '1 extra', 1, NULL, '1-2', 'x.md'),
            (#2, #1, 778, 2, 'test-guard', 'Test Guard', 'martial', 'd', 'e', 'g', 'plaid', 3, NULL, 'pick one', NULL, 1, '3', 'x.md')");
        $abilities = ['zap' => 'Zap', 'glow' => 'Glow', 'boom' => 'Boom', 'practised' => 'Practised', 'miser' => 'Miser', 'dodge' => 'Dodge', 'shove' => 'Shove'];
        $id = 0;
        foreach ($abilities as $slug => $name) {
            $id++;
            $this->run_sql("INSERT INTO ork_rop_ability (rop_ability_id, edition_id, ability_id, slug, name, kind, type, school, effect, source_file)
                VALUES (#$id, #1, 60500 + $id, '$slug', '$name', 'ability', 'Verbal', 'Flame', 'x', 'x.md')");
        }
        $this->run_sql("INSERT INTO ork_rop_class_choice VALUES (#1, #2, 'test-guard/2/pick', 1, 2, 1, 1)");
        $this->run_sql("INSERT INTO ork_rop_class_ability (class_ability_id, rop_class_id, rop_ability_id, class_choice_id, slug, source, sort_order, level, cost, max_purchases, category) VALUES
            (#1, #1, #1, NULL, 'test-mage/1/zap', 'purchase', 1, 1, 2, 4, 'magical'),
            (#2, #1, #2, NULL, 'test-mage/2/glow', 'purchase', 2, 2, 3, NULL, 'magical'),
            (#3, #1, #3, NULL, 'test-mage/1/boom', 'purchase', 3, 1, 1, NULL, 'magical'),
            (#4, #1, #4, NULL, 'test-mage/1/practised', 'purchase', 4, 1, 1, 2, 'trait'),
            (#5, #1, #5, NULL, 'test-mage/2/miser', 'purchase', 5, 2, 1, 1, 'archetype'),
            (#6, #2, #6, NULL, 'test-guard/1/dodge', 'class', 1, 1, NULL, NULL, 'trait'),
            (#7, #2, #6, #1, 'test-guard/2/dodge', 'class', 2, 2, NULL, NULL, 'trait'),
            (#8, #2, #7, #1, 'test-guard/2/shove', 'class', 3, 2, NULL, NULL, 'trait'),
            (#9, #2, #6, NULL, 'test-guard/ltp/dodge', 'look_the_part', 1, 1, NULL, NULL, 'trait'),
            (#10, #2, #7, NULL, 'test-guard/ltp/shove', 'look_the_part', 2, 1, NULL, NULL, 'trait')");
        // Practised is used on one Zap. Miser doubles the cost of Zap, makes Glow cost 1, and forbids Boom
        $this->run_sql('INSERT INTO ork_rop_modifier VALUES (#1, #4, 1), (#2, #5, 2)');
        $this->run_sql('INSERT INTO ork_rop_modifier_class VALUES (#1, #1), (#2, #1)');
        $this->run_sql("INSERT INTO ork_rop_modifier_effect VALUES
            (#1, #1, 1, 'set', 'x', NULL, NULL, 1, '{\"values\":{\"charge\":3}}'),
            (#2, #2, 1, 'multiply', 'x', NULL, NULL, NULL, '{\"field\":\"cost\",\"by\":2}'),
            (#3, #2, 2, 'set', 'x', NULL, NULL, NULL, '{\"values\":{\"cost\":1}}'),
            (#4, #2, 3, 'forbid_purchase', 'x', NULL, NULL, NULL, '{}')");
        $this->run_sql('INSERT INTO ork_rop_modifier_effect_row VALUES (#1, #1), (#2, #1), (#3, #2), (#4, #3)');
        $this->lists = new SpellList();
    }

    protected function tearDown(): void
    {
        global $DB;
        unset($_SERVER['HTTP_X_ORK_CLIENT']);
        if ($DB->InTrans()) {
            $DB->RollbackTrans();
        }
    }

    private function run_sql(string $sql): void
    {
        global $DB;
        $DB->Clear();
        $sql = preg_replace_callback('/#(\d+)/', fn ($m) => (string) ($this->base + (int) $m[1]), $sql);
        $this->assertTrue($DB->ExecuteChecked($sql), 'Failed (are the migrations applied?): ' . substr($sql, 0, 60));
    }

    private function select(string $sql): array
    {
        global $DB;
        $DB->Clear();
        $set = $DB->DataSet($sql);
        $rows = [];
        while ($set->Next()) {
            $rows[] = $set->CurrentFieldSet();
        }
        return $rows;
    }

    /** @param array<string, int> $picks Row => Count */
    private function mage(array $picks, int $level = 2, bool $look = false, array $more = []): array
    {
        $out = [];
        foreach ($picks as $row => $count) {
            $out[] = ['Row' => "test-mage/$row", 'Count' => $count] + ($more[$row] ?? []);
        }
        return ['Format' => 1, 'Edition' => 'V9.10', 'Class' => 'test-mage', 'Level' => $level, 'LookThePart' => $look, 'Picks' => $out];
    }

    private function guard(array $picks, int $level = 2, bool $look = false): array
    {
        return ['Class' => 'Test Guard', 'Level' => $level, 'LookThePart' => $look, 'Picks' => $picks];
    }

    private function problems(array $list): array
    {
        $out = $this->lists->CheckList(['List' => $list]);
        $this->assertSame(ServiceErrorIds::Success, $out['Status']['Status'], json_encode($out));
        $this->assertSame($out['Problems'] === [], $out['Legal']);
        return array_column($out['Problems'], 'Text');
    }

    public function testMagicPoints(): void
    {
        $this->assertSame([], $this->problems($this->mage(['1/zap' => 2, '2/glow' => 1])));
        $this->assertSame(['Available' => 10, 'Spent' => 7], $this->lists->CheckList(['List' => $this->mage(['1/zap' => 2, '2/glow' => 1])])['MagicPoints']);
        // 6 points at 2nd level: there are 5, or 6 with Look The Part, whatever is left at 1st
        $this->assertSame(['Level 2 and higher costs 6 points, and there are 5.'], $this->problems($this->mage(['2/glow' => 2])));
        $this->assertSame([], $this->problems($this->mage(['2/glow' => 2], 2, true)));
        // Points of 2nd level may be spent at 1st
        $this->assertSame([], $this->problems($this->mage(['1/boom' => 10])));
        $this->assertCount(1, $this->problems($this->mage(['1/boom' => 11])));
    }

    public function testLimits(): void
    {
        $this->assertSame(['Zap was bought 5 times, the most allowed is 4.'], $this->problems($this->mage(['1/zap' => 5])));
        $this->assertSame('Glow needs level 2.', $this->problems($this->mage(['2/glow' => 1], 1))[0]);
        $this->assertSame(['test-mage/3/fly is not on the Test Mage list.'], $this->problems($this->mage(['3/fly' => 1])));
    }

    public function testArchetypeChangesCostsAndForbids(): void
    {
        $this->assertSame(9, $this->lists->CheckList(['List' => $this->mage(['1/zap' => 1, '2/glow' => 4, '2/miser' => 1])])['MagicPoints']['Spent']);
        $this->assertSame(['Miser does not allow Boom.'], $this->problems($this->mage(['1/boom' => 1, '2/miser' => 1])));
    }

    public function testExperienced(): void
    {
        $on = fn (string $row, int $times): array => [$row => ['Experienced' => $times]];
        $this->assertSame([], $this->problems($this->mage(['1/zap' => 2, '1/practised' => 1], 2, false, $on('1/zap', 1))));
        $this->assertSame(['Experienced was bought 1 time(s) and used 0 time(s).'], $this->problems($this->mage(['1/zap' => 1, '1/practised' => 1])));
        $this->assertCount(1, $this->problems($this->mage(['1/zap' => 1, '1/practised' => 2], 2, false, $on('1/zap', 2))));
        $this->assertCount(1, $this->problems($this->mage(['1/boom' => 1, '1/practised' => 1], 2, false, $on('1/boom', 1))));
        $this->assertCount(2, $this->problems($this->mage(['1/boom' => 1], 2, false, $on('1/boom', 1))));
    }

    public function testMartialPicksByName(): void
    {
        // Dodge at 1st level is always there, so without Look The Part 'Dodge' at 2nd is found by its Level
        $out = $this->lists->CheckList(['List' => $this->guard([['Ability' => 'dODGE', 'Level' => 2], ['Ability' => 'Shove', 'Level' => 'ltp']], 2, true)]);
        $this->assertSame([], $out['Problems']);
        $this->assertNull($out['MagicPoints']);
        $this->assertSame(['test-guard/2/dodge', 'test-guard/ltp/shove'], array_column($out['List']['Picks'], 'Row'));
        $this->assertSame([2, 'ltp'], array_column($out['List']['Picks'], 'Level'));
        $this->assertSame('V9.10', $out['List']['Edition']);

        $this->assertStringContainsString('send its Level too', $this->problems($this->guard([['Ability' => 'Shove']]))[0]);
        $this->assertStringContainsString('always has it', $this->problems($this->guard([['Ability' => 'Dodge', 'Level' => 1]]))[0]);
        $this->assertStringContainsString('needs Look The Part', $this->problems($this->guard([['Row' => 'test-guard/ltp/shove']]))[0]);
        $this->assertStringContainsString('only 1 of', $this->problems($this->guard([['Row' => 'test-guard/2/shove'], ['Row' => 'test-guard/2/dodge']]))[0]);
        $this->assertCount(1, $this->problems($this->guard([['Row' => 'test-guard/ltp/shove'], ['Row' => 'test-guard/ltp/dodge']], 2, true)));
        $this->assertSame(['Shove may only be picked once.'], $this->problems($this->guard([['Row' => 'test-guard/2/shove', 'Count' => 2]])));
    }

    public function testPicksByAmtgardId(): void
    {
        $out = $this->lists->CheckList(['List' => $this->guard([['AbilityId' => 60506, 'Level' => 2], ['AbilityId' => '60507', 'Level' => 'ltp']], 2, true)]);
        $this->assertSame([], $out['Problems']);
        $this->assertSame([[60506, 2], [60507, 'ltp']], array_map(fn ($p) => [$p['AbilityId'], $p['Level']], $out['List']['Picks']));
        // The id decides, whatever else the app sends with it
        $out = $this->lists->CheckList(['List' => ['Picks' => [['AbilityId' => 60501, 'Ability' => 'Boom', 'Row' => 'test-mage/1/boom', 'Count' => 5]]] + $this->mage([])]);
        $this->assertSame([['AbilityId' => 60501, 'Level' => 1, 'Row' => 'test-mage/1/zap', 'Text' => 'Zap was bought 5 times, the most allowed is 4.']], $out['Problems']);
        $this->assertSame(['Ability 60599 (Fly) is not on the Test Guard list.'], $this->problems($this->guard([['AbilityId' => 60599, 'Ability' => 'Fly']])));
        $this->assertStringContainsString('send its Level too', $this->problems($this->guard([['AbilityId' => 60507]]))[0]);
    }

    /** One id, two editions: each list is checked by the rules it was made with. */
    public function testTheSameAbilityInAnotherEdition(): void
    {
        $this->run_sql("INSERT INTO ork_rop_edition VALUES (#2, '9.20', 'V9.20', '2099-02-01', 0, '1.0.0', 5, 1, 'points', 'spreads', 'c')");
        $this->run_sql("INSERT INTO ork_rop_class (rop_class_id, edition_id, class_id, sort_order, slug, name, kind, description, examples, garb_text,
            sash_color, armor_max_points, shield_max_size, ltp_text, ltp_magic_points, ltp_choose, printed_pages, source_file) VALUES
            (#3, #2, 777, 1, 'test-mage', 'Test Mage', 'magic-user', 'd', 'e', 'g', 'plaid', 0, NULL, '1 extra', 1, NULL, '1-2', 'x.md')");
        $this->run_sql("INSERT INTO ork_rop_ability (rop_ability_id, edition_id, ability_id, slug, name, kind, type, school, effect, source_file)
            VALUES (#8, #2, 60501, 'big-zap', 'Big Zap', 'ability', 'Verbal', 'Flame', 'y', 'x.md')");
        $this->run_sql("INSERT INTO ork_rop_class_ability (class_ability_id, rop_class_id, rop_ability_id, slug, source, sort_order, level, cost, max_purchases, category)
            VALUES (#11, #3, #8, 'test-mage/1/big-zap', 'purchase', 1, 1, 1, 6, 'magical')");
        $list = ['Picks' => [['AbilityId' => 60501, 'Level' => 1, 'Count' => 5]]] + $this->mage([]);
        $this->assertSame(['Zap was bought 5 times, the most allowed is 4.'], $this->problems($list));
        $new = $this->lists->CheckList(['List' => ['Edition' => 'V9.20'] + $list]);
        $this->assertSame([true, 5, 'Big Zap'], [$new['Legal'], $new['MagicPoints']['Spent'], $new['List']['Picks'][0]['Name']]);
        // Reports of both count the same ability
        foreach (['V9.10' => 1, 'V9.20' => 5] as $edition => $count) {
            $picks = [['AbilityId' => 60501, 'Count' => $count]];
            $this->assertTrue($this->lists->SubmitList(['List' => ['Edition' => $edition, 'Picks' => $picks] + $list, 'ListKey' => "key-$edition", 'Client' => 'Testgard'])['Stored']);
        }
        $stored = $this->select('SELECT l.edition, p.pick_count FROM ork_rop_list_report_row p JOIN ork_rop_list_report l USING (list_report_id) WHERE p.ability_id = 60501 ORDER BY l.edition');
        $this->assertEquals([['9.10', 1], ['9.20', 5]], array_map('array_values', $stored));
    }

    /** A form post sends strings, and a JSON string is the easy way for everyone else. */
    public function testEveryWayToSendAListIsTheSame(): void
    {
        $list = $this->mage(['1/zap' => 2, '1/practised' => 1], 2, true, ['1/zap' => ['Experienced' => 1]]);
        $want = $this->lists->CheckList(['List' => $list]);
        $this->assertTrue($want['Legal']);
        $form = $list;
        array_walk_recursive($form, function (&$value) {
            $value = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        });
        $this->assertSame($want, $this->lists->CheckList(['List' => $form]));
        $this->assertSame($want, $this->lists->CheckList(['List' => json_encode($list)]));
        $this->assertSame($want, $this->lists->CheckList(['List' => $want['List']]));
        $sent = json_decode(JsonServer::Encode($want), true);
        $this->assertSame($want, $this->lists->CheckList(['List' => $sent['List']]));
    }

    public function testBadInputIsAnErrorNotAGuess(): void
    {
        $good = $this->mage(['1/zap' => 1]);
        $bad = [
            null, [], '', '{', '"x"', str_repeat(' ', 30000) . json_encode($good), ['Format' => 2] + $good, ['Edition' => 'V1.00'] + $good, ['Edition' => 9.1] + $good,
            ['Class' => 'nobody'] + $good, ['Class' => ['x']] + $good, ['Class' => ''] + $good, ['Level' => 7] + $good, ['Level' => '2.5'] + $good, ['LookThePart' => 'maybe'] + $good,
            ['LookThePart' => [1]] + $good, ['Picks' => 'x'] + $good, ['Picks' => ['x']] + $good, ['Picks' => [[]]] + $good, ['Picks' => [['Row' => ['x']]]] + $good,
            ['Picks' => [['Row' => 'x', 'Count' => -1]]] + $good, ['Picks' => [['Row' => 'x', 'Count' => 1.5]]] + $good, ['Picks' => [['Ability' => 'Zap', 'Level' => 9]]] + $good,
            ['Picks' => [['AbilityId' => 'zap']]] + $good, ['Picks' => [['AbilityId' => 1.5]]] + $good, ['Picks' => [['AbilityId' => [1]]]] + $good, ['Picks' => [['AbilityId' => 0]]] + $good,
            ['Picks' => array_fill(0, 101, ['Row' => 'test-mage/1/zap'])] + $good,
        ];
        foreach ($bad as $list) {
            $out = $this->lists->CheckList(['List' => $list]);
            $this->assertSame(['Status'], array_keys($out), substr((string) json_encode($list), 0, 200));
            $this->assertSame(ServiceErrorIds::InvalidParameter, $out['Status']['Status']);
        }
        $this->assertSame(ServiceErrorIds::InvalidParameter, $this->lists->CheckList()['Status']['Status']);
    }

    public function testSubmitStoresTheListAndNothingAboutThePlayer(): void
    {
        $before = count($this->select('SELECT * FROM ork_rop_list_report'));
        $list = $this->mage(['1/zap' => 2, '1/practised' => 1], 2, true, ['1/zap' => ['Experienced' => 1]]) + ['Name' => 'Bob Smith'];
        $out = $this->lists->SubmitList(['List' => $list, 'ListKey' => self::KEY, 'Client' => 'Testgard/1.0', 'Token' => 'secret']);
        $this->assertTrue($out['Stored'], json_encode($out));
        $reports = $this->select('SELECT * FROM ork_rop_list_report ORDER BY list_report_id DESC');
        $this->assertCount($before + 1, $reports);
        $id = $reports[0]['list_report_id'];
        unset($reports[0]['list_report_id']);
        $this->assertEquals([
            'client' => 'Testgard', 'list_key_hash' => hash('sha256', self::KEY), 'edition' => '9.10', 'class_slug' => 'test-mage', 'level' => 2,
            'look_the_part' => 1, 'reported_on' => $this->select('SELECT CURDATE() AS d')[0]['d'],
        ], $reports[0]);
        $rows = "SELECT ability_id, level, pick_count, experienced_count FROM ork_rop_list_report_row WHERE list_report_id = $id ORDER BY ability_id";
        $this->assertEquals([[60501, 1, 2, 1], [60504, 1, 1, 0]], array_map('array_values', $this->select($rows)));

        // The same key replaces the report, also from a newer version of the app and through the header
        $_SERVER['HTTP_X_ORK_CLIENT'] = 'Testgard/2.1 (Android)';
        $this->assertTrue($this->lists->SubmitList(['List' => $this->mage(['1/boom' => 1], 1), 'ListKey' => self::KEY])['Stored']);
        $this->assertCount($before + 1, $this->select('SELECT * FROM ork_rop_list_report'));
        $this->assertEquals([[60503, 1, 1, 0]], array_map('array_values', $this->select($rows)));

        // Another app's lists are its own
        $this->assertTrue($this->lists->SubmitList(['List' => $this->mage(['1/boom' => 1]), 'ListKey' => self::KEY, 'Client' => 'Other App'])['Stored']);
        $this->assertCount($before + 2, $this->select('SELECT * FROM ork_rop_list_report'));
    }

    public function testWhatIsNotStored(): void
    {
        $before = $this->select('SELECT COUNT(*) AS n FROM ork_rop_list_report');
        $send = fn (array $list, array $more = []): array => $this->lists->SubmitList($more + ['List' => $list, 'ListKey' => self::KEY, 'Client' => 'Testgard']);
        $good = $this->mage(['1/zap' => 1]);

        $illegal = $send($this->mage(['1/zap' => 5]));
        $this->assertSame([ServiceErrorIds::Success, false, false], [$illegal['Status']['Status'], $illegal['Legal'], $illegal['Stored']]);
        $empty = $send($this->mage([]));
        $this->assertSame([true, false, 'The list is empty.'], [$empty['Legal'], $empty['Stored'], $empty['NotStoredReason']]);
        foreach ([['ListKey' => ''], ['ListKey' => 'short'], ['ListKey' => ['x']], ['ListKey' => self::KEY . "\n"], ['Client' => ''], ['Client' => ' /2.0'], ['List' => null]] as $more) {
            $this->assertSame(ServiceErrorIds::InvalidParameter, $send($good, $more)['Status']['Status'], json_encode($more));
        }
        $this->lists->CheckList(['List' => $good, 'ListKey' => self::KEY, 'Client' => 'Testgard']);
        $this->assertSame($before, $this->select('SELECT COUNT(*) AS n FROM ork_rop_list_report'));
    }

    /** Errata may delete a line; reports about it stay. */
    public function testReloadingTheRulesKeepsReports(): void
    {
        $this->assertTrue($this->lists->SubmitList(['List' => $this->mage(['1/boom' => 1]), 'ListKey' => self::KEY, 'Client' => 'Testgard'])['Stored']);
        $this->run_sql("DELETE FROM ork_rop_edition WHERE version = '9.10'");
        $this->assertCount(1, $this->select("SELECT * FROM ork_rop_list_report_row WHERE ability_id = 60503"));
    }

    public function testOnlyTheServiceMethodsAreReachable(): void
    {
        $public = array_values(array_filter(get_class_methods('SpellList'), fn ($m) => JsonServer::IsExposed('SpellList', $m)));
        $this->assertSame(['CheckList', 'SubmitList'], $public);
    }
}
