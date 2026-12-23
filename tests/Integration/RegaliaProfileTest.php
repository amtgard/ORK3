<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Regalia.php';
require_once DIR_UI . 'controller/controller.Regalia.php';

/**
 * The owner's Regalia Preferences profile: only the player writes it, a save is
 * all-or-nothing, and a value's "updated" date moves only when the value does.
 */
final class RegaliaProfileTest extends TestCase
{
    private const BACKDATED = '2020-01-02 03:04:05';

    private RegaliaFixture $fixture;
    private int $park = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture = RegaliaFixture::create();
        $this->park    = $this->fixture->firstParkId();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function player(string $suffix = 'wearer'): int
    {
        return $this->fixture->addPlayer($this->park, $suffix)['mundane_id'];
    }

    private function valueRows(int $playerId): int
    {
        return $this->fixture->count('regalia_value', 'mundane_id = ' . $playerId);
    }

    private function profileRows(int $playerId): int
    {
        return $this->fixture->count('regalia_profile', 'mundane_id = ' . $playerId);
    }

    private function stored(int $playerId, string $key, string $column): mixed
    {
        return $this->fixture->value('regalia_value', $column, "mundane_id = {$playerId} AND field_key = '{$key}'");
    }

    private function backdate(int $playerId): void
    {
        foreach (['regalia_value', 'regalia_profile'] as $table) {
            $this->fixture->pdo()->exec(
                'UPDATE ' . DB_PREFIX . $table . " SET updated_at = '" . self::BACKDATED . "' WHERE mundane_id = " . $playerId
            );
        }
    }

    private function connectionCharset(): string
    {
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet('SELECT @@character_set_client AS cs');
        $rs->Next();

        return (string) $rs->cs;
    }

    /** @param array<string, mixed> $input */
    private function save(int $me, array $input): array
    {
        return Regalia::save($me, $me, $input);
    }

    /** @param array<string, string> $fields */
    private function ok(int $me, array $fields, array $extra = []): array
    {
        $r = $this->save($me, ['Fields' => $fields] + $extra);
        $this->assertSame(0, $r['Status'], (string) json_encode($r));

        return $r;
    }

    private function backdateChecks(int $playerId, string $when): void
    {
        $this->fixture->pdo()->exec(
            'UPDATE ' . DB_PREFIX . "regalia_value SET checked_at = {$when}, updated_at = {$when} WHERE mundane_id = {$playerId}"
        );
    }

    public function testOwnerSavesAndReadsBack(): void
    {
        $me = $this->player();
        $charset = $this->connectionCharset();

        $r = $this->ok($me, ['sash_loop' => '62 1/2', 'general_notes' => "Pointed \u{1F409} \u{00D8}rn"], ['Unit' => 'in', 'Silhouette' => 'curved']);

        $this->assertSame('62 1/2', $r['Values']['sash_loop']['Value']);
        $profile = Regalia::load($me);
        $this->assertSame('curved', $profile['Silhouette']);
        $this->assertSame('in', $profile['Unit']);
        $this->assertSame(['sash_loop', 'general_notes'], array_keys($profile['Values']));
        $loop = $profile['Values']['sash_loop'];
        $this->assertSame(['62 1/2', '158.75000', '158.75'], [$loop['Value'], $loop['Cm'], $loop['Other']]);
        $this->assertFalse($loop['Confirmed']);
        $this->assertNotSame('', $loop['CheckedAt']);
        $this->assertSame("Pointed \u{1F409} \u{00D8}rn", $profile['Values']['general_notes']['Value']);
        $this->assertNull($profile['Values']['general_notes']['Cm']);
        $this->assertSame($charset, $this->connectionCharset());
    }

    public function testTextReadsBackExactly(): void
    {
        $me = $this->player();
        $text = "O'Brien's \\ \"best\" :name ? 100% -- ; \u{9F8D}\r\nsecond line";

        $this->ok($me, ['general_notes' => "  {$text}  ", 'head_sits' => 'high']);

        $values = Regalia::load($me)['Values'];
        $this->assertSame(str_replace("\r\n", "\n", $text), $values['general_notes']['Value']);
        $this->assertSame('high', $values['head_sits']['Value']);
    }

    public function testEmptyProfileReadsAsDefaults(): void
    {
        $this->assertSame(['Silhouette' => 'straight', 'Unit' => 'in', 'Values' => []], Regalia::load($this->player()));
    }

    public function testOnlyOwnerWrites(): void
    {
        $me = $this->player();
        $officer = $this->fixture->addParkOfficer($this->park);
        $admin = $this->fixture->addOrkAdmin($this->park);
        $input = ['Silhouette' => 'full', 'Fields' => ['chest' => '40']];

        foreach ([$officer, $admin, 0] as $uid) {
            $this->assertSame(3, Regalia::save($uid, $me, $input)['Status']);
        }
        $this->assertSame(3, Regalia::save(0, 0, $input)['Status']);
        $this->assertSame(3, Regalia::recheck(0)['Status']);
        $this->assertSame(3, Regalia::clearAll(0)['Status']);
        $this->assertSame(3, Regalia::hideCard(0)['Status']);
        $this->assertSame(0, $this->valueRows($me));
        $this->assertSame(0, $this->profileRows($me));
    }

    public function testViewGivesReadinessAndOnlyTheOwnerGetsNextAndStale(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');
        $officer = $this->fixture->addParkOfficer($this->park);
        $this->ok($me, ['head' => '22', 'sash_loop' => '60']);
        $this->backdateChecks($me, "'2020-01-02 03:04:05'");

        $mine = Regalia::view($me, $me);
        $this->assertSame(array_keys(RegaliaCatalog::fields()), $mine['VisibleKeys']);
        $this->assertSame(array_keys(RegaliaCatalog::PIECES), array_keys($mine['Readiness']));
        $this->assertSame('ready', $mine['Readiness']['circlet']['State']);
        $this->assertSame('hood_drape', $mine['Next']);
        $this->assertFalse($mine['NoReminders']);
        $this->assertSame(['head', 'sash_loop'], $mine['Stale']);

        $theirs = Regalia::view($officer, $me);
        $this->assertArrayNotHasKey('Next', $theirs);
        $this->assertArrayNotHasKey('Stale', $theirs);
        $this->assertArrayNotHasKey('NoReminders', $theirs);

        $this->assertSame(0, Regalia::assign($officer, $me, $maker, 'belt')['Status']);
        $job = Regalia::view($maker, $me);
        $this->assertSame(RegaliaCatalog::fieldsFor(['belt']), $job['VisibleKeys']);
        $this->assertSame(['belt'], array_keys($job['Readiness']));
    }

    public function testUnknownPlayerIsRefused(): void
    {
        $this->assertSame(1, Regalia::save(999999999, 999999999, ['Fields' => ['chest' => '40']])['Status']);
        $this->assertSame(0, $this->valueRows(999999999));
    }

    public function testOneBadValueBlocksAll(): void
    {
        $me = $this->player();

        $r = $this->save($me, ['Silhouette' => 'full', 'Unit' => 'cm', 'Fields' => ['chest' => '100', 'waist' => 'abc']]);

        $this->assertSame([1, 'waist'], [$r['Status'], $r['Field']]);
        $this->assertSame('I could not read that. Try 22 1/2 or 22.5.', $r['Error']);
        $this->assertSame('Put a space before the fraction, like 22 1/2.', $this->save($me, ['Fields' => ['waist' => '221/2']])['Error']);
        foreach (['-3', '0', '1000', "5' 13"] as $bad) {
            $this->assertSame('waist', $this->save($me, ['Fields' => ['waist' => $bad]])['Field'] ?? null, $bad);
        }
        $this->assertSame(0, $this->valueRows($me));
        $this->assertSame(0, $this->profileRows($me));
    }

    public function testAnUnusualValueAsksOnceThenStoresWithConfirm(): void
    {
        $me = $this->player();

        $r = $this->save($me, ['Fields' => ['chest' => '40', 'head' => '230']]);
        $this->assertSame(2, $r['Status']);
        $this->assertSame(['head', 'range', '230 in'], [$r['Field'], $r['Question'], $r['Typed']]);
        $this->assertArrayNotHasKey('Suggest', $r);
        $this->assertSame(0, $this->valueRows($me), 'nothing written');

        $unit = $this->save($me, ['Fields' => ['head' => '57']]);
        $this->assertSame([2, 'unit', '57 in', '57 cm'], [$unit['Status'], $unit['Question'], $unit['Typed'], $unit['Suggest']]);
        $this->ok($me, ['head' => $unit['Suggest']]);
        $this->assertSame('57.00000', $this->stored($me, 'head', 'length_cm'));
        $this->assertSame(0, (int) $this->stored($me, 'head', 'confirmed'));

        $this->ok($me, ['head' => '230'], ['Confirm' => ['head']]);
        $this->assertSame(1, (int) $this->stored($me, 'head', 'confirmed'));
        $this->assertTrue(Regalia::load($me)['Values']['head']['Confirmed']);
        // The same value is not asked about again.
        $this->ok($me, ['head' => '230']);
        // A change is asked about, and clears the confirmation when it is ordinary.
        $this->assertSame(2, $this->save($me, ['Fields' => ['head' => '231']])['Status']);
        $this->ok($me, ['head' => '22']);
        $this->assertSame(0, (int) $this->stored($me, 'head', 'confirmed'));
    }

    public function testSameValueRenewsCheckedOnly(): void
    {
        $me = $this->player();
        $this->ok($me, ['sash_loop' => '62.5', 'sash_side' => 'left']);
        $this->backdateChecks($me, "'" . self::BACKDATED . "'");

        $this->ok($me, ['sash_loop' => '62 1/2', 'sash_side' => 'left']);

        $this->assertSame(self::BACKDATED, $this->stored($me, 'sash_loop', 'updated_at'));
        $this->assertNotSame(self::BACKDATED, $this->stored($me, 'sash_loop', 'checked_at'));
        $this->assertSame(self::BACKDATED, $this->stored($me, 'sash_side', 'updated_at'));

        $this->ok($me, ['sash_loop' => '63']);
        $this->assertNotSame(self::BACKDATED, $this->stored($me, 'sash_loop', 'updated_at'));
    }

    public function testUnitSwitchKeepsValuesAndDates(): void
    {
        $me = $this->player();
        $this->ok($me, ['sash_loop' => '60 1/8'], ['Unit' => 'in']);
        $this->backdate($me);

        $this->assertSame(0, $this->save($me, ['Unit' => 'cm'])['Status']);

        $this->assertSame('152.71750', $this->stored($me, 'sash_loop', 'length_cm'));
        $this->assertSame(self::BACKDATED, $this->stored($me, 'sash_loop', 'updated_at'));
        $profile = Regalia::load($me);
        $this->assertSame('cm', $profile['Unit']);
        $this->assertSame('152.72', $profile['Values']['sash_loop']['Value']);
        $this->assertSame('60 1/8', $profile['Values']['sash_loop']['Other']);

        // No Unit in the input: the length parses in the stored unit.
        $this->ok($me, ['sash_loop' => '150']);
        $this->assertSame('150.00000', $this->stored($me, 'sash_loop', 'length_cm'));
    }

    public function testBlankDeletes(): void
    {
        $me = $this->player();
        $this->ok($me, ['chest' => '40', 'general_notes' => 'Pointed', 'head_sits' => 'high']);

        $this->ok($me, ['chest' => '', 'general_notes' => '   ']);

        $this->assertSame(['head_sits'], array_keys(Regalia::load($me)['Values']));
        $this->assertSame(1, $this->valueRows($me));
    }

    public function testSavingReportsWhatUnlockedAndWhatWasLost(): void
    {
        $me = $this->player();

        $r = $this->ok($me, ['head' => '22']);
        $this->assertSame(['headband', 'circlet', 'coronet', 'crown', 'hat'], $r['Unlocked']);
        $this->assertSame([], $r['Lost']);
        $this->assertSame('hood_drape', $r['Next']);
        $this->assertSame('ready', $r['Readiness']['circlet']['State']);

        $r = $this->ok($me, ['head' => '', 'sash_loop' => '60']);
        $this->assertSame(['headband', 'circlet', 'coronet', 'crown', 'hat'], $r['Lost']);
        $this->assertSame(['sash', 'baldric'], $r['Unlocked']);
    }

    public function testMultiChoicesAndAColorMovesBetweenTheLists(): void
    {
        $me = $this->player();
        $this->ok($me, ['fav_colors' => 'blue,red', 'avoid_materials' => 'metal,wool']);
        $values = Regalia::load($me)['Values'];
        $this->assertSame('red,blue', $values['fav_colors']['Value']);
        $this->assertSame('wool,metal', $values['avoid_materials']['Value']);

        $this->ok($me, ['avoid_colors' => 'red,green']);
        $values = Regalia::load($me)['Values'];
        $this->assertSame(['blue', 'red,green'], [$values['fav_colors']['Value'], $values['avoid_colors']['Value']]);

        $this->ok($me, ['fav_colors' => 'blue,green']);
        $this->assertSame('red', Regalia::load($me)['Values']['avoid_colors']['Value']);
        $this->ok($me, ['fav_colors' => 'red']);
        $this->assertArrayNotHasKey('avoid_colors', Regalia::load($me)['Values']);
    }

    public function testAStoredUnknownOptionOrKeyIsIgnored(): void
    {
        $me = $this->player();
        $this->fixture->pdo()->exec(
            'INSERT INTO ' . DB_PREFIX . "regalia_value (mundane_id, field_key, text_value) VALUES
             ({$me}, 'sash_side', 'any'), ({$me}, 'fav_colors', 'mauve,red'), ({$me}, 'hood_depth', 'deep'), ({$me}, 'metal', 'gold')"
        );

        $values = Regalia::load($me)['Values'];
        $this->assertSame(['metal', 'fav_colors'], array_keys($values));
        $this->assertSame('red', $values['fav_colors']['Value']);
    }

    public function testRejectsUnknownKeySilhouetteChoiceAndOverlongText(): void
    {
        $me = $this->player();
        $cases = [
            'shoe_size' => ['Fields' => ['shoe_size' => '9']],
            'Silhouette' => ['Silhouette' => 'seated'],
            'Unit' => ['Unit' => 'mm'],
            'sash_side' => ['Fields' => ['sash_side' => 'any']],
            'general_notes' => ['Fields' => ['general_notes' => str_repeat('a', 501)]],
            'fav_colors' => ['Fields' => ['fav_colors' => 'black,grey,white,brown,red,orange']],
            'avoid_colors' => ['Fields' => ['avoid_colors' => ['red']]],
            'avoid_materials' => ['Fields' => ['avoid_materials' => 'plastic']],
            'Fields' => ['Fields' => 'chest=40'],
            'Confirm' => ['Confirm' => 'head'],
            'NoReminders' => ['NoReminders' => 'maybe'],
        ];

        foreach ($cases as $field => $input) {
            $r = $this->save($me, $input);
            $this->assertSame(1, $r['Status'], $field);
            $this->assertSame($field, $r['Field'], $field);
        }
        $this->assertSame(0, $this->valueRows($me));
        $this->assertSame(0, $this->profileRows($me));

        $longest = str_repeat("\u{1F409}", 500);
        $this->ok($me, ['general_notes' => $longest]);
        $this->assertSame($longest, Regalia::load($me)['Values']['general_notes']['Value']);
    }

    public function testRecheckMarksOnlyOldSizesAndClearAllKeepsMakersAndUnit(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');
        Regalia::addMaker($me, $maker);
        $this->ok($me, ['head' => '22', 'sash_loop' => '60', 'general_notes' => 'hi'], ['Unit' => 'cm', 'Confirm' => ['head', 'sash_loop']]);
        $this->backdateChecks($me, "'" . self::BACKDATED . "'");
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "regalia_value SET checked_at = NOW() WHERE mundane_id = {$me} AND field_key = 'sash_loop'");

        $r = Regalia::recheck($me);

        $this->assertSame(0, $r['Status']);
        $this->assertSame([], Regalia::view($me, $me)['Stale']);
        $this->assertNotSame(self::BACKDATED, $this->stored($me, 'head', 'checked_at'));
        $this->assertSame(self::BACKDATED, $this->stored($me, 'head', 'updated_at'));
        $this->assertSame(self::BACKDATED, $this->stored($me, 'general_notes', 'checked_at'), 'measurements only');

        $r = Regalia::clearAll($me);
        $this->assertSame([0, [], 'head'], [$r['Status'], $r['Values'], $r['Next']]);
        $this->assertSame(0, $this->valueRows($me));
        $this->assertSame('cm', Regalia::load($me)['Unit']);
        $this->assertSame([$maker], array_column(Regalia::makers($me), 'MundaneId'));
    }

    public function testStarterCardStatesAndHiding(): void
    {
        $me = $this->player();
        $this->assertSame(['State' => 'none', 'Done' => 0], Regalia::starterCard($me));
        $this->ok($me, ['head' => '22', 'hood_drape' => '30']);
        $this->assertSame(['State' => 'started', 'Done' => 2, 'Missing' => ['sash_loop']], Regalia::starterCard($me));
        $this->ok($me, ['sash_loop' => '60']);
        $this->assertNull(Regalia::starterCard($me), 'complete and fresh');
        $this->backdateChecks($me, "'" . self::BACKDATED . "'");
        $this->assertSame(['State' => 'old', 'Done' => 3, 'Last' => '2020-01-02'], Regalia::starterCard($me));

        $this->assertSame(0, Regalia::hideCard($me)['Status']);
        $this->assertNull(Regalia::starterCard($me));
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "regalia_profile SET card_hidden_until = CURDATE() - INTERVAL 1 DAY WHERE mundane_id = {$me}");
        $this->assertNotNull(Regalia::starterCard($me));
        $this->ok($me, [], ['NoReminders' => '1']);
        $this->assertNull(Regalia::starterCard($me), 'opted out');

        $legend = $this->player('legend');
        $this->fixture->setLegend($legend, 2020);
        $this->assertNull(Regalia::starterCard($legend));
        $this->assertNull(Regalia::starterCard(0));
    }

    /**
     * The player's page is the same with and without a secret job: the
     * controller hands it no job, item or assignment data, and never asks.
     */
    public function testTheOwnersPageGetsNoJobItemOrAssignmentData(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');
        $officer = $this->fixture->addParkOfficer($this->park);
        $this->ok($me, ['head' => '22']);
        $model = new class () extends Model_Regalia {
            /** @var list<string> */
            public array $asked = [];

            public function list_for_player(int $uid, int $playerId): array
            {
                $this->asked[] = __FUNCTION__;

                return parent::list_for_player($uid, $playerId);
            }

            public function work_for(int $uid): array
            {
                $this->asked[] = __FUNCTION__;

                return parent::work_for($uid);
            }
        };
        $page = function () use ($me, $model): array {
            $controller = (new ReflectionClass(Controller_Regalia::class))->newInstanceWithoutConstructor();
            $controller->session = (object) ['user_id' => $me];
            $controller->data = [];
            $controller->Regalia = $model;
            $controller->profile((string) $me);

            return $controller->data;
        };

        $before = $page();
        $assigned = Regalia::assign($officer, $me, $maker, 'sash', '', 'Black wool');
        $this->assertSame(0, $assigned['Status']);

        $this->assertSame($before, $page());
        // Only ever the player's own work, for the header link: never anything about them.
        $this->assertSame(['work_for', 'work_for'], $model->asked);
        $keys = [];
        array_walk_recursive($before, static function ($value, $key) use (&$keys): void {
            $keys[] = (string) $key;
        });
        $keys = array_merge($keys, array_keys($before), array_keys($before['Regalia']));
        $this->assertSame([], preg_grep('/job|item|assign(?!$)|court|award/i', array_unique($keys)));
        $this->assertFalse($before['Regalia']['Access']['CanAssign']);
    }
}
