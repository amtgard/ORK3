<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** API answers that carry a local time also name its timezone; the times themselves stay as they were. */
final class TimezoneApiTest extends TestCase
{
    private const ZONE = 'America/Phoenix';

    private PDO $pdo;
    private EventPlanningFixture $fixture;
    private array $event;
    /** @var array<string, array{int, ?string}> table => [id, timezone before] */
    private array $was = [];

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
        $this->fixture = EventPlanningFixture::create();
        $this->event   = $this->fixture->createPublishedEvent('tzapi');
        $this->setZone('event_calendardetail', $this->event['detail_id'], self::ZONE);
    }

    protected function tearDown(): void
    {
        foreach ($this->was as $table => [$id, $zone]) {
            $this->write($table, $id, $zone);
        }
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    public function testEventDates(): void
    {
        ['event_id' => $event, 'detail_id' => $detail, 'park_id' => $park, 'kingdom_id' => $kingdom] = $this->event;
        $start = $this->pdo->query('SELECT event_start FROM ' . DB_PREFIX . "event_calendardetail WHERE event_calendardetail_id = $detail")->fetchColumn();
        $api   = new Event();
        $row   = $api->GetEventDetail(['EventCalendarDetailId' => $detail])['CalendarEventDetails'][0];
        $this->assertSame([$start, self::ZONE], [$row['EventStart'], $row['Timezone']]);
        $row = $api->GetEventDetails(['EventId' => $event])['CalendarEventDetails'][0];
        $this->assertSame([$start, self::ZONE], [$row['EventStart'], $row['Timezone']]);

        $player = $this->fixture->createPlayer('tzapi');
        $others = $api->GetKingdomUpcomingEventsWithoutRsvp(['KingdomId' => $kingdom, 'MundaneId' => $player, 'Limit' => 500])['KingdomEvents'];
        $this->assertSame(self::ZONE, $this->row($others, 'EventCalendarDetailId', $detail)['Timezone']);
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "event_rsvp (event_calendardetail_id, mundane_id, status) VALUES ($detail, $player, 'going')");
        $mine = $api->GetUpcomingRsvps(['MundaneId' => $player])['UpcomingRsvps'];
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "event_rsvp WHERE mundane_id = $player");
        $this->assertSame([self::ZONE], array_column($mine, 'Timezone'));

        $active = $api->GetActiveEventsAtScope(['Scope' => 'park', 'ScopeId' => $park, 'Date' => substr($start, 0, 10)])['Events'];
        $this->assertSame(self::ZONE, $this->row($active, 'EventCalendarDetailId', $detail)['Timezone']);
        $found = (new SearchService())->Event(event_id: $event);
        $this->assertSame([$start, self::ZONE], [$found[0]['NextDate'], $found[0]['Timezone']]);
        $dates = (new Calendar())->Next(['Type' => 'Month', 'Date' => date('Y-m-d')])['Dates'];
        $this->assertSame(self::ZONE, $this->row($dates, 'EventCalendarDetailId', $detail)['Timezone']);
        $embed = (new EventEmbed())->GetPublishedScheduleEmbed(['EventId' => $event, 'EventCalendarDetailId' => $detail]);
        $this->assertSame([$start, self::ZONE], [$embed['EventStart'], $embed['Timezone']]);
    }

    public function testParksAndKingdoms(): void
    {
        ['park_id' => $park, 'kingdom_id' => $kingdom] = $this->event;
        $this->setZone('kingdom', $kingdom, 'America/Denver');
        $this->setZone('park', $park, null);
        $answers = fn () => [
            (new Park())->GetParkShortInfo(['ParkId' => $park])['ParkInfo']['Timezone'],
            (new Park())->GetParkDetails(['ParkId' => $park])['Timezone'],
        ];
        $this->assertSame(['America/Denver', 'America/Denver'], $answers(), "the kingdom's, when the park has none");
        $this->setZone('park', $park, self::ZONE);
        $this->assertSame([self::ZONE, self::ZONE], $answers());

        $this->assertSame('America/Denver', (new Kingdom())->GetKingdomShortInfo(['KingdomId' => $kingdom])['KingdomInfo']['Timezone']);
        $this->assertSame('America/Denver', (new Kingdom())->GetKingdomDetails(['KingdomId' => $kingdom])['KingdomInfo']['Timezone']);
        $this->assertSame('America/Denver', $this->row((new Kingdom())->GetKingdoms([])['Kingdoms'], 'KingdomId', $kingdom)['Timezone']);
    }

    public function testUnknownIsNull(): void
    {
        $rows = Ork3::$Lib->timezone->addToEvents([['EventCalendarDetailId' => null], ['EventCalendarDetailId' => 0]]);
        $this->assertSame([null, null], array_column($rows, 'Timezone'));
        $this->assertSame([], Ork3::$Lib->timezone->addToEvents([]));
    }

    /** As in tests/js/timezone-labels.test.js, so the picture, the widget and the page agree. */
    public function testShortNames(): void
    {
        foreach ([['America/Denver', '2027-01-09', 'MT'], ['America/Denver', '2027-07-09', 'MT'], ['America/Juneau', '2027-07-09', 'AKT'],
            ['America/Phoenix', '2027-07-09', 'MST'], ['Pacific/Honolulu', '2027-01-09', 'HST'], ['Asia/Shanghai', '2027-01-09', 'GMT+8'],
            ['Europe/London', '2027-01-09', 'GMT'], ['America/St_Johns', '2027-01-09', 'GMT-3:30'], [null, '2027-01-09', '']] as [$zone, $at, $short]) {
            $this->assertSame($short, Timezone::short($zone, "$at 12:00:00"), (string) $zone);
        }
    }

    public function testNoShortNameWithoutARealDate(): void
    {
        $this->assertSame('', Timezone::short('America/Denver', '0000-00-00 00:00:00'));
        $this->assertSame('', Timezone::short('America/Denver', ''));
    }

    public function testCalendarGivesEachParkDayInThePeriod(): void
    {
        $park = $this->event['park_id'];
        $this->setZone('park', $park, self::ZONE);
        $add = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "parkday (park_id, recurrence, week_day, week_of_month, month_day, start_date, week_interval, time, purpose, description, address, city, province)
            VALUES (?, ?, ?, ?, ?, ?, ?, '13:00', 'park-day', ?, '', '', '')");
        $mark = uniqid('tzapi-');
        foreach ([['weekly', 'Saturday', 0, 0, '0000-00-00', 0], ['week-of-month', 'Saturday', 1, 0, '0000-00-00', 0],
            ['monthly', '', 0, 20, '0000-00-00', 0], ['every-x-weeks', 'Saturday', 0, 0, '2027-01-02', 2]] as $rule) {
            $add->execute([$park, ...$rule, "$mark-$rule[0]"]);
        }
        $days = function (string $type, string $from, string $kind) use ($mark): array {
            $rows = array_filter((new Calendar())->Next(['Type' => $type, 'Date' => $from])['Dates'], fn ($row) => $row['Description'] === "$mark-$kind");
            foreach ($rows as $row) {
                $this->assertSame(['13:00:00', self::ZONE], [$row['Time'], $row['Timezone']]);
            }
            return array_column($rows, 'DateStart');
        };
        try {
            $this->assertSame(['2027-01-09'], $days('Week', '2027-01-09', 'weekly'), 'the first day counts, the same day next week does not');
            $this->assertSame(['2027-01-23', '2027-01-30', '2027-02-06', '2027-02-13'], $days('Month', '2027-01-20', 'weekly'));
            $this->assertSame(['2027-02-06'], $days('Month', '2027-01-20', 'week-of-month'), 'not 2 January, before the start');
            $this->assertSame(['2027-01-20'], $days('Month', '2027-01-20', 'monthly'));
            $this->assertSame(['2027-01-30', '2027-02-13'], $days('Month', '2027-01-20', 'every-x-weeks'));
            $this->assertCount(12, $days('Year', '2027-01-20', 'monthly'));
        } finally {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "parkday WHERE description LIKE '$mark%'");
        }
    }

    public function testCalendarRefusesAPeriodItDoesNotKnow(): void
    {
        foreach ([['Type' => 'Decade', 'Date' => '2027-01-09'], ['Type' => 'Week', 'Date' => 'soonish'], ['Type' => 'Week', 'Date' => ''], ['Type' => ['Week'], 'Date' => ['x']], []] as $request) {
            $answer = (new Calendar())->Next($request);
            $this->assertNotSame(0, $answer['Status']['Status'], json_encode($request));
            $this->assertSame([], $answer['Dates']);
        }
    }

    public function testDraftsStayOutOfTheApi(): void
    {
        $grantor = $this->fixture->createGrantorWithAuth('park', $this->event['park_id'], AUTH_EDIT);
        $start = date('Y-m-d', strtotime('+10 days'));
        $seen = [];
        foreach (['published', 'draft'] as $status) {
            $event = $this->fixture->createPublishedEventOn("tzapi-$status", $start, $status);
            $this->pdo->exec('UPDATE ' . DB_PREFIX . "event_calendardetail SET latitude = 10, longitude = 10, current = 1 WHERE event_calendardetail_id = {$event['detail_id']}");
            $calendar = (new Calendar())->Next(['Type' => 'Month', 'Date' => date('Y-m-d')])['Dates'];
            $near = (new Event())->PlayAmtgard(['Token' => $grantor['token'], 'latitude' => 10, 'longitude' => 10, 'start' => date('Y-m-d'),
                'end' => date('Y-m-d', strtotime('+30 days')), 'distance' => $status === 'draft' ? 26 : 25]);
            $seen[$status] = [
                in_array($event['detail_id'], array_column($calendar, 'EventCalendarDetailId')),
                in_array($event['detail_id'], array_column($near['ParkDays'] ?? [], 'DetailId')),
            ];
        }
        $this->assertSame(['published' => [true, true], 'draft' => [false, false]], $seen);
    }

    private function row(array $rows, string $key, int|string $value): array
    {
        $rows = array_values(array_filter($rows, fn ($row) => ($row[$key] ?? null) == $value));
        $this->assertNotEmpty($rows, "$key $value");
        return $rows[0];
    }

    private function setZone(string $table, int $id, ?string $zone): void
    {
        $this->was[$table] ??= [$id, $this->pdo->query('SELECT timezone FROM ' . DB_PREFIX . "$table WHERE {$table}_id = $id")->fetchColumn() ?: null];
        $this->write($table, $id, $zone);
    }

    private function write(string $table, int $id, ?string $zone): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "$table SET timezone = ? WHERE {$table}_id = ?")->execute([$zone, $id]);
    }
}
