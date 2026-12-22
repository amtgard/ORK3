<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Phase 2, Task 1: the DB-free helpers behind sharing and searching: the share check,
 * tag and filter normalisation, the FULLTEXT query sanitiser and the profanity scan.
 */
final class BattleGameSearchPureTest extends TestCase
{
    /** A document that passes the share check. */
    private static function complete(): array
    {
        return [
            'core' => [
                'title' => 'Ring the Bell', 'summary' => 'Strike the bell first', 'players_min' => 6,
                'team_structure' => 'two_team', 'lives_mode' => 'single', 'respawn_trigger' => 'none',
            ],
            'modes'      => [['mode' => 'ditch', 'fit' => 'designed']],
            'objectives' => [['type' => 'strike_target', 'role' => 'win']],
            'tags'       => ['bell'],
        ];
    }

    // ---------------------------------------------------------------- shareProblems

    public function testCompleteDocumentHasNoProblems(): void
    {
        $this->assertSame([], BattleGame::shareProblems(self::complete()));
    }

    public static function missingProvider(): array
    {
        return [
            'title'            => ['core.title', 'Add a title.'],
            'summary'          => ['core.summary', 'Add the objective in one line.'],
            'modes'            => ['modes', 'Pick at least one mode.'],
            'players_min'      => ['core.players_min', 'Say the minimum number of players.'],
            'team_structure'   => ['core.team_structure', 'Say how the teams work.'],
            'lives_mode'       => ['core.lives_mode', 'Say how many lives players have.'],
            'respawn_trigger'  => ['core.respawn_trigger', "Say how players come back (or that they don't)."],
            'objectives'       => ['objectives', 'Add at least one objective.'],
        ];
    }

    #[DataProvider('missingProvider')]
    public function testEachMissingItemIsReportedAlone(string $field, string $message): void
    {
        $doc = self::complete();
        if (strpos($field, 'core.') === 0) {
            $key = substr($field, 5);
            $doc['core'][$key] = in_array($key, ['team_structure', 'lives_mode', 'respawn_trigger'], true) ? 'unset' : ($key === 'players_min' ? null : '');
        } else {
            $doc[$field] = [];
        }
        $this->assertSame([['field' => $field, 'message' => $message]], BattleGame::shareProblems($doc));
    }

    public function testBlankTitleAndMissingKeysCountAsMissing(): void
    {
        $p = BattleGame::shareProblems(['core' => ['title' => '   ']]);
        $fields = array_column($p, 'field');
        $this->assertSame(['core.title', 'core.summary', 'modes', 'core.players_min', 'core.team_structure', 'core.lives_mode', 'core.respawn_trigger', 'objectives'], $fields);
    }

    // ---------------------------------------------------------------- normalizeTags

    public function testNormalizeTagsFromStringAndArray(): void
    {
        $this->assertSame(['flag', 'classic'], BattleGame::normalizeTags('Flag, flag , CLASSIC'));
        $this->assertSame(['flag', 'classic'], BattleGame::normalizeTags(['Flag', 'flag', ' Classic ', '', '!!!']));
        $this->assertSame([], BattleGame::normalizeTags(null));
        $this->assertSame([], BattleGame::normalizeTags(42));
    }

    public function testNormalizeTagsCapsAtEight(): void
    {
        $this->assertCount(8, BattleGame::normalizeTags('a1,a2,a3,a4,a5,a6,a7,a8,a9,a10'));
    }

    // ---------------------------------------------------------------- normalizeFilters

    private static function nf(array $raw): array
    {
        return BattleGame::normalizeFilters($raw);
    }

    public function testFilterDefaults(): void
    {
        $f = self::nf([]);
        $this->assertSame('', $f['q']);
        $this->assertSame('all', $f['scope']);
        $this->assertSame(0, $f['scope_park_id']);
        $this->assertSame(0, $f['scope_kingdom_id']);
        $this->assertSame([], $f['purpose']);
        $this->assertSame([], $f['tag']);
        $this->assertNull($f['players']);
        $this->assertNull($f['team_structure']);
        $this->assertSame([], $f['mode']);
        $this->assertFalse($f['no_archery']);
        $this->assertFalse($f['include_unset']);
        $this->assertSame('recent', $f['sort']);
        $this->assertSame(1, $f['page']);
        $this->assertSame(BattleGameCatalog::LIMITS['page_size'], $f['per_page']);
        $this->assertSame('', $f['credit']);
        $this->assertNull($f['credit_id']);
        $this->assertNull($f['class_id']);
        $this->assertNull($f['class_rule']);
    }

    public function testFilterUnknownKeysAreDropped(): void
    {
        $this->assertArrayNotHasKey('evil', self::nf(['evil' => 'x']));
    }

    public function testFilterQueryTextIsTrimmedCappedAndScrubbed(): void
    {
        $this->assertSame('bell', self::nf(['q' => "  bel\x00l\x07 "])['q']);
        $this->assertSame(100, mb_strlen(self::nf(['q' => str_repeat('é', 500)])['q']));
        $this->assertSame('', self::nf(['q' => ['x']])['q']);
    }

    public function testFilterScope(): void
    {
        foreach (['all', 'mine', 'saved', 'park', 'kingdom', 'public', 'removed', 'held'] as $s) {
            $this->assertSame($s, self::nf(['scope' => $s])['scope']);
        }
        $this->assertSame('saved', self::nf(['scope' => 'saved'])['scope'], 'phase 3 adds the Saved tab');
        $this->assertSame('all', self::nf(['scope' => 'bogus'])['scope']);
        $this->assertSame(5, self::nf(['scope_park_id' => '5'])['scope_park_id']);
        $this->assertSame(0, self::nf(['scope_park_id' => '-5'])['scope_park_id']);
        $this->assertSame(0, self::nf(['scope_kingdom_id' => 'x'])['scope_kingdom_id']);
    }

    public function testFilterListsAcceptArraysAndCommaStrings(): void
    {
        $this->assertSame(['ditch'], self::nf(['mode' => 'ditch,bogus'])['mode']);
        $this->assertSame(['ditch', 'militia'], self::nf(['mode' => ['ditch', 'militia', 'ditch']])['mode']);
        $this->assertSame(['casual', 'competitive'], self::nf(['purpose' => 'casual, competitive'])['purpose']);
        $this->assertSame(['classless'], self::nf(['mode_group' => 'classless,nope'])['mode_group']);
        $this->assertSame(['capture_flag'], self::nf(['objective' => ['capture_flag', 'x']])['objective']);
        $this->assertSame(['flag', 'classic'], self::nf(['tag' => 'Flag,classic'])['tag']);
    }

    public function testFilterListsAreCappedAtTwenty(): void
    {
        $many = implode(',', array_fill(0, 40, 'ditch'));
        $this->assertSame(['ditch'], self::nf(['mode' => $many])['mode']);
        $tags = implode(',', array_map(static fn ($i) => 'tag' . $i, range(1, 40)));
        $this->assertLessThanOrEqual(8, count(self::nf(['tag' => $tags])['tag']));
        $purposes = array_keys(BattleGameCatalog::PURPOSES);
        $this->assertLessThanOrEqual(20, count(self::nf(['purpose' => $purposes])['purpose']));
    }

    public function testFilterIntegers(): void
    {
        $this->assertSame(8, self::nf(['players' => '8'])['players']);
        $this->assertNull(self::nf(['players' => '0'])['players']);
        $this->assertNull(self::nf(['players' => '99999'])['players']);
        $this->assertNull(self::nf(['players' => 'x'])['players']);
        $this->assertSame(3, self::nf(['complexity_max' => '3'])['complexity_max']);
        $this->assertNull(self::nf(['complexity_max' => '6'])['complexity_max']);
        $this->assertNull(self::nf(['intensity_max' => '0'])['intensity_max']);
        $this->assertSame(0, self::nf(['reeves' => '0'])['reeves']);
        $this->assertNull(self::nf(['reeves' => '51'])['reeves']);
        $this->assertSame(30, self::nf(['max_minutes' => '30'])['max_minutes']);
        $this->assertNull(self::nf(['max_minutes' => '1441'])['max_minutes']);
        $this->assertSame(9, self::nf(['credit_id' => '9'])['credit_id']);
        $this->assertNull(self::nf(['credit_id' => '0'])['credit_id']);
        $this->assertSame(4, self::nf(['class_id' => '4'])['class_id']);
    }

    public function testFilterCatalogueKeys(): void
    {
        $f = self::nf(['team_structure' => 'two_team', 'lives_mode' => 'bogus', 'win_metric' => 'points', 'battle_category' => 'woods',
            'audience' => 'newcomer', 'setup_effort' => 'heavy', 'class_rule' => 'banned']);
        // "Best for" is two yes/no flags now (game-wright-09): the old single audience filter is gone, the switches remain.
        $this->assertArrayNotHasKey('audience', $f);
        $this->assertSame('two_team', $f['team_structure']);
        $this->assertNull($f['lives_mode']);
        $this->assertSame('points', $f['win_metric']);
        $this->assertSame('woods', $f['battle_category']);
        $this->assertSame('heavy', $f['setup_effort']);
        $this->assertSame('banned', $f['class_rule']);
        $this->assertNull(self::nf(['class_rule' => 'x'])['class_rule']);
        // unset is not a catalogue key, so it cannot be filtered on
        $this->assertNull(self::nf(['team_structure' => 'unset'])['team_structure']);
    }

    public function testFilterSwitches(): void
    {
        $names = ['no_archery', 'nothing_thrown', 'no_siege', 'no_casters', 'wants_archery', 'nothing_staked', 'youth', 'newcomer', 'include_unset', 'hide_modifiers'];
        foreach ($names as $n) {
            foreach (['1', 1, true, 'on'] as $yes) {
                $this->assertTrue(self::nf([$n => $yes])[$n], $n);
            }
            foreach (['0', 0, false, '', 'no', null] as $no) {
                $this->assertFalse(self::nf([$n => $no])[$n], $n);
            }
        }
    }

    public function testFilterCredit(): void
    {
        $this->assertSame(80, mb_strlen(self::nf(['credit' => str_repeat('a', 200)])['credit']));
        $this->assertSame('Dex', self::nf(['credit' => ' Dex '])['credit']);
    }

    public function testFilterSortAndPaging(): void
    {
        $this->assertSame('title', self::nf(['sort' => 'title'])['sort']);
        $this->assertSame('recent', self::nf(['sort' => 'bogus'])['sort']);
        $this->assertSame('recent', self::nf(['sort' => 'fit'])['sort'], 'fit needs players');
        $this->assertSame('fit', self::nf(['sort' => 'fit', 'players' => '8'])['sort']);
        $this->assertSame('copies', self::nf(['sort' => 'copies'])['sort']);
        $this->assertSame('saves', self::nf(['sort' => 'saves'])['sort']);
        $this->assertSame('recent', self::nf(['sort' => 'popular'])['sort']);
        $this->assertSame(100, self::nf(['per_page' => '500'])['per_page']);
        $this->assertSame(25, self::nf(['per_page' => '0'])['per_page']);
        $this->assertSame(1, self::nf(['page' => '0'])['page']);
        $this->assertSame(3, self::nf(['page' => '3'])['page']);
        $this->assertSame(100000, self::nf(['page' => '99999999999999999999'])['page']);
    }

    public function testTheDefaultSortIsBestFitOnceAPlayerCountIsSet(): void
    {
        $n = fn (array $raw) => BattleGame::normalizeFilters($raw)['sort'];
        $this->assertSame('recent', $n([]));
        $this->assertSame('fit', $n(['players' => '14']));
        $this->assertSame('fit', $n(['players' => '14', 'sort' => '']));
        $this->assertSame('recent', $n(['players' => '14', 'sort' => 'recent']));
        $this->assertSame('title', $n(['players' => '14', 'sort' => 'title']));
        $this->assertSame('recent', $n(['sort' => 'fit']));
        $this->assertSame('fit', $n(['players' => '14', 'sort' => 'nonsense']));
        $this->assertSame('recent', $n(['players' => '0']));
    }

    public function testFilterNormalisationIsIdempotent(): void
    {
        $f = self::nf(['q' => 'bell', 'mode' => 'ditch', 'players' => '8', 'sort' => 'fit', 'no_archery' => '1', 'tag' => 'flag']);
        $this->assertSame($f, self::nf($f));
    }

    // ---------------------------------------------------------------- fulltextQuery

    public static function ftProvider(): array
    {
        return [
            ['capture', '+capture*'],
            ['Ring the Bell', '+ring* +bell*'],
            ['win by 2', '+win*'],
            ['+evil -"drop"', '+evil* +drop*'],
            ['a', null],
            ['the of', null],
            ["O'Brien", "+o'brien*"],
            ['  ', null],
            ['', null],
            ["'quoted'", '+quoted*'],
            ['(flag) ~ <base> @ www', '+flag* +base*'],
            ['one-two', '+one* +two*'],
        ];
    }

    #[DataProvider('ftProvider')]
    public function testFulltextQuery(string $q, ?string $expected): void
    {
        $this->assertSame($expected, BattleGame::fulltextQuery($q));
    }

    public function testFulltextQueryKeepsAtMostEightWords(): void
    {
        $q = BattleGame::fulltextQuery('aaa bbb ccc ddd eee fff ggg hhh iii jjj');
        $this->assertSame(8, count(explode(' ', (string) $q)));
    }

    // ---------------------------------------------------------------- profanityErrors

    private static function badWord(): string
    {
        foreach (file(__DIR__ . '/../../system/lib/ork3/data/profanity-words.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $t = trim($line);
            if ($t !== '' && $t[0] !== '#' && preg_match('/^[a-z]{4,}$/', $t)) {
                return $t;
            }
        }
        self::fail('no usable word in the profanity list');
    }

    public function testProfanityErrorsNameTheField(): void
    {
        $w = self::badWord();
        $this->assertTrue((new ProfanityFilter())->firstMatch($w) !== null, 'the filter should know its own list');
        $doc = self::complete() + ['teams' => [['name' => 'Red'], ['name' => $w]]];
        $e = BattleGame::profanityErrors($doc);
        $this->assertSame(['teams.1.name' => ProfanityFilter::ERROR_MESSAGE], $e);
    }

    public function testProfanityErrorsCoverTheReadmeList(): void
    {
        $w = self::badWord();
        $doc = ['core' => ['title' => $w, 'aliases' => $w, 'summary' => $w, 'origin_text' => $w, 'tie_breaker' => $w, 'out_term' => $w, 'alive_call' => $w, 'rules_md' => $w, 'players_note' => $w],
            'tags' => ['fine', $w],
            'teams' => [['name' => $w]], 'roles' => [['name' => $w]], 'objects' => [['name' => $w]], 'zones' => [['name' => $w]],
            'objectives' => [['label' => $w]], 'props' => [['label' => $w]], 'variants' => [['title' => $w, 'description_md' => $w]],
            'credits' => [['person_name' => $w, 'person_title' => $w, 'group_text' => $w]]];
        $keys = array_keys(BattleGame::profanityErrors($doc));
        sort($keys);
        $expected = ['core.title', 'core.aliases', 'core.summary', 'core.origin_text', 'core.tie_breaker', 'core.out_term', 'core.alive_call',
            'tags.1', 'teams.0.name', 'roles.0.name', 'objects.0.name', 'zones.0.name', 'objectives.0.label', 'props.0.label',
            'variants.0.title', 'credits.0.person_name', 'credits.0.person_title', 'credits.0.group_text'];
        sort($expected);
        $this->assertSame($expected, $keys, 'Markdown and notes are never scanned');
    }

    public function testCleanDocumentHasNoProfanityErrors(): void
    {
        $this->assertSame([], BattleGame::profanityErrors(self::complete()));
    }

    public function testFitSortOrdersItsCandidatesByHowWellTheyHoldTheHeadcount(): void
    {
        $m = new ReflectionMethod(BattleGame::class, 'fitHoldsSql');
        $m->setAccessible(true);
        $sql = $m->invoke(null, 20);
        // The range holding 20 comes first, then the ideal range holding 20; both are descending booleans ending in a comma.
        $this->assertStringContainsString('g.total_min <= 20', $sql);
        $this->assertStringContainsString('g.total_max >= 20', $sql);
        $this->assertStringContainsString('COALESCE(g.players_ideal_min, 0) <= 20', $sql);
        $this->assertStringContainsString('COALESCE(g.players_ideal_max, 65535) >= 20', $sql);
        $this->assertSame(2, substr_count($sql, ') DESC, '));
        $this->assertStringEndsWith(', ', $sql);
    }
}
