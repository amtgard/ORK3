<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Whether an event is coming, on or over is judged by the clock where it is held. */
final class EventNowTest extends TestCase
{
    private const WEST = 'America/Los_Angeles';
    private const EAST = 'America/New_York';

    /** 11:30 PM on the 9th in Los Angeles, 1:30 AM on the 10th on the server, 2:30 AM in New York. */
    private const LATE = '2027-02-10 07:30 UTC';

    private EventPlanningFixture $fixture;
    private PDO $pdo;
    private int $player;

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
        $this->player  = $this->fixture->createPlayer('now');
        unset($_SESSION['is_authorized_mundane_id']);
    }

    protected function tearDown(): void
    {
        Timezone::$now = null;
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    public function testNowInSqlIsTheClockAtEachEvent(): void
    {
        $west = $this->event(self::WEST, '2027-02-09 20:00:00', '2027-02-09 23:45:00')['detail_id'];
        $east = $this->event(self::EAST, '2027-02-09 20:00:00', '2027-02-09 23:45:00')['detail_id'];
        $none = $this->event(null, '2027-02-09 20:00:00', '2027-02-09 23:45:00')['detail_id'];
        Timezone::$now = strtotime(self::LATE);
        $read = $this->pdo->query('SELECT event_calendardetail_id, ' . Ork3::$Lib->timezone->nowSql('cd.timezone') . ' FROM ' . DB_PREFIX . "event_calendardetail cd
            WHERE event_calendardetail_id IN ($west, $east, $none)")->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame([$west => '2027-02-09 23:30:00', $east => '2027-02-10 02:30:00', $none => '2027-02-10 01:30:00'], $read);
    }

    public function testAnswersCloseWhenTheEventEndsThere(): void
    {
        $west = $this->event(self::WEST, '2027-02-09 20:00:00', '2027-02-09 23:45:00')['detail_id'];
        $east = $this->event(self::EAST, '2027-02-09 20:00:00', '2027-02-09 23:45:00')['detail_id'];
        Timezone::$now = strtotime(self::LATE);
        foreach (['datetime', 'date_only'] as $gate) {
            $this->assertFalse($this->ended($west, $gate), $gate);
            $this->assertTrue($this->ended($east, $gate), $gate);
        }
        Timezone::$now = strtotime('2027-02-10 07:50 UTC');
        $this->assertTrue($this->ended($west, 'datetime'));
        $this->assertFalse($this->ended($west, 'date_only'), 'still that day');
    }

    public function testAPlayersOwnListKeepsAnEventThroughItsLastDayThere(): void
    {
        $west = $this->event(self::WEST, '2027-02-09 10:00:00', '2027-02-09 16:00:00')['detail_id'];
        $east = $this->event(self::EAST, '2027-02-09 10:00:00', '2027-02-09 16:00:00')['detail_id'];
        $this->fixture->insertRsvp($west, $this->player, 'going');
        $this->fixture->insertRsvp($east, $this->player, 'going');
        $listed = function (): array {
            return array_column((new Event())->GetUpcomingRsvps(['MundaneId' => $this->player])['UpcomingRsvps'], 'EventCalendarDetailId');
        };
        Timezone::$now = strtotime(self::LATE);
        $this->assertSame([$west], $listed());
        Timezone::$now = strtotime('2027-02-10 08:30 UTC');
        $this->assertSame([], $listed());
    }

    public function testComingEventsDropOffWhenTheyStartThere(): void
    {
        $west = $this->event(self::WEST, '2027-02-09 23:45:00', '2027-02-11 12:00:00');
        $east = $this->event(self::EAST, '2027-02-09 23:45:00', '2027-02-11 12:00:00');
        Timezone::$now = strtotime(self::LATE);
        $listed = array_column((new Event())->GetKingdomUpcomingEventsWithoutRsvp([
            'KingdomId' => $west['kingdom_id'], 'MundaneId' => $this->player, 'Limit' => 500,
        ])['KingdomEvents'], 'EventCalendarDetailId');
        $this->assertContains($west['detail_id'], $listed);
        $this->assertNotContains($east['detail_id'], $listed);
    }

    public function testAnEventOpensOnItsNextDateThere(): void
    {
        foreach ([[self::WEST, true], [self::EAST, false]] as [$zone, $tonight]) {
            $event = $this->event($zone, '2027-02-09 23:45:00', '2027-02-10 01:00:00');
            $later = $this->fixture->createDetailOnEvent($event['event_id'], '2027-03-09 12:00:00', '2027-03-09 16:00:00');
            $this->setZone($later, $zone);
            Timezone::$now = strtotime(self::LATE);
            $opens = (new EventPlanning())->GetDefaultOccurrenceId(['EventId' => $event['event_id']])['EventCalendarDetailId'];
            $this->assertSame($tonight ? $event['detail_id'] : $later, $opens, $zone);
        }
    }

    public function testThePastMarkOnKingdomAndParkPages(): void
    {
        // These lists also look back a week from the database's clock, so the dates are near today's.
        $today     = gmdate('Y-m-d');
        $yesterday = gmdate('Y-m-d', strtotime("$today -1 day UTC"));
        $west = $this->event(self::WEST, "$yesterday 10:00:00", "$yesterday 16:00:00");
        $east = $this->event(self::EAST, "$yesterday 10:00:00", "$yesterday 16:00:00");
        Timezone::$now = strtotime("$today 06:30 UTC");
        $kingdom = (new KingdomProfile())->buildProfileEventBundle($west['kingdom_id'], 0, false, false, false)['event_summary'];
        $park    = (new ParkProfile())->buildProfileEventBundle($west['park_id'], $west['kingdom_id'], 0, false)['event_summary'];
        foreach ([$kingdom, $park] as $list) {
            $past = array_column($list, 'IsPast', 'NextDetailId');
            $this->assertFalse($past[$west['detail_id']]);
            $this->assertTrue($past[$east['detail_id']]);
        }
    }

    public function testTheCalendarFeedGivesRealTimes(): void
    {
        $west = $this->event(self::WEST, '2027-02-20 10:00:00', '2027-02-20 16:00:00');
        $east = $this->event(self::EAST, '2027-07-20 10:00:00', '0000-00-00 00:00:00');
        Timezone::$now = strtotime(self::LATE);
        $feed = (new KingdomProfile())->ExportKingdomEventsIcs($west['kingdom_id'], 'Test');
        $this->assertStringContainsString("DTSTART:20270220T180000Z\r\nDTEND:20270221T000000Z", $this->entry($feed, $west), '10 AM Pacific');
        $this->assertStringContainsString("DTSTART:20270720T140000Z\r\nDTEND:20270720T150000Z", $this->entry($feed, $east), '10 AM Eastern, in summer');
    }

    public function testTheCalendarFeedLeavesOutDrafts(): void
    {
        $event = $this->event(self::WEST, '2027-02-20 10:00:00', '2027-02-20 16:00:00');
        Timezone::$now = strtotime(self::LATE);
        $listed = fn (): bool => str_contains((new KingdomProfile())->ExportKingdomEventsIcs($event['kingdom_id'], 'Test'), "UID:event-{$event['event_id']}-");
        $this->assertTrue($listed());
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "event SET status = 'draft' WHERE event_id = {$event['event_id']}");
        $this->assertFalse($listed());
    }

    public function testACheckInLinkLastsADayPastTheEndThere(): void
    {
        $admin = $this->fixture->createGrantorWithAuth(AUTH_ADMIN, 0, AUTH_ADMIN, 'link');
        $wall  = fn (string $zone, string $when) => (new DateTime($when, new DateTimeZone($zone)))->format('Y-m-d H:i:00');
        $link  = function (array $event, bool $detail) use ($admin): array {
            unset($_SESSION['is_authorized_mundane_id']);
            return (new Attendance())->CreateAttendanceLink([
                'Token' => $admin['token'], 'EventId' => $event['event_id'], 'EventCalendarDetailId' => $detail ? $event['detail_id'] : 0, 'Credits' => 1,
            ]);
        };
        foreach ([self::WEST, 'Pacific/Honolulu', self::EAST] as $zone) {
            // Opens a day ahead by the clock there, whatever the server's says.
            $open = $this->event($zone, $wall($zone, '+23 hours 30 minutes'), $wall($zone, '+30 hours'));
            foreach ([true, false] as $detail) {
                $made = $link($open, $detail);
                $this->assertSame(0, $made['Status'], "$zone: " . json_encode($made));
            }
            $ends = $this->pdo->query('SELECT DISTINCT expires_at FROM ' . DB_PREFIX . "attendance_link WHERE event_id = {$open['event_id']}")->fetchAll(PDO::FETCH_COLUMN);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "attendance_link WHERE event_id = {$open['event_id']}");
            $this->assertCount(1, $ends);
            $this->assertEqualsWithDelta(time() + 54 * 3600, strtotime($ends[0] . ' UTC'), 120, $zone);
            $shut = $this->event($zone, $wall($zone, '+24 hours 30 minutes'), $wall($zone, '+30 hours'));
            $this->assertNotSame(0, $link($shut, true)['Status'], $zone);
        }
    }

    /** @return array{event_id: int, detail_id: int, kingdom_id: int, park_id: int, mundane_id: int} */
    private function event(?string $zone, string $start, string $end): array
    {
        $event = $this->fixture->createPublishedEvent('now');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event_calendardetail SET event_start = ?, event_end = ? WHERE event_calendardetail_id = ?')
            ->execute([$start, $end, $event['detail_id']]);
        $this->setZone($event['detail_id'], $zone);
        return $event;
    }

    private function setZone(int $detail, ?string $zone): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event_calendardetail SET timezone = ? WHERE event_calendardetail_id = ?')->execute([$zone, $detail]);
    }

    private function ended(int $detail, string $gate): bool
    {
        return (new ReflectionMethod(Event::class, '_isDetailEnded'))->invoke(new Event(), $detail, $gate);
    }

    /** One event's part of the feed. */
    private function entry(string $feed, array $event): string
    {
        $from = strpos($feed, "UID:event-{$event['event_id']}-{$event['detail_id']}@ork3");
        $this->assertNotFalse($from);
        return substr($feed, $from, 250);
    }
}
