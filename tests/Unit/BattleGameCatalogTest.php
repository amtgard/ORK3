<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * BattleGameCatalog: vocabulary widths, validation, derived totals and the
 * summary line (battle game library spec 6.3, README 5.5 and 7).
 */
final class BattleGameCatalogTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../fixtures/battlegames/';

    /** Constant name and the column width its keys must fit (README 7, COLUMN_WIDTHS). */
    public static function widthProvider(): array
    {
        $w = [
            'ORIGIN_KINDS' => 20, 'RULES_VERSIONS' => 16, 'COUNT_BASIS' => 10, 'TEAM_STRUCTURES' => 28,
            'TEAM_FORMATIONS' => 24, 'TEAM_SWITCHING' => 20, 'ROLE_ROTATION' => 18, 'WIN_METRICS' => 20,
            'ROUND_STRUCTURES' => 24, 'ROUND_RESETS' => 24, 'SETUP_EFFORT' => 10, 'LIVES_MODES' => 20,
            'RESPAWN_TRIGGERS' => 24, 'RESPAWN_LOCATIONS' => 20, 'RESPAWN_STARTS' => 24, 'DEAD_ZONES' => 24,
            'REFRESH_TRIGGERS' => 24, 'REFRESH_SCOPES' => 20, 'HEALING' => 20, 'CLASSES_MODES' => 16,
            'TRISTATE' => 10, 'ARMOR' => 14, 'SHIELDS' => 14, 'WEAPON_RULES' => 20, 'BATTLE_CATEGORIES' => 18,
            'ROLEPLAY' => 10, 'AUDIENCES' => 12, 'TEAM_COLORS' => 12, 'TEAM_SIDES' => 12, 'TEAM_SIZE_MODES' => 12,
            'ROLE_FILLED_BY' => 16, 'ROLE_COUNT_MODES' => 16, 'OBJECTIVE_TYPES' => 24, 'OBJECTIVE_ROLES' => 12,
            'RESTRICTION_KINDS' => 16, 'RESTRICTION_RULES' => 12, 'PER' => 8, 'PROP_KINDS' => 16, 'ZONE_KINDS' => 16,
            'STAFF_ROLES' => 20, 'CREDIT_ROLES' => 16, 'MODES' => 20, 'PURPOSES' => 24,
        ];
        $out = [];
        foreach ($w as $const => $width) {
            $out[$const] = [$const, $width];
        }
        return $out;
    }

    #[DataProvider('widthProvider')]
    public function testEveryKeyFitsItsColumn(string $const, int $width): void
    {
        $keys = BattleGameCatalog::keys($const);
        $this->assertNotEmpty($keys, $const);
        foreach ($keys as $k) {
            $this->assertLessThanOrEqual($width, strlen((string) $k), "$const key '$k' is wider than its column ($width)");
        }
    }

    public function testActivityActionsFitTheirColumn(): void
    {
        foreach (['create', 'copy', 'delete', 'visibility', 'link_on', 'link_off', 'link_regen', 'unshare', 'release', 'remove', 'restore'] as $a) {
            $this->assertLessThanOrEqual(16, strlen($a));
        }
    }

    public function testEveryEnumSpecResolves(): void
    {
        $checked = 0;
        foreach (BattleGameCatalog::CORE_FIELDS as $f => $spec) {
            $checked += $this->assertEnumSpec($spec, $f);
        }
        foreach (BattleGameCatalog::CHILD_LISTS + BattleGameCatalog::SET_LISTS as $list => $def) {
            foreach ($def['fields'] ?? [] as $f => $spec) {
                $checked += $this->assertEnumSpec($spec, "$list.$f");
            }
        }
        $this->assertGreaterThan(40, $checked);
    }

    private function assertEnumSpec(array $spec, string $where): int
    {
        if ($spec[0] !== 'enum') {
            return 0;
        }
        $this->assertTrue(defined(BattleGameCatalog::class . '::' . $spec[1]), "$where names missing constant {$spec[1]}");
        return 1;
    }

    public function testNoKeyIsUnset(): void
    {
        foreach (array_keys(BattleGameCatalog::forClient()) as $name) {
            if ($name === 'unset' || !is_array(BattleGameCatalog::forClient()[$name])) {
                continue;
            }
            $this->assertNotContains('unset', BattleGameCatalog::keys($name), $name);
        }
    }

    public function testEveryLabelNonEmpty(): void
    {
        foreach (BattleGameCatalog::forClient() as $name => $value) {
            if ($name === 'unset' || !is_array($value) || in_array($name, ['MODE_ALL', 'LIMITS', 'CORE_FIELDS', 'CORE_ORDERED_PAIRS', 'CHILD_LISTS', 'SET_LISTS', 'MODE_DEFAULTS', 'MODE_GROUPS', 'TRISTATE_ORDER', 'REFRESH_VALUE_UNITS', 'VISIBILITY_RANK', 'WIN_TARGET_METRICS', 'OBJECTIVE_TYPES', 'TEAM_COLORS', 'FIELD_ELEMENT_TYPES', 'LAYOUT_ELEMENT_TYPES', 'OBJECTIVE_MARKER', 'ZONE_LAYOUT_TYPE', 'SITE_RULE_CHECKS', 'SITE_RULES', 'MAP_SHAPES_AREA', 'map'], true)) {
                continue;
            }
            foreach ($value as $k => $label) {
                $this->assertIsString($label, "$name.$k");
                $this->assertNotSame('', $label, "$name.$k");
            }
        }
        foreach (BattleGameCatalog::OBJECTIVE_TYPES as $k => $t) {
            $this->assertNotSame('', $t['label'], $k);
        }
        foreach (BattleGameCatalog::TEAM_COLORS as $k => $t) {
            $this->assertNotSame('', $t['label'], $k);
        }
    }

    // ------------------------------------------------------------ objectives

    public function testObjectiveDefaultsApplied(): void
    {
        [$clean, $err] = BattleGameCatalog::validateObjective('capture_flag', []);
        $this->assertSame([], $err);
        $this->assertSame(1, $clean['flags_per_team']);
        $this->assertTrue($clean['own_flag_home']);
        $this->assertNull($clean['captures_to_win']);
    }

    public function testObjectiveBounds(): void
    {
        $this->assertArrayHasKey('captures_to_win', BattleGameCatalog::validateObjective('capture_flag', ['captures_to_win' => 0])[1]);
        $this->assertArrayHasKey('captures_to_win', BattleGameCatalog::validateObjective('capture_flag', ['captures_to_win' => 51])[1]);
        [$clean, $err] = BattleGameCatalog::validateObjective('capture_flag', ['captures_to_win' => 50]);
        $this->assertSame([], $err);
        $this->assertSame(50, $clean['captures_to_win']);
    }

    public function testObjectiveUnknownParamDropped(): void
    {
        [$clean] = BattleGameCatalog::validateObjective('capture_flag', ['captures_to_win' => 3, 'evil' => 'x']);
        $this->assertArrayNotHasKey('evil', $clean);
    }

    public function testObjectiveBoolCoercion(): void
    {
        [$clean, $err] = BattleGameCatalog::validateObjective('capture_flag', ['own_flag_home' => '0']);
        $this->assertSame([], $err);
        $this->assertFalse($clean['own_flag_home']);
        [$clean] = BattleGameCatalog::validateObjective('kill_count', ['points_by_role' => '1']);
        $this->assertTrue($clean['points_by_role']);
        $this->assertArrayHasKey('own_flag_home', BattleGameCatalog::validateObjective('capture_flag', ['own_flag_home' => 'maybe'])[1]);
    }

    public function testObjectiveEnumRejected(): void
    {
        $this->assertArrayHasKey('scoring', BattleGameCatalog::validateObjective('control_points', ['scoring' => 'nope'])[1]);
        $this->assertSame([], BattleGameCatalog::validateObjective('control_points', ['scoring' => 'ticks'])[1]);
    }

    public function testObjectiveUnknownType(): void
    {
        $this->assertSame([[], ['type' => 'Pick an objective type.']], BattleGameCatalog::validateObjective('nonsense', []));
    }

    public function testObjectiveParamsStoredAsObject(): void
    {
        [$clean] = BattleGameCatalog::validateObjective('last_player_standing', ['x' => 1]);
        $this->assertSame('{}', json_encode($clean));
        [$clean] = BattleGameCatalog::validateObjective('last_player_standing', 'not an array');
        $this->assertSame('{}', json_encode($clean));
    }

    public function testObjectiveTextTooLong(): void
    {
        $this->assertArrayHasKey('carrier_rule', BattleGameCatalog::validateObjective('capture_flag', ['carrier_rule' => str_repeat('a', 121)])[1]);
    }

    // ------------------------------------------------------------------ core

    public function testCoreTitleRequired(): void
    {
        [, $err] = BattleGameCatalog::validateCore(['title' => '   ']);
        $this->assertSame('This is required.', $err['core.title']);
    }

    public function testCoreTextTooLong(): void
    {
        [, $err] = BattleGameCatalog::validateCore(['title' => str_repeat('a', 121)]);
        $this->assertArrayHasKey('core.title', $err);
        [, $err] = BattleGameCatalog::validateCore(['title' => str_repeat('a', 120)]);
        $this->assertArrayNotHasKey('core.title', $err);
    }

    public function testCoreIntBounds(): void
    {
        $this->assertArrayHasKey('core.players_min', BattleGameCatalog::validateCore(['title' => 'x', 'players_min' => 0])[1]);
        $this->assertArrayHasKey('core.players_min', BattleGameCatalog::validateCore(['title' => 'x', 'players_min' => 2001])[1]);
        [$clean, $err] = BattleGameCatalog::validateCore(['title' => 'x', 'players_min' => '12', 'players_max' => '']);
        $this->assertSame([], $err);
        $this->assertSame(12, $clean['players_min']);
        $this->assertNull($clean['players_max']);
        $this->assertArrayHasKey('core.players_min', BattleGameCatalog::validateCore(['title' => 'x', 'players_min' => '1.5'])[1]);
    }

    public function testCoreOrderedPairs(): void
    {
        [, $err] = BattleGameCatalog::validateCore(['title' => 'x', 'players_min' => 10, 'players_max' => 4]);
        $this->assertSame('Must be at least the minimum.', $err['core.players_max']);
        [, $err] = BattleGameCatalog::validateCore(['title' => 'x', 'players_min' => 4, 'players_max' => 4]);
        $this->assertArrayNotHasKey('core.players_max', $err);
    }

    public function testCoreUnsetAccepted(): void
    {
        [$clean, $err] = BattleGameCatalog::validateCore(['title' => 'x', 'team_structure' => 'unset']);
        $this->assertSame([], $err);
        $this->assertSame('unset', $clean['team_structure']);
        [$clean] = BattleGameCatalog::validateCore(['title' => 'x']);
        $this->assertSame('unset', $clean['lives_mode']);
        $this->assertSame('total', $clean['count_basis']);
        $this->assertSame('none', $clean['team_switching']);
    }

    public function testCoreUnsetRefusedWhereNotAllowed(): void
    {
        [, $err] = BattleGameCatalog::validateCore(['title' => 'x', 'count_basis' => 'unset']);
        $this->assertArrayHasKey('core.count_basis', $err);
        [, $err] = BattleGameCatalog::validateCore(['title' => 'x', 'lives_mode' => 'bogus']);
        $this->assertArrayHasKey('core.lives_mode', $err);
    }

    public function testCoreUrlScheme(): void
    {
        foreach (['javascript:alert(1)', 'ftp://x.org/a', 'example.org'] as $bad) {
            $this->assertArrayHasKey('core.rules_url', BattleGameCatalog::validateCore(['title' => 'x', 'rules_url' => $bad])[1], $bad);
        }
        $this->assertSame([], BattleGameCatalog::validateCore(['title' => 'x', 'rules_url' => 'https://example.org/rules'])[1]);
        $this->assertSame([], BattleGameCatalog::validateCore(['title' => 'x', 'rules_url' => ''])[1]);
    }

    public function testCoreUnknownKeyDropped(): void
    {
        [$clean] = BattleGameCatalog::validateCore(['title' => 'x', 'owner_mundane_id' => 5, 'visibility' => 'public', 'rev' => 9]);
        $this->assertArrayNotHasKey('owner_mundane_id', $clean);
        $this->assertArrayNotHasKey('visibility', $clean);
        $this->assertSame(array_keys(BattleGameCatalog::CORE_FIELDS), array_keys($clean));
    }

    public function testCoreMarkdownAndBoolAndFlag(): void
    {
        [$clean, $err] = BattleGameCatalog::validateCore(['title' => 'x', 'rules_md' => "a\r\nb", 'description_md' => '  ', 'uneven_ok' => '1', 'is_modifier' => true, 'running_heavy' => '']);
        $this->assertSame([], $err);
        $this->assertSame("a\nb", $clean['rules_md']);
        $this->assertNull($clean['description_md']);
        $this->assertSame(1, $clean['uneven_ok']);
        $this->assertSame(1, $clean['is_modifier']);
        $this->assertNull($clean['running_heavy']);
        $this->assertArrayHasKey('core.rules_md', BattleGameCatalog::validateCore(['title' => 'x', 'rules_md' => str_repeat('a', 20001)])[1]);
        $this->assertArrayHasKey('core.uneven_ok', BattleGameCatalog::validateCore(['title' => 'x', 'uneven_ok' => 'maybe'])[1]);
    }

    /** Review M2: a Markdown field under the character cap can still overflow a TEXT column in bytes. */
    public function testCoreMarkdownByteLimitForWideCharacters(): void
    {
        $err = BattleGameCatalog::validateCore(['title' => 'x', 'rules_md' => str_repeat("\u{1F600}", 20000)])[1];
        $this->assertArrayHasKey('core.rules_md', $err);
        $this->assertArrayNotHasKey('core.rules_md', BattleGameCatalog::validateCore(['title' => 'x', 'rules_md' => str_repeat("\u{1F600}", 10000)])[1]);
    }

    /** Review N6: a list posted as a non-array is an error, not "delete every row". */
    public function testListPostedAsNonArrayIsAnError(): void
    {
        foreach (['teams', 'roles', 'modes', 'tags', 'purposes'] as $list) {
            $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], $list => 'x'], []);
            $this->assertSame('Bad list.', $r['errors'][$list] ?? null, $list);
        }
        $this->assertSame([], BattleGameCatalog::validateDocument(['core' => ['title' => 'x']], [])['errors']);
        $this->assertSame([], BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'teams' => []], [])['errors']);
    }

    public function testCoreControlCharactersRemoved(): void
    {
        [$clean] = BattleGameCatalog::validateCore(['title' => "A\x00B\x07C\tD"]);
        $this->assertSame('ABCD', $clean['title']);
    }

    // ----------------------------------------------------------------- lists

    private function teams(int $n): array
    {
        $rows = [];
        for ($i = 1; $i <= $n; $i++) {
            $rows[] = ['key' => 'n' . $i, 'name' => 'Team ' . $i];
        }
        return $rows;
    }

    public function testListRowCap(): void
    {
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'teams' => $this->teams(13)], []);
        $this->assertArrayHasKey('teams', $r['errors']);
        $this->assertCount(12, $r['doc']['teams']);
    }

    public function testListForeignIdRejected(): void
    {
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'teams' => [['id' => 999, 'name' => 'A']]], ['teams' => [5]]);
        $this->assertArrayHasKey('teams.0', $r['errors']);
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'teams' => [['id' => 5, 'name' => 'A']]], ['teams' => [5]]);
        $this->assertArrayNotHasKey('teams.0', $r['errors']);
        $this->assertSame(5, $r['doc']['teams'][0]['id']);
    }

    public function testListIdWinsOverKeyAndNeitherIsAnError(): void
    {
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'teams' => [['id' => 5, 'key' => 'zz', 'name' => 'A'], ['name' => 'B']]], ['teams' => [5]]);
        $this->assertArrayNotHasKey('teams.0', $r['errors']);
        $this->assertArrayNotHasKey('key', $r['doc']['teams'][0]);
        $this->assertSame('Row has no id or key.', $r['errors']['teams.1']);
    }

    public function testListDuplicateKey(): void
    {
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'teams' => [['key' => 'a', 'name' => 'A'], ['key' => 'a', 'name' => 'B'], ['key' => 'BAD KEY', 'name' => 'C']]], []);
        $this->assertSame('Duplicate row key.', $r['errors']['teams.1']);
        $this->assertArrayHasKey('teams.2', $r['errors']);
    }

    public function testOneRemainderTeam(): void
    {
        $teams = [['key' => 'a', 'name' => 'A', 'size_mode' => 'remainder'], ['key' => 'b', 'name' => 'B', 'size_mode' => 'remainder']];
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'teams' => $teams], []);
        $this->assertArrayHasKey('teams.1.size_mode', $r['errors']);
        $this->assertArrayNotHasKey('teams.0.size_mode', $r['errors']);
    }

    public function testFreeForAllWithTeamRowsIsNotAnError(): void
    {
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x', 'team_structure' => 'free_for_all'], 'teams' => $this->teams(2)], []);
        $this->assertSame([], $r['errors']);
        $this->assertCount(2, $r['doc']['teams']);
    }

    public function testRestrictionClassNeedsClassId(): void
    {
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'restrictions' => [['key' => 'a', 'kind' => 'class', 'rule' => 'banned']]], []);
        $this->assertSame('Pick a class.', $r['errors']['restrictions.0.class_id']);
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'restrictions' => [['key' => 'a', 'kind' => 'class', 'class_id' => 4, 'rule' => 'banned']]], []);
        $this->assertSame([], $r['errors']);
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'restrictions' => [['key' => 'a', 'kind' => 'equipment', 'rule' => 'banned']]], []);
        $this->assertSame('Say what is restricted.', $r['errors']['restrictions.0.subject']);
    }

    public function testRestrictionLimitedNeedsCount(): void
    {
        $row = ['key' => 'a', 'kind' => 'equipment', 'subject' => 'Bows', 'rule' => 'limited'];
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'restrictions' => [$row]], []);
        $this->assertSame('How many?', $r['errors']['restrictions.0.limit_count']);
        $row['limit_count'] = 2;
        $this->assertSame([], BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'restrictions' => [$row]], [])['errors']);
    }

    public function testCreditNeedsSomeone(): void
    {
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'credits' => [['key' => 'a', 'role' => 'adapter']]], []);
        $this->assertSame('Name someone or a group.', $r['errors']['credits.0.person_name']);
        foreach ([['person_name' => 'Dex'], ['mundane_id' => 7], ['group_text' => 'Park A']] as $who) {
            $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'credits' => [['key' => 'a', 'role' => 'adapter'] + $who]], []);
            $this->assertSame([], $r['errors']);
        }
    }

    public function testRefToPostedTeamKey(): void
    {
        $doc = ['core' => ['title' => 'x'], 'teams' => [['key' => 'n1', 'name' => 'Blue']], 'roles' => [['key' => 'r1', 'name' => 'Captain', 'team_id' => 'n1']]];
        $r = BattleGameCatalog::validateDocument($doc, []);
        $this->assertSame([], $r['errors']);
        $this->assertSame('n1', $r['doc']['roles'][0]['team_id']);
    }

    public function testRefToUnknownTeam(): void
    {
        $doc = ['core' => ['title' => 'x'], 'teams' => [['key' => 'n1', 'name' => 'Blue']], 'roles' => [['key' => 'r1', 'name' => 'Captain', 'team_id' => 'zz']]];
        $this->assertArrayHasKey('roles.0.team_id', BattleGameCatalog::validateDocument($doc, [])['errors']);
    }

    public function testRefToExistingTeamById(): void
    {
        $doc = ['core' => ['title' => 'x'], 'teams' => [['id' => 5, 'name' => 'Blue']], 'zones' => [['key' => 'z', 'kind' => 'base', 'name' => 'Base', 'team_id' => 5]]];
        $r = BattleGameCatalog::validateDocument($doc, ['teams' => [5]]);
        $this->assertSame([], $r['errors']);
        $this->assertSame(5, $r['doc']['zones'][0]['team_id']);
    }

    public function testRefToRemovedExistingTeam(): void
    {
        $doc = ['core' => ['title' => 'x'], 'teams' => [['key' => 'n1', 'name' => 'New']], 'roles' => [['key' => 'r1', 'name' => 'Captain', 'team_id' => 5]]];
        $this->assertArrayHasKey('roles.0.team_id', BattleGameCatalog::validateDocument($doc, ['teams' => [5]])['errors']);
    }

    public function testObjectiveParamErrorKeys(): void
    {
        $doc = ['core' => ['title' => 'x'], 'objectives' => [['key' => 'o', 'type' => 'capture_flag', 'params' => ['captures_to_win' => 99]]]];
        $this->assertArrayHasKey('objectives.0.params.captures_to_win', BattleGameCatalog::validateDocument($doc, [])['errors']);
        $doc['objectives'][0]['type'] = 'nope';
        $this->assertArrayHasKey('objectives.0.type', BattleGameCatalog::validateDocument($doc, [])['errors']);
    }

    public function testChildEnumDefaultsAndNullable(): void
    {
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'teams' => [['key' => 'a', 'name' => 'A']], 'props' => [['key' => 'p', 'kind' => 'bell', 'label' => 'Bell']]], []);
        $this->assertSame([], $r['errors']);
        $t = $r['doc']['teams'][0];
        $this->assertSame('team', $t['side']);
        $this->assertSame('even', $t['size_mode']);
        $this->assertNull($t['lives_mode']);
        $this->assertSame('game', $r['doc']['props'][0]['quantity_per']);
        $this->assertSame(1, $r['doc']['props'][0]['required']);
        $this->assertSame(0, $r['doc']['props'][0]['anchored']);
    }

    public function testVariantPlayerPair(): void
    {
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'variants' => [['key' => 'v', 'title' => 'V', 'players_min' => 8, 'players_max' => 4]]], []);
        $this->assertArrayHasKey('variants.0.players_max', $r['errors']);
    }

    public function testModesPurposesTags(): void
    {
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'],
            'modes' => [['mode' => 'ditch'], ['mode' => 'ditch'], ['mode' => 'bogus']],
            'purposes' => ['casual', 'casual', 'bogus'], 'tags' => ['flag', 'Flag']], []);
        $this->assertSame('Each mode can be listed once.', $r['errors']['modes.1.mode']);
        $this->assertArrayHasKey('modes.2.mode', $r['errors']);
        $this->assertArrayHasKey('purposes.2', $r['errors']);
        $this->assertSame(['casual'], $r['doc']['purposes']);
        $this->assertSame(['flag'], $r['doc']['tags']);
        $this->assertSame('works', $r['doc']['modes'][0]['fit']);
    }

    public function testTagNormalization(): void
    {
        $this->assertSame('capture the flag', BattleGameCatalog::normalizeTag('  Capture  The Flag!! '));
        $this->assertNull(BattleGameCatalog::normalizeTag(str_repeat('a', 31)));
        $this->assertSame(str_repeat('a', 30), BattleGameCatalog::normalizeTag(str_repeat('a', 30)));
        $this->assertNull(BattleGameCatalog::normalizeTag('!!!'));
        $this->assertSame('re-enactment 2', BattleGameCatalog::normalizeTag('Re-enactment 2'));
        $tags = array_map(static fn($i) => 'tag' . $i, range(1, 9));
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x'], 'tags' => $tags], []);
        $this->assertSame('At most 8 tags.', $r['errors']['tags']);
        $this->assertCount(8, $r['doc']['tags']);
    }

    // -------------------------------------------------------- mode defaults

    public static function modeDefaultProvider(): array
    {
        $cases = json_decode((string) file_get_contents(self::FIXTURES . 'mode-defaults.json'), true);
        $out = [];
        foreach ($cases as $c) {
            $out[$c['name']] = [$c];
        }
        return $out;
    }

    #[DataProvider('modeDefaultProvider')]
    public function testModeDefaultsFixture(array $case): void
    {
        $r = BattleGameCatalog::applyModeDefaults($case['core'], $case['modes']);
        ksort($r['set']);
        $expected = $case['expected']['set'];
        ksort($expected);
        $this->assertSame($expected, $r['set']);
        $this->assertSame($case['expected']['mixed'], $r['mixed']);
    }

    public function testModeDefaultsFillOnlyUnset(): void
    {
        $r = BattleGameCatalog::applyModeDefaults(['magic' => 'allowed'], ['ditch']);
        $this->assertArrayNotHasKey('magic', $r['set']);
        $this->assertSame('none', $r['set']['projectiles']);
    }

    public function testModeDefaultsMostPermissive(): void
    {
        $r = BattleGameCatalog::applyModeDefaults([], ['militia', 'full_class']);
        $this->assertArrayNotHasKey('projectiles', $r['set']);
        $this->assertSame('allowed', $r['set']['magic']);
        $this->assertContains('magic', $r['mixed']);
    }

    public function testModeDefaultsSkipModesWithoutDefaults(): void
    {
        $this->assertSame(['set' => [], 'mixed' => []], BattleGameCatalog::applyModeDefaults([], ['ditch', 'scenario']));
    }

    public function testModeDefaultsAgreeOnly(): void
    {
        $r = BattleGameCatalog::applyModeDefaults([], ['ditch', 'militia']);
        $this->assertSame('none', $r['set']['classes_mode']);
        $this->assertArrayNotHasKey('armor', $r['set']);
    }

    public function testModeDefaultsAcceptModeRows(): void
    {
        $r = BattleGameCatalog::applyModeDefaults([], [['mode' => 'ditch', 'fit' => 'designed']]);
        $this->assertSame('unbreakable', $r['set']['shields']);
    }

    public function testConsistencyErrors(): void
    {
        $e = BattleGameCatalog::consistencyErrors(['magic' => 'required'], ['ditch', 'militia']);
        $this->assertArrayHasKey('core.magic', $e);
        $e = BattleGameCatalog::consistencyErrors(['projectiles' => 'required'], ['ditch']);
        $this->assertArrayHasKey('core.projectiles', $e);
        $this->assertSame([], BattleGameCatalog::consistencyErrors(['projectiles' => 'required'], ['ditch', 'militia']));
        $e = BattleGameCatalog::consistencyErrors(['classes_mode' => 'all'], ['militia']);
        $this->assertArrayHasKey('core.classes_mode', $e);
        $this->assertSame([], BattleGameCatalog::consistencyErrors(['classes_mode' => 'unset'], ['militia']));
        $this->assertSame([], BattleGameCatalog::consistencyErrors(['magic' => 'required', 'projectiles' => 'required', 'classes_mode' => 'all'], ['full_class']));
        $this->assertSame([], BattleGameCatalog::consistencyErrors(['magic' => 'required'], []));
    }

    public function testDocumentIncludesConsistencyErrors(): void
    {
        $r = BattleGameCatalog::validateDocument(['core' => ['title' => 'x', 'magic' => 'required'], 'modes' => [['mode' => 'ditch']]], []);
        $this->assertArrayHasKey('core.magic', $r['errors']);
    }

    // ------------------------------------------------- totals and summaries

    public function testDeriveAnchored(): void
    {
        $this->assertNull(BattleGameCatalog::deriveAnchored([]));
        $this->assertSame(0, BattleGameCatalog::deriveAnchored([['anchored' => 0], ['anchored' => 0]]));
        $this->assertSame(1, BattleGameCatalog::deriveAnchored([['anchored' => 0], ['anchored' => 1]]));
    }

    public function testDeriveTotalsClamps(): void
    {
        $this->assertSame([2000, 2000], BattleGameCatalog::deriveTotals(['count_basis' => 'per_team', 'players_min' => 2000, 'players_max' => 2000, 'team_structure' => 'two_team'], [], []));
    }

    public static function summaryProvider(): array
    {
        $out = [];
        foreach (json_decode((string) file_get_contents(self::FIXTURES . 'summary-lines.json'), true) as $c) {
            $out[$c['name']] = [$c];
        }
        return $out;
    }

    #[DataProvider('summaryProvider')]
    public function testTotals(array $case): void
    {
        $this->assertSame($case['totals'], BattleGameCatalog::deriveTotals($case['core'], $case['teams'], $case['roles']));
    }

    #[DataProvider('summaryProvider')]
    public function testSummaryLines(array $case): void
    {
        $this->assertSame($case['line'], BattleGameCatalog::summaryLine($case['core'], $case['modes'], $case['teams'], $case['objectives']));
    }

    public static function researchProvider(): array
    {
        $out = [];
        foreach (json_decode((string) file_get_contents(self::FIXTURES . 'research-examples.json'), true) as $c) {
            $out[$c['name']] = [$c];
        }
        return $out;
    }

    public function testResearchExamplesCountAndTypes(): void
    {
        $this->assertGreaterThanOrEqual(15, count(self::researchProvider()));
    }

    #[DataProvider('researchProvider')]
    public function testResearchExamples(array $case): void
    {
        $r = BattleGameCatalog::validateDocument($case['doc'], []);
        $this->assertSame([], $r['errors'], $case['name']);
        $d = $r['doc'];
        $totals = BattleGameCatalog::deriveTotals($d['core'], $d['teams'], $d['roles']);
        $this->assertSame($case['totals'], $totals);
        $core = $d['core'] + ['total_min' => $totals[0], 'total_max' => $totals[1]];
        $this->assertSame($case['line'], BattleGameCatalog::summaryLine($core, $d['modes'], $d['teams'], $d['objectives']));
        foreach ($d['objectives'] as $o) {
            $this->assertNotSame('custom', $o['type']);
        }
    }

    public function testForClientIsJsonSafe(): void
    {
        $json = json_encode(BattleGameCatalog::forClient(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('"OBJECTIVE_TYPES"', $json);
        $this->assertStringContainsString('"unset":"Not stated"', $json);
        $this->assertStringNotContainsString('CHILD_ENUM_DEFAULTS', $json);
    }

    /** The JS tests read this file; a catalogue change without regenerating it must fail here. */
    public function testClientFixtureCurrent(): void
    {
        $fresh = json_encode(BattleGameCatalog::forClient(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $this->assertSame($fresh, (string) file_get_contents(self::FIXTURES . 'catalog.json'), 'Regenerate tests/fixtures/battlegames/catalog.json (see the phase 1 plan, Task 7 Step 2).');
    }

    // ----- Phase 5: the map catalogue ------------------------------------------------------------

    public function testMapCatalogMatchesCommittedCopy(): void
    {
        $this->assertJsonStringEqualsJsonFile(
            ORK3_ROOT . '/tests/fixtures/battlegame-maps/catalog-map.json',
            json_encode(BattleGameCatalog::mapCatalog()),
            'Regenerate with php tools/battlegame/dump-map-catalog.php > tests/fixtures/battlegame-maps/catalog-map.json'
        );
    }

    // ----- Phase 6: layouts -----------------------------------------------------------------------

    public function testLayoutTypesKeysShapesAndReferencesAreKnown(): void
    {
        $this->assertSame(['zones', 'structures', 'markers'], array_keys(BattleGameCatalog::LAYOUT_ELEMENT_TYPES));
        foreach (BattleGameCatalog::LAYOUT_ELEMENT_TYPES as $layer => $types) {
            foreach ($types as $key => [$label, $shapes, $refs]) {
                $this->assertLessThanOrEqual(24, strlen($key), $key);
                $this->assertNotSame('', $label);
                $this->assertNotSame([], $shapes, $key);
                foreach ($shapes as $s) {
                    $this->assertContains($s, ['cells', 'rect', 'line', 'polygon', 'point'], $key);
                }
                foreach ($refs as $r) {
                    $this->assertContains($r, ['team', 'objective', 'zone', 'seq'], $key);
                }
                if ($layer === 'zones') {
                    $this->assertSame([], array_diff($shapes, BattleGameCatalog::MAP_SHAPES_AREA), 'zones are areas');
                }
            }
        }
    }

    public function testObjectiveMarkerAndZoneLayoutTypeResolve(): void
    {
        foreach (BattleGameCatalog::OBJECTIVE_MARKER as $objective => $marker) {
            $this->assertArrayHasKey($objective, BattleGameCatalog::OBJECTIVE_TYPES);
            $this->assertArrayHasKey($marker, BattleGameCatalog::LAYOUT_ELEMENT_TYPES['markers']);
        }
        foreach (BattleGameCatalog::OBJECTIVE_TYPES as $key => $def) {
            // The objective's own default map marker (README 7) is one a layout can hold.
            $this->assertArrayHasKey(BattleGameCatalog::OBJECTIVE_MARKER[$key] ?? 'objective', BattleGameCatalog::LAYOUT_ELEMENT_TYPES['markers'], $key);
        }
        foreach (BattleGameCatalog::ZONE_LAYOUT_TYPE as $kind => $type) {
            $this->assertArrayHasKey($kind, BattleGameCatalog::ZONE_KINDS);
            $this->assertTrue(isset(BattleGameCatalog::LAYOUT_ELEMENT_TYPES['zones'][$type]) || isset(BattleGameCatalog::LAYOUT_ELEMENT_TYPES['markers'][$type]), $type);
        }
    }

    public function testTeamColoursKeepPhaseOnesKeysAndCarryAGlyph(): void
    {
        $this->assertSame(['red', 'blue', 'green', 'yellow', 'orange', 'sky', 'purple', 'black'], array_keys(BattleGameCatalog::TEAM_COLORS));
        $glyphs = [];
        foreach (BattleGameCatalog::TEAM_COLORS as $key => $c) {
            $this->assertMatchesRegularExpression('/^#[0-9A-F]{6}$/', $c['light'], $key);
            $this->assertMatchesRegularExpression('/^#[0-9A-F]{6}$/', $c['dark'], $key);
            $this->assertContains($c['shape'], ['circle', 'square', 'triangle', 'diamond', 'pentagon', 'hexagon', 'star', 'cross'], $key);
            $glyphs[$c['shape']] = true;
        }
        $this->assertCount(8, $glyphs, 'colour is never the only signal');
        $map = BattleGameCatalog::mapCatalog();
        $this->assertSame(array_keys(BattleGameCatalog::TEAM_COLORS), array_keys($map['team_colors']));
    }

    public function testSiteRuleChecksUseKnownRulesAndLayoutLimitsExist(): void
    {
        foreach (BattleGameCatalog::SITE_RULE_CHECKS as $rule => $switches) {
            $this->assertArrayHasKey($rule, BattleGameCatalog::SITE_RULES);
            $this->assertNotSame([], $switches);
        }
        foreach (['layouts_per_game', 'warn_spawn_ft', 'warn_spawn_enemy_ft', 'warn_imbalance_pct', 'warn_density_sqft', 'ring_ft_max', 'seq_max', 'field_rule_batch', 'layout_name'] as $k) {
            $this->assertGreaterThan(0, BattleGameCatalog::LIMITS[$k], $k);
        }
        $this->assertSame(6, BattleGameCatalog::LIMITS['layouts_per_game']);
        $map = BattleGameCatalog::mapCatalog();
        foreach (['layout_types', 'objective_marker', 'zone_layout_type', 'team_colors', 'site_rule_checks'] as $k) {
            $this->assertArrayHasKey($k, $map);
        }
    }

    public function testSiteRuleKeysFitColumn(): void
    {
        foreach (BattleGameCatalog::SITE_RULES as $key => [$label, $level, $value]) {
            $this->assertLessThanOrEqual(20, strlen($key), $key);
            $this->assertNotSame('', $label);
            $this->assertContains($level, ['hard', 'soft', 'info'], $key);
            $this->assertContains($value, ['none', 'int', 'text'], $key);
        }
    }

    public function testFieldTypesKeysFitAndShapesKnown(): void
    {
        $this->assertSame(['terrain', 'features'], array_keys(BattleGameCatalog::FIELD_ELEMENT_TYPES));
        $seen = [];
        foreach (BattleGameCatalog::FIELD_ELEMENT_TYPES as $layer => $types) {
            foreach ($types as $key => [$label, $shapes]) {
                $this->assertLessThanOrEqual(20, strlen($key), $key);
                $this->assertNotSame('', $label);
                $this->assertNotSame([], $shapes, $key);
                foreach ($shapes as $shape) {
                    $this->assertContains($shape, ['cells', 'rect', 'line', 'polygon', 'point'], $key);
                }
                $seen[$key][] = $layer;
            }
        }
        // `other` is the only key allowed in more than one layer (it is not: features only), so keys are unique.
        foreach ($seen as $key => $layers) {
            $this->assertCount(1, $layers, $key);
        }
        foreach (BattleGameCatalog::FIELD_SURFACES as $key => $label) {
            $this->assertLessThanOrEqual(12, strlen($key), $key);
        }
        $this->assertSame(5, BattleGameCatalog::CELL_FT);
    }

    public function testForClientCarriesMap(): void
    {
        $c = BattleGameCatalog::forClient();
        $this->assertSame(5, $c['map']['cell_ft']);
        $this->assertSame(262144, $c['map']['limits']['map_doc_bytes']);
        $this->assertArrayHasKey('FIELD_ELEMENT_TYPES', $c);
    }

    public function testOwnerTypesMatchTheMigrationEnum(): void
    {
        $sql = (string) file_get_contents(__DIR__ . '/../../db-migrations/2026-12-18-battle-game-org-owned-games.sql');
        $this->assertSame(1, preg_match("/owner_type ENUM\\(([^)]*)\\)/", $sql, $m));
        $values = array_map(static fn(string $v): string => trim($v, " '"), explode(',', $m[1]));
        $this->assertSame($values, array_keys(BattleGameCatalog::OWNER_TYPES));
    }

    public function testGamesPerOrgLimit(): void
    {
        $this->assertArrayHasKey('games_per_org', BattleGameCatalog::LIMITS);
        $this->assertSame(500, BattleGameCatalog::LIMITS['games_per_org']);
        $this->assertSame(300, BattleGameCatalog::LIMITS['games_per_owner']);
    }
}
