<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Live ORK facts for the fact sheet (presskit-design 5.6 orkFacts, S-SHOULD-2),
 * the counts half: parks, players and events in the last 12 months, weekly park
 * days; a principality's numbers join its kingdom's only when the kingdom's
 * IncludePrincipalityInStatistics setting is 1. Managers only.
 *
 * Org tree: kingdom K with active parks Y and Z and a retired park R;
 * principality P (parent K) with park Q.
 */
final class ImpPressFactsTest extends TestCase
{
    use ImpPressFixture;

    private int $K = 0;

    private int $P = 0;

    private int $Y = 0;

    private int $Z = 0;

    private int $R = 0;

    private int $Q = 0;

    private int $kOfficer = 0;

    private int $yOfficer = 0;

    private int $memberK = 0;

    private int $admin = 0;

    /** @var list<int> */
    private array $parkdayRows = [];

    /** @var list<int> */
    private array $eventRows = [];

    /** @var list<int> */
    private array $configRows = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('impPfK');
        $this->P = $this->kingdom('impPfP', $this->K);
        $this->Y = $this->park($this->K, 'impPfY');
        $this->Z = $this->park($this->K, 'impPfZ');
        $this->R = $this->park($this->K, 'impPfR');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "park SET active = 'Retired' WHERE park_id = " . $this->R);
        $this->Q = $this->park($this->P, 'impPfQ');

        $this->kOfficer = $this->player('impPfKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->yOfficer = $this->player('impPfYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberK = $this->player('impPfM', $this->Y, $this->K);
        $this->pressMember($this->K, 0, $this->memberK);
        $this->admin = $this->player('impPfA', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->impEnable($this->K);
        $this->impEnable($this->P);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $p = DB_PREFIX;
            foreach ($this->parkdayRows as $id) {
                $this->pdo->exec("DELETE FROM {$p}parkday WHERE parkday_id = " . (int) $id);
            }
            foreach ($this->eventRows as $id) {
                $this->pdo->exec("DELETE FROM {$p}event_calendardetail WHERE event_id = " . (int) $id);
                $this->pdo->exec("DELETE FROM {$p}event WHERE event_id = " . (int) $id);
            }
            foreach ($this->configRows as $id) {
                $this->pdo->exec("DELETE FROM {$p}configuration WHERE configuration_id = " . (int) $id);
            }
        }
        $this->pressCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function kitAs(int $uid): ImpPressKit
    {
        $kit = new ImpPressKit();
        $kit->setActor($uid);
        return $kit;
    }

    private function attend(int $uid, int $k, int $p, string $date): void
    {
        $ts = strtotime($date);
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'attendance
             (mundane_id, class_id, date, date_year, date_month, date_week3, date_week6, park_id, kingdom_id, event_id,
              event_calendardetail_id, credits, persona, flavor, note, by_whom_id, entered_at)
             VALUES (?, 1, ?, ?, ?, 0, 0, ?, ?, 0, 0, 1, \'\', \'\', \'\', 0, NOW())'
        )->execute([$uid, date('Y-m-d', $ts), (int) date('Y', $ts), (int) date('n', $ts), $p, $k]);
    }

    private function parkday(int $parkId, string $recurrence, string $day): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'parkday
             (park_id, recurrence, week_of_month, week_day, month_day, time, purpose, address, city, province, postal_code,
              google_geocode, latitude, longitude, location, map_url, location_url)
             VALUES (?, ?, 0, ?, 0, \'13:00:00\', \'park-day\', \'\', \'\', \'\', \'\', \'\', 0, 0, \'\', \'\', \'\')'
        )->execute([$parkId, $recurrence, $day]);
        $this->parkdayRows[] = (int) $this->pdo->lastInsertId();
    }

    private function event(int $k, int $p, string $start, string $status = 'published'): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'event (kingdom_id, park_id, mundane_id, unit_id, name, status) VALUES (?, ?, 0, 0, ?, ?)')
            ->execute([$k, $p, 'Facts fixture event', $status]);
        $eventId = (int) $this->pdo->lastInsertId();
        $this->eventRows[] = $eventId;
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event_calendardetail
             (event_id, at_park_id, current, price, event_start, event_end, description, url, url_name, address, province,
              postal_code, city, country, map_url, map_url_name, google_geocode, location, latitude, longitude)
             VALUES (?, 0, 1, 0, ?, ?, \'\', \'\', \'\', \'\', \'\', \'\', \'\', \'\', \'\', \'\', \'\', \'\', 0, 0)'
        )->execute([$eventId, $start, $start]);
    }

    private function includePrincipalities(int $k): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'configuration (type, id, `key`, value, user_setting, allowed_values, var_type)
             VALUES (\'Kingdom\', ?, \'IncludePrincipalityInStatistics\', \'"1"\', 1, \'\', \'fixed\')'
        )->execute([$k]);
        $this->configRows[] = (int) $this->pdo->lastInsertId();
    }

    /** Three players at Y this year (one twice), one at K level, one too long ago, one in the principality. */
    private function seedActivity(): void
    {
        $a = $this->player('impPfP1', $this->Y, $this->K);
        $b = $this->player('impPfP2', $this->Y, $this->K);
        $c = $this->player('impPfP3', $this->Y, $this->K);
        $d = $this->player('impPfP4', $this->Z, $this->K);
        $old = $this->player('impPfP5', $this->Y, $this->K);
        $q = $this->player('impPfP6', $this->Q, $this->P);
        $this->attend($a, $this->K, $this->Y, '-10 days');
        $this->attend($a, $this->K, $this->Y, '-3 days');
        $this->attend($b, $this->K, $this->Y, '-100 days');
        $this->attend($c, $this->K, $this->Y, '-11 months');
        $this->attend($d, $this->K, 0, '-20 days');
        $this->attend($old, $this->K, $this->Y, '-13 months');
        $this->attend($q, $this->P, $this->Q, '-5 days');

        $this->parkday($this->Y, 'weekly', 'Saturday');
        $this->parkday($this->Y, 'weekly', 'Wednesday');
        $this->parkday($this->Y, 'monthly', 'None');
        $this->parkday($this->Z, 'weekly', 'Sunday');
        $this->parkday($this->R, 'weekly', 'Sunday');
        $this->parkday($this->Q, 'weekly', 'Saturday');

        $this->event($this->K, $this->Y, date('Y-m-d H:i:s', strtotime('-1 month')));
        $this->event($this->K, 0, date('Y-m-d H:i:s', strtotime('-6 months')));
        $this->event($this->K, $this->Y, date('Y-m-d H:i:s', strtotime('+1 month')));
        $this->event($this->K, $this->Y, date('Y-m-d H:i:s', strtotime('-13 months')));
        $this->event($this->K, $this->Y, date('Y-m-d H:i:s', strtotime('-2 months')), 'draft');
        $this->event($this->P, $this->Q, date('Y-m-d H:i:s', strtotime('-2 months')));
    }

    // -----------------------------------------------------------------------
    // Tests
    // -----------------------------------------------------------------------

    public function testCountsForAKingdomAndAPark(): void
    {
        $this->seedActivity();
        $r = $this->kitAs($this->kOfficer)->orkFacts($this->K, 0);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(['parks' => 2, 'players' => 4, 'parkdays' => 3, 'events' => 2], $r['Counts']);
        $this->assertSame(ImpPressText::factLines($r['Counts'], 'kingdom'), $r['Lines']);
        $this->assertSame(date('Y-m-d'), $r['AsOf']);
        $this->assertSame(sha1(json_encode([$this->K, 0, $r['Counts'], $r['AsOf']])), $r['Token']);

        $y = $this->kitAs($this->yOfficer)->orkFacts($this->K, $this->Y);
        $this->assertSame(0, $y['Status'], (string) $y['Error']);
        $this->assertSame(['players' => 3, 'parkdays' => 2, 'events' => 1], $y['Counts']);
        $this->assertSame(ImpPressText::factLines($y['Counts'], 'park'), $y['Lines']);
    }

    public function testFactsHonourThePrincipalityStatisticsSetting(): void
    {
        $this->includePrincipalities($this->K);
        $this->seedActivity();
        $r = $this->kitAs($this->kOfficer)->orkFacts($this->K, 0);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(['parks' => 3, 'players' => 5, 'parkdays' => 4, 'events' => 3], $r['Counts']);

        // The principality's own facts are its own either way.
        $p = $this->kitAs($this->admin)->orkFacts($this->P, 0);
        $this->assertSame(['parks' => 1, 'players' => 1, 'parkdays' => 1, 'events' => 1], $p['Counts']);
    }

    public function testTheTokenChangesWhenTheNumbersDo(): void
    {
        $this->seedActivity();
        $kit = $this->kitAs($this->kOfficer);
        $first = $kit->orkFacts($this->K, 0)['Token'];
        $this->assertSame($first, $kit->orkFacts($this->K, 0)['Token']);
        $this->attend($this->player('impPfP7', $this->Z, $this->K), $this->K, $this->Z, '-1 day');
        $this->assertNotSame($first, $kit->orkFacts($this->K, 0)['Token']);
    }

    public function testOnlyManagersReadTheFacts(): void
    {
        $this->assertSame(3, $this->kitAs($this->memberK)->orkFacts($this->K, 0)['Status']);
        $this->assertSame(3, $this->kitAs(0)->orkFacts($this->K, 0)['Status']);
        $this->assertSame(3, $this->kitAs($this->yOfficer)->orkFacts($this->K, 0)['Status'], 'A park officer does not manage the kingdom.');
        $this->assertSame(3, $this->kitAs($this->kOfficer)->orkFacts(0, 0)['Status'], 'Amtgard facts are for ORK admins.');
        $this->assertSame(1, $this->kitAs($this->admin)->orkFacts(999999999, 0)['Status']);
    }

    public function testAmtgardCountsParksAndPlayersOnly(): void
    {
        // Amtgard's IMP switch is shared test-DB state, so the counts are read
        // through the private counter orkFacts() calls after its access check.
        $this->seedActivity();
        $count = new ReflectionMethod(ImpPressKit::class, 'factCounts');
        $c = $count->invoke($this->kitAs($this->admin), 0, 0);
        $this->assertSame(['parks', 'players'], array_keys($c));
        $this->assertGreaterThanOrEqual(4, $c['parks']);
        $this->assertGreaterThanOrEqual(5, $c['players']);
    }
}
