<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Saving a park, park day or event also saves its timezone. The test config has no Google key; geocoderAnswers() stands in. */
final class TimezoneSaveTest extends TestCase
{
    private const DENVER = ['address' => '1 Main St, Denver, CO, USA', 'city' => 'Denver', 'province' => 'Colorado', 'lat' => 39.7392, 'lng' => -104.9903];
    private const DALLAS = ['address' => '1 Elm St, Dallas, TX, USA', 'city' => 'Dallas', 'province' => 'Texas', 'lat' => 32.7767, 'lng' => -96.7970];
    /** The Kingdom of Crystal Groves: Eastern. */
    private const KINGDOM = 17;
    /** The Kingdom of Blackspire: Pacific. */
    private const OTHER_KINGDOM = 16;

    private PDO $pdo;
    private EventPlanningFixture $fixture;
    private object $cache;
    private string $token = '';
    /** @var array<string, list<int>> table => ids to delete */
    private array $made = ['park' => [], 'parkday' => [], 'event' => [], 'event_calendardetail' => [], 'kingdom' => []];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->pdo->exec("SET SESSION sql_mode = ''");
        $name = $this->pdo->query('SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . self::KINGDOM)->fetchColumn();
        if (!str_contains((string)$name, 'Crystal Groves')) {
            $this->markTestSkipped('Needs the real kingdoms.');
        }
        $this->cache   = Ork3::$Lib->ghettocache;
        $this->fixture = EventPlanningFixture::create();
        $this->token   = $this->fixture->createGrantorWithAuth(AUTH_ADMIN, 0, AUTH_ADMIN, 'tz')['token'];
        unset($_SESSION['is_authorized_mundane_id']);
    }

    protected function tearDown(): void
    {
        if (!isset($this->fixture)) {
            return;
        }
        Ork3::$Lib->ghettocache = $this->cache;
        unset($_SESSION['is_authorized_mundane_id']);
        foreach ($this->made as $table => $ids) {
            foreach ($ids as $id) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "$table WHERE {$table}_id = $id");
            }
        }
        $this->fixture->cleanup();
    }

    // ---- events -----------------------------------------------------------

    public function testEventDateUsesItsSite(): void
    {
        $this->geocoderAnswers(self::DENVER);
        $park = $this->park(self::DALLAS);
        $id = $this->createDate($this->event($park), self::DENVER);
        $this->assertSame(['America/Denver', 'site'], $this->zone('event_calendardetail', $id));
    }

    public function testEventDateWithNoAddressUsesItsPark(): void
    {
        $this->geocoderAnswers(null);
        $id = $this->createDate($this->event($this->park(self::DALLAS)), null);
        $this->assertSame(['America/Chicago', 'park'], $this->zone('event_calendardetail', $id));
    }

    public function testKingdomEventWithNoAddressUsesItsKingdom(): void
    {
        $this->geocoderAnswers(null);
        $id = $this->createDate($this->event(0), null);
        $this->assertSame(['America/New_York', 'kingdom'], $this->zone('event_calendardetail', $id));
        $this->assertSame([null, null], $this->zone('kingdom', self::KINGDOM), 'saving an event writes only the event');
    }

    public function testRemovingTheAddressForgetsTheOldPlace(): void
    {
        $this->geocoderAnswers(self::DENVER);
        $id = $this->createDate($event = $this->event($this->park(self::DALLAS)), self::DENVER);
        $this->editDate($event, $id, null);
        $this->assertSame([0.0, 0.0], $this->position('event_calendardetail', $id));
        $this->assertSame(['America/Chicago', 'park'], $this->zone('event_calendardetail', $id));
    }

    public function testWhenGoogleCannotAnswer(): void
    {
        $this->geocoderAnswers(self::DENVER);
        $id = $this->createDate($event = $this->event($this->park(self::DALLAS)), self::DENVER);
        $this->geocoderAnswers(null);

        $this->editDate($event, $id, self::DENVER);
        $this->assertSame(['America/Denver', 'site'], $this->zone('event_calendardetail', $id), 'same address keeps its place');

        $this->editDate($event, $id, ['address' => '9 New Rd', 'city' => 'Austin', 'province' => 'Texas']);
        $this->assertSame([0.0, 0.0], $this->position('event_calendardetail', $id), 'a new address must not keep the old place');
        $this->assertSame(['America/Chicago', 'park'], $this->zone('event_calendardetail', $id));
    }

    public function testChangingTheHostMovesOnlyDatesThatAreNotOver(): void
    {
        $this->geocoderAnswers(null);
        $event = $this->event($this->park(self::DALLAS));
        $next = $this->createDate($event, null);
        $past = $this->createDate($event, null, '-30 days');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "event_calendardetail SET at_park_id = 0 WHERE event_id = $event");

        $response = (new Event())->SetEvent([
            'Token' => $this->token, 'EventId' => $event, 'KingdomId' => '', 'ParkId' => $this->park(self::DENVER),
            'MundaneId' => '', 'UnitId' => '', 'Name' => '', 'Heraldry' => '',
        ]);
        $this->assertSame(0, $response['Status']);
        $this->assertSame('America/Denver', $this->zone('event_calendardetail', $next)[0]);
        $this->assertSame('America/Chicago', $this->zone('event_calendardetail', $past)[0]);
    }

    public function testACopiedEventKeepsItsSite(): void
    {
        $this->geocoderAnswers(self::DENVER);
        $park = $this->park(self::DALLAS);
        $source = $this->event($park);
        $this->createDate($source, self::DENVER);
        $response = (new EventPlanning())->CreateEventWithCopy([
            'Token' => $this->token, 'KingdomId' => self::KINGDOM, 'ParkId' => $park, 'Name' => 'TZ copy',
            'SourceEventId' => $source, 'NewStart' => date('Y-m-d H:i:s', strtotime('+90 days')),
            'NewEnd' => date('Y-m-d H:i:s', strtotime('+91 days')), 'Modules' => ['details' => true],
        ]);
        $this->assertSame(0, $response['Status']['Status'] ?? $response['Status'], json_encode($response));
        $this->made['event'][] = $response['EventId'];
        $this->made['event_calendardetail'][] = $response['DetailId'];
        $this->assertSame(['America/Denver', 'site'], $this->zone('event_calendardetail', $response['DetailId']));
    }

    // ---- parks and park days ------------------------------------------------

    public function testTransferredParkWithNoLocationFollowsItsKingdom(): void
    {
        $park = $this->park(null);
        $response = (new Park())->TransferPark(['Token' => $this->token, 'ParkId' => $park, 'KingdomId' => self::OTHER_KINGDOM]);
        $this->assertSame(0, $response['Status']);
        $this->assertSame(['America/Los_Angeles', 'kingdom'], $this->zone('park', $park));
    }

    public function testParkMoveTakesItsDaysAndComingEventsAlong(): void
    {
        $park = $this->park(self::DENVER);
        $atPark = $this->parkday($park, self::DENVER, 0);
        $elsewhere = $this->parkday($park, self::DALLAS, 1);
        $this->geocoderAnswers(null);
        $event = $this->createDate($this->event($park), null);
        $this->assertSame('America/Denver', $this->zone('event_calendardetail', $event)[0]);

        // Google does not answer a test, so the new address is known by its state alone.
        $this->setPark($park, ['Address' => '5 Ocean Ave', 'City' => 'Fresno', 'Province' => 'California', 'PostalCode' => '']);

        $this->assertSame([0.0, 0.0], $this->position('park', $park));
        $this->assertSame(['America/Los_Angeles', 'state'], $this->zone('park', $park));
        $this->assertSame([0.0, 0.0], $this->position('parkday', $atPark), 'a day at the park moves with it');
        $this->assertSame([null, null], $this->zone('parkday', $atPark));
        $this->assertSame([32.7767, -96.797], $this->position('parkday', $elsewhere));
        $this->assertSame(['America/Chicago', 'site'], $this->zone('parkday', $elsewhere));
        $this->assertSame(['America/Los_Angeles', 'park'], $this->zone('event_calendardetail', $event));
    }

    public function testAParkMovesWithItsCityAlone(): void
    {
        $park = $this->park(self::DENVER);
        $this->setPark($park, ['Address' => self::DENVER['address'], 'City' => 'Fresno', 'Province' => 'California', 'PostalCode' => '']);
        $this->assertSame([0.0, 0.0], $this->position('park', $park));
        $this->assertSame(['America/Los_Angeles', 'state'], $this->zone('park', $park));

        $park = $this->park(self::DENVER);
        $this->setPark($park, ['Province' => 'California']);
        $this->assertSame(['America/Los_Angeles', 'state'], $this->zone('park', $park), 'parts that are not sent stay as they are');
    }

    public function testAParkKeepsItsPlaceWithoutANewAddress(): void
    {
        $park = $this->park(self::DENVER);
        $this->setPark($park, ['Description' => 'New words']);
        $this->assertSame([39.7392, -104.9903], $this->position('park', $park));
        $this->setPark($park, ['Address' => '', 'City' => self::DENVER['city'], 'Province' => self::DENVER['province'], 'PostalCode' => '']);
        $this->assertSame([39.7392, -104.9903], $this->position('park', $park), 'a street taken off keeps the last known place');
        $this->setPark($park, ['Address' => '', 'City' => '', 'Province' => '', 'PostalCode' => '']);
        $this->assertSame([39.7392, -104.9903], $this->position('park', $park), 'a blanked address keeps the last known place');
        $this->assertSame(['America/Denver', 'site'], $this->zone('park', $park));
    }

    public function testParkDayBroughtBackToTheParkUsesTheParksTimezone(): void
    {
        $park = $this->park(self::DENVER);
        $day = $this->parkday($park, self::DALLAS, 1);
        Ork3::$Lib->timezone->afterParkDay($day);
        $this->assertSame(['America/Chicago', 'site'], $this->zone('parkday', $day));

        $response = (new Park())->EditParkDay([
            'Token' => $this->token, 'ParkDayId' => $day, 'Recurrence' => 'weekly', 'WeekOfMonth' => 0, 'WeekDay' => 'Saturday',
            'MonthDay' => 0, 'Time' => '12:00', 'Purpose' => 'park-day', 'Description' => '', 'AlternateLocation' => 0, 'LocationUrl' => '',
        ]);
        $this->assertSame(0, $response['Status']);
        $this->assertSame([null, null], $this->zone('parkday', $day));
    }

    public function testAnUnknownRowIsNotAnError(): void
    {
        Ork3::$Lib->timezone->afterPark(0);
        Ork3::$Lib->timezone->afterEventDate(0);
        $this->addToAssertionCount(1);
    }

    // ---- the picker -----------------------------------------------------------

    public function testAChosenTimezoneStaysUntilSetBackToAutomatic(): void
    {
        $this->geocoderAnswers(self::DENVER);
        $event = $this->event($this->park(self::DALLAS));
        $id = $this->createDate($event, self::DENVER, '+30 days', ['Timezone' => 'America/Phoenix']);
        $this->assertSame(['America/Phoenix', 'manual'], $this->zone('event_calendardetail', $id));

        $this->editDate($event, $id, self::DENVER);
        $this->assertSame(['America/Phoenix', 'manual'], $this->zone('event_calendardetail', $id), 'a save without the picker');

        $this->editDate($event, $id, self::DENVER, ['Timezone' => '']);
        $this->assertSame(['America/Denver', 'site'], $this->zone('event_calendardetail', $id));
    }

    public function testATimezoneThatDoesNotExistIsRefused(): void
    {
        $response = (new Event())->CreateEventDetails(['Timezone' => 'Mars/Olympus'] + $this->dateRequest($this->event(0), null));
        $this->assertNotSame(0, $response['Status']);
    }

    public function testACopiedEventKeepsAChosenTimezone(): void
    {
        $this->geocoderAnswers(self::DENVER);
        $source = $this->event(0);
        $this->createDate($source, self::DENVER, '+30 days', ['Timezone' => 'America/Phoenix']);
        $response = (new EventPlanning())->CreateEventWithCopy([
            'Token' => $this->token, 'KingdomId' => self::KINGDOM, 'ParkId' => 0, 'Name' => 'TZ copy',
            'SourceEventId' => $source, 'NewStart' => date('Y-m-d H:i:s', strtotime('+90 days')),
            'NewEnd' => date('Y-m-d H:i:s', strtotime('+91 days')), 'Modules' => ['details' => true],
        ]);
        $this->made['event'][] = $response['EventId'];
        $this->made['event_calendardetail'][] = $response['DetailId'];
        $this->assertSame(['America/Phoenix', 'manual'], $this->zone('event_calendardetail', $response['DetailId']));
    }

    public function testChoosingAParksTimezoneCarriesToItsComingEvents(): void
    {
        $this->geocoderAnswers(null);
        $park = $this->park(self::DENVER);
        $event = $this->createDate($this->event($park), null);
        $this->setPark($park, ['Timezone' => 'America/Phoenix']);
        $this->assertSame(['America/Phoenix', 'manual'], $this->zone('park', $park));
        $this->assertSame(['America/Phoenix', 'park'], $this->zone('event_calendardetail', $event));
        $this->setPark($park, ['Timezone' => '']);
        $this->assertSame(['America/Denver', 'site'], $this->zone('park', $park));
        $this->assertSame(['America/Denver', 'park'], $this->zone('event_calendardetail', $event));
    }

    public function testChoosingAParkDaysTimezone(): void
    {
        $park = $this->park(self::DENVER);
        $day = $this->parkday($park, self::DENVER, 0);
        $save = fn (string $choice) => (new Park())->EditParkDay([
            'Token' => $this->token, 'ParkDayId' => $day, 'Recurrence' => 'weekly', 'WeekOfMonth' => 0, 'WeekDay' => 'Saturday',
            'MonthDay' => 0, 'Time' => '12:00', 'Purpose' => 'park-day', 'Description' => 'tz ' . $day, 'AlternateLocation' => 0,
            'Online' => 1, 'LocationUrl' => '', 'Timezone' => $choice,
        ]);
        $save('America/New_York');
        $this->assertSame(['America/New_York', 'manual'], $this->zone('parkday', $day));
        $days = (new Park())->GetParkDays(['ParkId' => $park])['ParkDays'];
        $this->assertSame(['America/New_York', 'America/New_York'], [$days[0]['Timezone'], $days[0]['ChosenTimezone']]);
        $save('');
        $this->assertSame([null, null], $this->zone('parkday', $day));
    }

    public function testChoosingAKingdomsTimezoneCarriesToWhatDependsOnIt(): void
    {
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "kingdom (name, abbreviation, active) VALUES ('TZ Save Test " . uniqid() . "', 'TZS', 'Active')");
        $kingdom = $this->made['kingdom'][] = (int)$this->pdo->lastInsertId();
        $this->geocoderAnswers(null);
        $placed = $this->park(self::DENVER);
        $unplaced = $this->park(null);
        $event = $this->event(0);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "park SET kingdom_id = $kingdom WHERE park_id IN ($placed, $unplaced)");
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "event SET kingdom_id = $kingdom WHERE event_id = $event");
        $next = $this->createDate($event, null);
        $this->assertSame([null, null], $this->zone('event_calendardetail', $next));

        $save = function (string $choice) use ($kingdom) {
            $response = (new Kingdom())->SetKingdomDetails([
                'Token' => $this->token, 'KingdomId' => $kingdom, 'Name' => '', 'Abbreviation' => '', 'Heraldry' => '',
                'KingdomConfiguration' => null, 'Timezone' => $choice,
            ]);
            $this->assertSame(0, $response['Status']);
        };
        $save('America/Anchorage');
        $this->assertSame(['America/Anchorage', 'manual'], $this->zone('kingdom', $kingdom));
        $this->assertSame(['America/Anchorage', 'kingdom'], $this->zone('park', $unplaced));
        $this->assertSame(['America/Denver', 'site'], $this->zone('park', $placed));
        $this->assertSame(['America/Anchorage', 'kingdom'], $this->zone('event_calendardetail', $next));
        $this->assertSame([null, null], $this->zone('kingdom', self::KINGDOM), 'no other kingdom changes');
    }

    public function testThePicker(): void
    {
        $park = $this->park(self::DENVER);
        Ork3::$Lib->timezone->afterPark($park);
        $this->assertStringContainsString('<option value="" selected>Automatic: Mountain (MT)</option>', ork_tz_picker('park', $park, ''));
        Ork3::$Lib->timezone->afterPark($park, 'America/Phoenix');
        $html = ork_tz_picker('park', $park, 'name="Timezone"');
        $this->assertStringContainsString('<option value="America/Phoenix" selected>Arizona (MST)</option>', $html);
        $this->assertStringContainsString('<option value="">Automatic</option>', $html);
        $this->assertStringContainsString('selected>Not set<', ork_tz_picker('kingdom', 0, ''));

        $this->assertSame('Eastern (ET)', Timezone::name('America/Indiana/Indianapolis'));
        $this->assertSame('Tokyo', Timezone::name('Asia/Tokyo'));
    }

    // ---- for display --------------------------------------------------------

    public function testWhatTheLabelsRead(): void
    {
        $tz = Ork3::$Lib->timezone;
        $park = $this->park(self::DENVER);
        $tz->afterPark($park);
        $atPark = $this->parkday($park, self::DENVER, 0);
        $elsewhere = $this->parkday($park, self::DALLAS, 1);
        $tz->afterParkDay($elsewhere);
        $this->assertSame([$atPark => 'America/Denver', $elsewhere => 'America/Chicago'], $tz->forParkDays([$atPark, $elsewhere]));
        $this->assertSame([], $tz->forParkDays([]));

        $this->assertSame('America/Denver', $tz->forHost(self::KINGDOM, $park));
        $this->assertNull($tz->forEventDate(0));
        $this->assertNull($tz->forPlayer(0));

        $this->geocoderAnswers(null);
        $this->assertSame('America/Denver', $tz->forEventDate($this->createDate($this->event($park), null)));
    }

    public function testInstantIsTheVenuesClock(): void
    {
        $this->assertSame('2027-01-09T20:00:00Z', gmdate('Y-m-d\TH:i:s\Z', Timezone::instant('2027-01-09 13:00:00', 'America/Denver')));
        $this->assertSame(strtotime('2027-01-09 13:00:00'), Timezone::instant('2027-01-09 13:00:00', null));
    }

    // ---- helpers ------------------------------------------------------------

    /** Make the event geocoder answer with this place, or fail when null. */
    private function geocoderAnswers(?array $place): void
    {
        $answer = ['You have exceeded your rate limit'];
        if ($place) {
            $geometry = ['location' => ['lat' => $place['lat'], 'lng' => $place['lng']]];
            $answer = [
                'Address' => $place['address'], 'City' => $place['city'], 'Province' => $place['province'],
                'Geocode' => json_encode(['results' => [['geometry' => $geometry]], 'status' => 'OK']),
                'Location' => json_encode($geometry),
            ];
        }
        Ork3::$Lib->ghettocache = new class ($answer) extends GhettoCache {
            public function __construct(private array $answer)
            {
                parent::__construct();
            }

            public function get($call, $key, $maxage = 300)
            {
                return $call === 'Event.Geocode' ? $this->answer : false;
            }
        };
    }

    private function park(?array $place): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "park (kingdom_id, name, active, address, city, province, latitude, longitude, location)
            VALUES (?, ?, 'Active', ?, ?, ?, ?, ?, ?)")->execute([
                self::KINGDOM, 'TZ Save Test ' . uniqid(), $place['address'] ?? '', $place['city'] ?? '', $place['province'] ?? '',
                $place['lat'] ?? 0, $place['lng'] ?? 0, $place ? 'stored' : '',
            ]);
        return $this->made['park'][] = (int)$this->pdo->lastInsertId();
    }

    private function parkday(int $park, array $place, int $alternate): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "parkday (park_id, recurrence, week_day, time, purpose, description, address, city, province, latitude, longitude, alternate_location)
            VALUES (?, 'weekly', 'Saturday', '12:00', 'park-day', UUID(), ?, ?, ?, ?, ?, ?)")
            ->execute([$park, $place['address'], $place['city'], $place['province'], $place['lat'], $place['lng'], $alternate]);
        return $this->made['parkday'][] = (int)$this->pdo->lastInsertId();
    }

    private function event(int $park): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "event (kingdom_id, park_id, name, status) VALUES (?, ?, 'TZ save', 'published')")
            ->execute([self::KINGDOM, $park]);
        return $this->made['event'][] = (int)$this->pdo->lastInsertId();
    }

    private function dateRequest(int $event, ?array $place, string $when = '+30 days'): array
    {
        unset($_SESSION['is_authorized_mundane_id']);
        return [
            'Token' => $this->token, 'EventId' => $event, 'Current' => 0, 'Price' => 0, 'AtParkId' => null,
            'EventStart' => date('Y-m-d H:i:s', strtotime($when)), 'EventEnd' => date('Y-m-d H:i:s', strtotime("$when +4 hours")),
            'Description' => '', 'Url' => '', 'UrlName' => '', 'MapUrl' => '', 'MapUrlName' => '', 'Country' => '', 'PostalCode' => '', 'Heraldry' => '',
            'Address' => $place['address'] ?? '', 'City' => $place['city'] ?? '', 'Province' => $place['province'] ?? '',
        ];
    }

    private function createDate(int $event, ?array $place, string $when = '+30 days', array $more = []): int
    {
        $response = (new Event())->CreateEventDetails($more + $this->dateRequest($event, $place, $when));
        $this->assertSame(0, $response['Status'], json_encode($response));
        return $this->made['event_calendardetail'][] = (int)$response['Detail'];
    }

    private function editDate(int $event, int $id, ?array $place, array $more = []): void
    {
        $response = (new Event())->SetEventDetails(['EventCalendarDetailId' => $id] + $more + $this->dateRequest($event, $place));
        $this->assertSame(0, $response['Status'], json_encode($response));
    }

    private function setPark(int $park, array $fields): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        $response = (new Park())->SetParkDetails($fields + [
            'Token' => $this->token, 'ParkId' => $park, 'Name' => '', 'Abbreviation' => '', 'Active' => '', 'KingdomId' => 0, 'Heraldry' => '',
        ]);
        $this->assertSame(0, $response['Status'], json_encode($response));
    }

    private function zone(string $table, int $id): array
    {
        return $this->pdo->query('SELECT timezone, timezone_source FROM ' . DB_PREFIX . "$table WHERE {$table}_id = $id")->fetch(PDO::FETCH_NUM);
    }

    private function position(string $table, int $id): array
    {
        return array_map('floatval', $this->pdo->query('SELECT latitude, longitude FROM ' . DB_PREFIX . "$table WHERE {$table}_id = $id")->fetch(PDO::FETCH_NUM));
    }
}
