<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** "Today" turns over at midnight where it applies: the park for sign-ins, the kingdom for dues and tests. */
final class LocalTodayTest extends TestCase
{
    /** The Kingdom of Crystal Groves: Eastern. */
    private const EASTERN = 17;
    /** The Kingdom of Blackspire: Pacific. */
    private const PACIFIC = 16;

    /** 12:30 AM on the 10th in New York, still the 9th in Chicago. */
    private const EASTERN_MIDNIGHT = '2027-02-10 05:30 UTC';
    /** 1:30 AM on the 10th in Chicago, still the 9th in Los Angeles. */
    private const CENTRAL_MIDNIGHT = '2027-02-10 07:30 UTC';

    private PlayerProfileFixture $people;
    private AttendanceFixture $attendance;
    private CourtFixture $courts;
    private PDO $pdo;
    /** @var list<int> */
    private array $parks = [];
    /** @var array<int, ?string> the kingdoms' timezones before the test */
    private array $zones = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->people     = PlayerProfileFixture::create();
        $this->attendance = AttendanceFixture::create();
        $this->courts     = CourtFixture::create();
        $this->pdo        = $this->courts->pdo();
        $this->zones      = $this->pdo->query('SELECT kingdom_id, timezone FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id IN (16, 17)')->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->setZones([self::EASTERN => 'America/New_York', self::PACIFIC => 'America/Los_Angeles']);
        unset($_SESSION['is_authorized_mundane_id']);
    }

    protected function tearDown(): void
    {
        Timezone::$now = null;
        unset($_SESSION['is_authorized_mundane_id']);
        if (!isset($this->courts)) {
            return;
        }
        foreach ($this->parks as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "attendance WHERE park_id = $id");
        }
        $this->setZones($this->zones);
        $this->courts->cleanup();
        $this->attendance->cleanup();
        $this->people->cleanup();
        foreach ($this->parks as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "park WHERE park_id = $id");
        }
    }

    public function testTheParkThenItsKingdomThenTheServer(): void
    {
        $tz = Ork3::$Lib->timezone;
        $this->at(self::CENTRAL_MIDNIGHT);
        $this->assertSame('2027-02-09', $tz->todayFor($this->park(self::EASTERN, 'America/Los_Angeles')), "the park's own");
        $this->assertSame('2027-02-09', $tz->todayFor($this->park(self::PACIFIC, null)), "the park's kingdom's");
        $this->assertSame('2027-02-09', $tz->todayFor(0, self::PACIFIC));
        $this->assertSame('2027-02-10', $tz->todayFor(0, 0), "the server's");
        $this->assertSame('2027-02-10', Timezone::today('Mars/Olympus'));
    }

    public function testTodayInSqlIsEachRowsKingdoms(): void
    {
        $read = fn () => $this->pdo->query('SELECT kingdom_id, ' . Ork3::$Lib->timezone->todaySql('k.kingdom_id') . '
            FROM ' . DB_PREFIX . 'kingdom k WHERE kingdom_id IN (16, 17)')->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->at(self::EASTERN_MIDNIGHT);
        $this->assertSame([16 => '2027-02-09', 17 => '2027-02-10'], $read());
        $this->at(self::CENTRAL_MIDNIGHT);
        $this->assertSame([16 => '2027-02-09', 17 => '2027-02-10'], $read());
        $this->at('2027-02-10 20:00 UTC');
        $this->assertSame([16 => '2027-02-10', 17 => '2027-02-10'], $read());
    }

    public function testSigningInUsesTheParksDay(): void
    {
        $park    = $this->park(self::PACIFIC, null);
        $player  = $this->attendance->createPlayer($park, 'today');
        $link    = $this->attendance->insertParkLink($park, 0, $player['mundane_id']);
        $signIn  = fn () => (new Attendance())->UseAttendanceLink([
            'Token' => $player['token'], 'LinkToken' => $link['token'], 'ClassId' => $this->attendance->firstClassId(),
        ]);
        $dates   = fn () => $this->pdo->query('SELECT date FROM ' . DB_PREFIX . "attendance WHERE park_id = $park ORDER BY date")->fetchAll(PDO::FETCH_COLUMN);

        $this->at('2027-02-10 03:00 UTC');
        $this->assertSame(0, $signIn()['Status']);
        $this->at(self::CENTRAL_MIDNIGHT);
        $this->assertNotSame(0, $signIn()['Status'], 'the same evening in California');
        $this->assertSame(['2027-02-09'], $dates());
        $this->at('2027-02-10 08:30 UTC');
        $this->assertSame(0, $signIn()['Status']);
        $this->assertSame(['2027-02-09', '2027-02-10'], $dates());
    }

    /** Everywhere dues are read, they last through their date in the kingdom they were paid to. */
    public function testDuesLastUntilTheKingdomsMidnight(): void
    {
        foreach ([[self::PACIFIC, self::CENTRAL_MIDNIGHT, true], [self::PACIFIC, '2027-02-10 08:30 UTC', false],
            [self::EASTERN, '2027-02-10 04:30 UTC', true], [self::EASTERN, self::EASTERN_MIDNIGHT, false]] as [$kingdom, $when, $paid]) {
            $park   = $this->park($kingdom, null);
            $player = $this->people->createPlayer($park, 'dues');
            $id     = $player['mundane_id'];
            $this->people->insertDues($id, $park, $kingdom, '2027-02-09');
            $this->at($when);
            $said = "kingdom $kingdom at $when";

            $this->assertCount((int) $paid, (new Player())->GetDues(['MundaneId' => $id, 'ExcludeRevoked' => 1, 'Active' => 1]) ?: [], "profile, $said");
            $listed = (new Report())->GetDuesPaidList(['Type' => 'Park', 'Id' => $park, 'Token' => '']);
            $this->assertCount((int) $paid, $listed['DuesPaidList'] ?? $listed, "dues report, $said");
            $voting = (new Report())->GetVotingEligible(['ParkId' => $park, 'MundaneId' => $id]);
            $this->assertSame((int) $paid, $voting['Players'][0]['DuesPaid'], "voting, $said");
            $this->assertSame($paid ? '2027-02-09' : '2027-02-10', $voting['Today']);
            $notice = DuesNotice::classify('2027-02-09', false, Ork3::$Lib->timezone->todayForMember($id));
            $this->assertSame($paid ? 'expiring' : 'lapsed', $notice['State'], "notice, $said");
        }
    }

    public function testACourtIsPastAfterItsOwnDay(): void
    {
        $listed = function (int $kingdom, int $park, int $court): bool {
            return in_array($court, array_column((new Court())->getUnrecordedCourts($kingdom, $park), 'CourtId'), true);
        };
        $this->at(self::CENTRAL_MIDNIGHT);
        foreach ([[self::PACIFIC, false], [self::EASTERN, true]] as [$kingdom, $past]) {
            $park  = $this->park($kingdom, null);
            $court = $this->courts->createCourt(['kingdom_id' => $kingdom, 'park_id' => $park, 'court_date' => '2027-02-09']);
            $this->assertSame($past, (new Court())->getCourtDetail($court)['HeldBeforeToday'], "kingdom $kingdom");
            $this->assertSame($past, $listed($kingdom, $park, $court), "unrecorded, kingdom $kingdom");
        }
    }

    public function testAQualificationLastsThroughItsLastDayInTheKingdom(): void
    {
        $player  = $this->people->createPlayer($this->park(self::PACIFIC, null), 'qual')['mundane_id'];
        $test    = new QualTest();
        $expired = fn () => $test->getPlayerResults($player, self::PACIFIC)['reeve']['Expired'];
        try {
            $this->at(self::CENTRAL_MIDNIGHT);
            $this->assertSame('2027-02-19 23:59:59', $test->recordResult($player, self::PACIFIC, 'reeve', 90, 10), 'ten days from the 9th');
            $test->recordResult($player, self::PACIFIC, 'reeve', 90, 0, '2027-02-09');
            $this->assertFalse($expired());
            $this->at('2027-02-10 08:30 UTC');
            $this->assertTrue($expired());
        } finally {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "qual_result WHERE player_id = $player");
        }
    }

    /** In 1995, so that no other suspension in the database is due. */
    public function testASuspensionLiftsAfterItsLastDayInTheKingdom(): void
    {
        $id = $this->people->createPlayer($this->park(self::PACIFIC, null), 'susp')['mundane_id'];
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET active = 1, suspended = 1, suspended_until = '1995-02-09' WHERE mundane_id = $id");
        $suspended = fn () => (int) $this->pdo->query('SELECT suspended FROM ' . DB_PREFIX . "mundane WHERE mundane_id = $id")->fetchColumn();
        $held      = fn () => (int) $this->pdo->query('SELECT ' . (new ReflectionMethod(SurveyCredit::class, 'heldSql'))->invoke(null) . ' FROM ' . DB_PREFIX . "mundane m WHERE mundane_id = $id")->fetchColumn();
        $may       = function () use ($id): bool {
            $planning = new EventPlanning();
            (new ReflectionMethod($planning, 'primeMundaneEligible'))->invoke($planning, [$id]);
            return (new ReflectionProperty($planning, 'mundaneEligibleCache'))->getValue($planning)[$id];
        };
        foreach ([['1995-02-10 07:30 UTC', true], ['1995-02-10 08:30 UTC', false]] as [$when, $still]) {
            $this->at($when);
            $this->assertSame((int) $still, $held(), "survey credit, $when");
            $this->assertSame(!$still, $may(), "event staff, $when");
            (new Player())->_ClearSuspensions();
            $this->assertSame((int) $still, $suspended(), $when);
        }
    }

    public function testDaysSinceTheLastSignInCountsTheKingdomsDays(): void
    {
        $park = $this->park(self::PACIFIC, null);
        $id   = $this->people->createPlayer($park, 'days')['mundane_id'];
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "attendance (mundane_id, park_id, kingdom_id, date, credits) VALUES ($id, $park, " . self::PACIFIC . ", '2027-02-08', 1)");
        $this->at(self::CENTRAL_MIDNIGHT);
        $sql = (new ReflectionMethod(PopulationExplorer::class, '_lastSigninDaysAgoExpr'))->invoke(new PopulationExplorer());
        $this->assertSame(1, (int) $this->pdo->query("SELECT $sql FROM " . DB_PREFIX . "mundane m WHERE mundane_id = $id")->fetchColumn());
    }

    public function testDatabaseStampsReadInAPlacesTime(): void
    {
        $this->assertSame('2027-02-09 23:30:00', Timezone::fromUtc('2027-02-10 07:30:00', 'America/Los_Angeles'));
        $this->assertSame('2027-07-10 02:30:00', Timezone::fromUtc('2027-07-10 07:30:00', null), 'Central, in summer');
        $this->assertSame(['', '', ''], [Timezone::fromUtc(null, null), Timezone::fromUtc('', null), Timezone::fromUtc('0000-00-00 00:00:00', null)]);
    }

    /** @param array<int, ?string> $zones */
    private function setZones(array $zones): void
    {
        foreach ($zones as $kingdom => $zone) {
            $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'kingdom SET timezone = ? WHERE kingdom_id = ?')->execute([$zone, $kingdom]);
        }
    }

    private function at(string $moment): void
    {
        Timezone::$now = strtotime($moment);
    }

    private function park(int $kingdom, ?string $timezone): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "park (kingdom_id, name, active, timezone) VALUES (?, ?, 'Active', ?)")
            ->execute([$kingdom, 'Local Today ' . uniqid(), $timezone]);
        return $this->parks[] = (int) $this->pdo->lastInsertId();
    }
}
