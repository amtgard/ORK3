<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Who may see and change an event (drafts, staff flags, past occurrences), an
 * occurrence's dates and deletion, cancelling and postponing, what a player is
 * running, and the history of edits.
 */
final class EventStatusHistoryTest extends TestCase
{
    private EventPlanningFixture $fixture;

    private EventPlanning $planning;

    private Event $event;

    private PDO $pdo;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        $this->fixture = EventPlanningFixture::create();
        $this->planning = new EventPlanning();
        $this->event = new Event();
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    // ---- Drafts -----------------------------------------------------------

    public function testADraftIsHiddenFromEveryoneButThoseWhoRunIt(): void
    {
        $ctx = $this->fixture->createPublishedEvent('draft', 'draft');
        $manager = $this->manager($ctx);
        $staff = $this->fixture->createGrantorWithoutAuth('draft-staff');
        $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], 'Gate', canAttendance: true);
        $stranger = $this->fixture->createGrantorWithoutAuth('draft-stranger');

        $this->assertFalse($this->planning->CanViewEvent(0, $ctx['event_id']));
        $this->assertFalse($this->planning->CanViewEvent($stranger['mundane_id'], $ctx['event_id'], $ctx['detail_id']));
        $this->assertTrue($this->planning->CanViewEvent($manager['mundane_id'], $ctx['event_id']));
        $this->assertTrue($this->planning->CanViewEvent($staff['mundane_id'], $ctx['event_id'], $ctx['detail_id']));
    }

    public function testADraftIsLeftOutOfRedirectsFeedsAndRsvpLists(): void
    {
        $ctx = $this->fixture->createPublishedEvent('hidden-draft', 'draft');
        $player = $this->fixture->createPlayer('hidden-rsvp');
        $this->fixture->insertRsvp($ctx['detail_id'], $player, 'going');

        $this->assertSame('', (string) $this->event->GetEventSummaryForRedirect($ctx['event_id'])['Name']);
        $this->assertSame([], $this->event->GetUpcomingRsvps(['MundaneId' => $player])['UpcomingRsvps'] ?? null);
        $this->assertStringNotContainsString('hidden-draft', $this->ics($ctx['kingdom_id']));
    }

    // ---- can_manage staff -------------------------------------------------

    public function testManagingStaffMayTakeAttendanceAndRemoveRsvps(): void
    {
        $ctx = $this->fixture->createPublishedEvent('mgr-att');
        $staff = $this->fixture->createGrantorWithoutAuth('mgr-att-staff');
        $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], 'Autocrat', canManage: true);
        $other = $this->fixture->createGrantorWithoutAuth('mgr-att-other');
        $this->fixture->insertStaff($ctx['detail_id'], $other['mundane_id'], 'Cook', canFeast: true);

        $this->assertTrue($this->planning->StaffMayTakeAttendance($staff['mundane_id'], $ctx['detail_id']));
        $this->assertFalse($this->planning->StaffMayTakeAttendance($other['mundane_id'], $ctx['detail_id']));
        $this->assertTrue($this->planning->CanRemoveRsvp($staff['mundane_id'], $ctx['event_id'], $ctx['detail_id']));

        $before = $this->maxId('attendance', 'attendance_id');
        $request = [
            'Token' => $other['token'],
            'MundaneId' => $ctx['mundane_id'],
            'ClassId' => $this->fixture->firstClassId(),
            'Date' => date('Y-m-d', strtotime('+7 days')),
            'Credits' => 1,
            'EventCalendarDetailId' => $ctx['detail_id'],
        ];
        $attendance = new Attendance();
        $attendance->AddAttendance($request);
        $this->assertSame($before, $this->maxId('attendance', 'attendance_id'), 'a cook may not');

        unset($_SESSION['is_authorized_mundane_id']);
        $r = $attendance->AddAttendance(['Token' => $staff['token']] + $request);
        $this->assertOk($r);
        $this->assertSame(1, $this->fixture->countAttendanceOnDetail($ctx['detail_id']));
        $id = $this->maxId('attendance', 'attendance_id');
        $this->fixture->trackAttendance($id);

        unset($_SESSION['is_authorized_mundane_id']);
        $this->assertOk($attendance->RemoveAttendance(['Token' => $staff['token'], 'AttendanceId' => $id]));
        $this->assertSame(0, $this->fixture->countAttendanceOnDetail($ctx['detail_id']));
    }

    // ---- Past occurrences -------------------------------------------------

    public function testRunningAPastOccurrenceDoesNotGiveTheEvent(): void
    {
        $ctx = $this->fixture->createPublishedEvent('past-mgr');
        $past = $this->fixture->createDetailOnEvent(
            $ctx['event_id'],
            date('Y-m-d H:i:s', strtotime('-370 days')),
            date('Y-m-d H:i:s', strtotime('-368 days')),
        );
        $staff = $this->fixture->createGrantorWithoutAuth('past-mgr-staff');
        $this->fixture->insertStaff($past, $staff['mundane_id'], 'Autocrat', canManage: true);
        $now = $this->fixture->createGrantorWithoutAuth('now-mgr-staff');
        $this->fixture->insertStaff($ctx['detail_id'], $now['mundane_id'], 'Autocrat', canManage: true);

        $may = fn (array $who, int $detail) => $this->planning->CanManageEventDetail($who['mundane_id'], $ctx['event_id'], $detail, 'manage');
        $this->assertTrue($may($staff, $past), 'their own occurrence stays theirs');
        $this->assertFalse($may($staff, 0));
        $this->assertTrue($may($now, 0));

        $r = $this->planning->SetEventStatus(['Token' => $staff['token'], 'EventId' => $ctx['event_id'], 'Status' => 'draft']);
        $this->assertNotOk($r);
        $this->assertSame('published', $this->fixture->fetchEventStatus($ctx['event_id']));
    }

    public function testTheManagerOfAnEventsLastOccurrenceKeepsItUntilThereIsANewOne(): void
    {
        $ctx = $this->fixture->createPastPublishedEventAtPark($this->fixture->firstParkId(), $this->fixture->firstKingdomId(), 'last-mgr');
        $staff = $this->fixture->createGrantorWithoutAuth('last-mgr-staff');
        $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], 'Autocrat', canManage: true);

        $this->assertTrue($this->planning->CanManageEventDetail($staff['mundane_id'], $ctx['event_id'], 0, 'manage'));
    }

    // ---- Dates ------------------------------------------------------------

    /** @return array<string, array{?string, ?string, bool}> */
    public static function dates(): array
    {
        return [
            'end after start' => ['2027-05-01 09:00', '2027-05-03 16:00', false],
            'same moment' => ['2027-05-01 09:00', '2027-05-01 09:00', false],
            'an hour before' => ['2027-05-01 09:00', '2027-05-01 08:00', true],
            'days before, picker format' => ['2027-05-03T09:00', '2027-05-01T09:00', true],
            'same day, no time' => ['2027-05-01 09:00', '2027-05-01', false],
            'day before, no time' => ['2027-05-01 09:00', '2027-04-30', true],
            'no end' => ['2027-05-01 09:00', '', false],
            'null end' => ['2027-05-01 09:00', null, false],
            'zero end' => ['2027-05-01 09:00', '0000-00-00 00:00:00', false],
            'unreadable end' => ['2027-05-01 09:00', 'soon', false],
        ];
    }

    #[PHPUnit\Framework\Attributes\DataProvider('dates')]
    public function testEndsBeforeStart(?string $start, ?string $end, bool $expected): void
    {
        $this->assertSame($expected, Event::EndsBeforeStart($start, $end));
    }

    public function testAnOccurrenceCannotEndBeforeItStarts(): void
    {
        $ctx = $this->fixture->createPublishedEvent('dates');
        $manager = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $ctx['event_id'], AUTH_CREATE, 'dates-mgr');
        $count = 'SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ' . $ctx['event_id'];
        $row = $this->detailRow($ctx['detail_id']);

        $r = $this->event->CreateEventDetails($this->details($manager, $ctx, '2027-05-03 09:00', '2027-05-01 09:00'));
        $this->assertNotOk($r);
        $this->assertSame(1, (int) $this->pdo->query($count)->fetchColumn());

        $r = $this->event->SetEventDetails($this->details($manager, $ctx, '2027-05-03 09:00', '2027-05-01 09:00'));
        $this->assertNotOk($r);
        $this->assertSame($row, $this->detailRow($ctx['detail_id']));

        $this->assertOk($this->event->SetEventDetails($this->details($manager, $ctx, '2027-05-01 09:00', '2027-05-03 09:00')));
        $this->assertSame('2027-05-01 09:00:00', $this->detailRow($ctx['detail_id'])['event_start']);
    }

    // ---- Deleting ---------------------------------------------------------

    public function testAnOccurrenceWithRsvpsIsNotDeleted(): void
    {
        $ctx = $this->fixture->createPublishedEvent('del');
        $manager = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $ctx['event_id'], AUTH_CREATE, 'del-mgr');
        $player = $this->fixture->createPlayer('del-rsvp');
        $this->fixture->insertRsvp($ctx['detail_id'], $player, 'interested');
        $request = ['Token' => $manager['token'], 'EventCalendarDetailId' => $ctx['detail_id']];

        $r = $this->event->DeleteEventDetail($request);
        $this->assertNotOk($r);
        $this->assertStringContainsString('Cancel it instead', json_encode($r));
        $this->assertSame(1, $this->rsvpCount($ctx['detail_id']));
        $this->assertNotFalse($this->detailRow($ctx['detail_id']));

        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_rsvp WHERE event_calendardetail_id = ' . $ctx['detail_id']);
        $this->assertOk($this->event->DeleteEventDetail($request));
        $this->assertFalse($this->detailRow($ctx['detail_id']));
    }

    // ---- Cancel / postpone ------------------------------------------------

    public function testCancellingKeepsTheRsvpsAndTellsThePeopleBehindThem(): void
    {
        $ctx = $this->fixture->createPublishedEvent('cancel');
        $manager = $this->manager($ctx);
        $going = $this->fixture->createPlayer('cancel-going');
        $interested = $this->fixture->createPlayer('cancel-interested');
        $this->fixture->insertRsvp($ctx['detail_id'], $going, 'going');
        $this->fixture->insertRsvp($ctx['detail_id'], $interested, 'interested');
        $this->fixture->insertRsvp($ctx['detail_id'], $manager['mundane_id'], 'going');

        $r = $this->setStatus($manager, $ctx, 'cancelled', 'Flooded');
        $this->assertOk($r);
        $this->assertSame(2, $r['Notified'], 'not the person who cancelled it');
        $notes = $this->notifications($going);
        $this->assertCount(1, $notes);
        $this->assertSame('event_cancelled', $notes[0]['type']);
        $this->assertStringContainsString('Flooded', $notes[0]['message']);
        $this->assertStringContainsString("Event/detail/{$ctx['event_id']}/{$ctx['detail_id']}", $notes[0]['link']);
        $this->assertCount(1, $this->notifications($interested));
        $this->assertSame([], $this->notifications($manager['mundane_id']));
        $this->assertSame(3, $this->rsvpCount($ctx['detail_id']));

        $r = $this->setStatus($manager, $ctx, 'cancelled', 'Flooded badly');
        $this->assertOk($r);
        $this->assertSame(0, $r['Notified'], 'editing the note does not tell everyone again');
        $this->assertSame('Flooded badly', $this->detailRow($ctx['detail_id'])['status_note']);

        $r = $this->setStatus($manager, $ctx, 'scheduled');
        $this->assertSame(2, $r['Notified']);
        $row = $this->detailRow($ctx['detail_id']);
        $this->assertSame('scheduled', $row['occurrence_status']);
        $this->assertSame('', (string) $row['status_note']);
    }

    public function testCancellingADraftOrAPastOccurrenceTellsNobody(): void
    {
        $draft = $this->fixture->createPublishedEvent('cancel-draft', 'draft');
        $past = $this->fixture->createPastPublishedEventAtPark($this->fixture->firstParkId(), $this->fixture->firstKingdomId(), 'cancel-past');
        $player = $this->fixture->createPlayer('cancel-quiet');
        foreach ([$draft, $past] as $ctx) {
            $this->fixture->insertRsvp($ctx['detail_id'], $player, 'going');
            $r = $this->setStatus($this->manager($ctx), $ctx, 'cancelled');
            $this->assertOk($r);
            $this->assertSame(0, $r['Notified']);
        }
        $this->assertSame([], $this->notifications($player));
    }

    public function testOnlyThoseWhoManageItMayCancelAndOnlyWithAKnownStatus(): void
    {
        $ctx = $this->fixture->createPublishedEvent('cancel-auth');
        $elsewhere = $this->fixture->createPublishedEvent('cancel-else');
        $manager = $this->manager($ctx);

        $this->assertNotOk($this->setStatus($this->fixture->createGrantorWithoutAuth('cancel-no'), $ctx, 'cancelled'));
        $this->assertNotOk($this->setStatus(['mundane_id' => 0, 'token' => ''], $ctx, 'cancelled'));
        $this->assertNotOk($this->setStatus($manager, $ctx, 'exploded'));
        $this->assertNotOk($this->setStatus($manager, ['detail_id' => $elsewhere['detail_id']] + $ctx, 'cancelled'));
        $this->assertSame('scheduled', $this->detailRow($ctx['detail_id'])['occurrence_status']);
        $this->assertSame('scheduled', $this->detailRow($elsewhere['detail_id'])['occurrence_status']);
    }

    public function testACancelledOccurrenceTakesNoNewRsvpsButLetsPeopleOut(): void
    {
        $ctx = $this->fixture->createPublishedEvent('rsvp-off');
        $manager = $this->manager($ctx);
        $going = $this->fixture->createGrantorWithoutAuth('rsvp-off-going');
        $late = $this->fixture->createGrantorWithoutAuth('rsvp-off-late');
        $this->fixture->insertRsvp($ctx['detail_id'], $going['mundane_id'], 'going');
        $rsvp = function (array $who, string $status) use ($ctx): array {
            unset($_SESSION['is_authorized_mundane_id']);

            return $this->event->SetRsvp([
                'Token' => $who['token'],
                'EventCalendarDetailId' => $ctx['detail_id'],
                'MundaneId' => $who['mundane_id'],
                'RsvpStatus' => $status,
                'Status' => $status,
                'AllowToggleOff' => true,
            ]);
        };

        $this->setStatus($manager, $ctx, 'postponed');
        $this->assertOk($rsvp($late, 'going'));
        $this->assertOk($rsvp($late, 'going'));
        $this->assertSame(1, $this->rsvpCount($ctx['detail_id']));

        $this->setStatus($manager, $ctx, 'cancelled');
        $this->assertNotOk($rsvp($late, 'going'));
        $this->assertNotOk($rsvp($going, 'interested'));
        $this->assertSame(1, $this->rsvpCount($ctx['detail_id']));
        $this->assertOk($rsvp($going, 'going'));
        $this->assertSame(0, $this->rsvpCount($ctx['detail_id']));
    }

    public function testACancelledOccurrenceIsMarkedInTheCalendarFeed(): void
    {
        $ctx = $this->fixture->createPublishedEvent('ics-off');
        $this->assertStringNotContainsString('STATUS:CANCELLED', $this->icsEvent($ctx));

        $this->setStatus($this->manager($ctx), $ctx, 'cancelled', 'Flooded');
        $entry = $this->icsEvent($ctx);
        $this->assertStringContainsString('STATUS:CANCELLED', $entry);
        $this->assertStringContainsString('SUMMARY:Cancelled: ', $entry);
        $this->assertStringContainsString('Flooded', $entry);
    }

    // ---- What a player is running -----------------------------------------

    public function testUpcomingDutiesListRolesAndScheduleItems(): void
    {
        $ctx = $this->fixture->createPublishedEvent('duty');
        $player = $this->fixture->createPlayer('duty-player');
        $this->fixture->insertStaff($ctx['detail_id'], $player, 'Gate Lead');
        $day = date('Y-m-d', strtotime('+7 days'));
        $item = $this->fixture->insertScheduleAt($ctx['detail_id'], 'Ditch Class', 'Class', "$day 10:00:00", "$day 11:00:00");
        $this->fixture->insertScheduleLead($item, $player);
        $past = $this->fixture->createPastPublishedEventAtPark($ctx['park_id'], $ctx['kingdom_id'], 'duty-past');
        $this->fixture->insertStaff($past['detail_id'], $player, 'Old Job');

        $duties = $this->planning->GetUpcomingDuties($player, $player)['Duties'];
        $this->assertCount(1, $duties);
        $this->assertSame($ctx['detail_id'], $duties[0]['EventCalendarDetailId']);
        $this->assertSame(['Gate Lead'], $duties[0]['Roles']);
        $this->assertSame(['Ditch Class'], array_column($duties[0]['Items'], 'Title'));
        $this->assertSame('scheduled', $duties[0]['OccurrenceStatus']);
    }

    public function testDutiesOnADraftShowOnlyToThoseWhoMaySeeIt(): void
    {
        $ctx = $this->fixture->createPublishedEvent('duty-draft', 'draft');
        $player = $this->fixture->createPlayer('duty-draft-player');
        $this->fixture->insertStaff($ctx['detail_id'], $player, 'Gate Lead', canAttendance: true);

        $this->assertCount(1, $this->planning->GetUpcomingDuties($player, $player)['Duties']);
        $this->assertCount(1, $this->planning->GetUpcomingDuties($player, $this->manager($ctx)['mundane_id'])['Duties']);
        $this->assertSame([], $this->planning->GetUpcomingDuties($player, $this->fixture->createPlayer('duty-nosy'))['Duties']);
    }

    // ---- History ----------------------------------------------------------

    public function testHistoryShowsWhatChangedNewestFirst(): void
    {
        $ctx = $this->fixture->createPublishedEvent('hist');
        $manager = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $ctx['event_id'], AUTH_CREATE, 'hist-mgr');
        $start = date('Y-m-d', strtotime('+30 days'));
        $dates = $this->details($manager, $ctx, "$start 09:00", "$start 17:00");

        $this->assertOk($this->event->SetEventDetails($dates));
        $first = $this->history($manager, $ctx);
        $this->assertCount(1, $first);
        $this->assertOk($this->event->SetEventDetails($dates));
        $this->assertCount(1, $this->history($manager, $ctx), 'saving the same thing again is not a change');

        $this->assertOk($this->planning->SetEventStatus(['Token' => $manager['token'], 'EventId' => $ctx['event_id'], 'Status' => 'draft']));
        $this->setStatus($manager, $ctx, 'postponed', 'New date soon');
        $entries = $this->history($manager, $ctx);

        $this->assertCount(3, $entries);
        $this->assertStringContainsString('New date soon', json_encode($entries[0]['Changes']));
        $this->assertStringContainsStringIgnoringCase('draft', json_encode($entries[1]['Changes']));
        $this->assertStringContainsString('9:00', json_encode($entries[2]['Changes']));
        $this->assertSame($manager['mundane_id'], (int) $entries[0]['ById']);
    }

    public function testHistoryIsForThoseWhoManageTheOccurrenceAndKeepsToIt(): void
    {
        $ctx = $this->fixture->createPublishedEvent('hist-auth');
        $manager = $this->manager($ctx);
        $other = $this->fixture->createDetailOnEvent(
            $ctx['event_id'],
            date('Y-m-d H:i:s', strtotime('+100 days')),
            date('Y-m-d H:i:s', strtotime('+101 days')),
        );
        $this->setStatus($manager, $ctx, 'cancelled');

        $this->assertSame([], $this->history($manager, ['detail_id' => $other] + $ctx));
        $this->assertCount(1, $this->history($manager, $ctx));
        $request = ['EventId' => $ctx['event_id'], 'EventCalendarDetailId' => $ctx['detail_id']];
        unset($_SESSION['is_authorized_mundane_id']);
        $this->assertNotOk((new EventHistory())->GetHistory(['Token' => ''] + $request));
        $stranger = $this->fixture->createGrantorWithoutAuth('hist-no');
        $this->assertNotOk((new EventHistory())->GetHistory(['Token' => $stranger['token']] + $request));
    }

    // ---- Helpers ----------------------------------------------------------

    /** @return array{mundane_id: int, token: string} */
    private function manager(array $ctx): array
    {
        return $this->fixture->createGrantorWithAuth(AUTH_EVENT, $ctx['event_id'], AUTH_EDIT, 'mgr' . $ctx['event_id']);
    }

    private function setStatus(array $who, array $ctx, string $status, string $note = ''): array
    {
        unset($_SESSION['is_authorized_mundane_id']);

        return $this->planning->SetOccurrenceStatus([
            'Token' => $who['token'],
            'EventId' => $ctx['event_id'],
            'EventCalendarDetailId' => $ctx['detail_id'],
            'OccurrenceStatus' => $status,
            'Note' => $note,
        ]);
    }

    private function history(array $who, array $ctx): array
    {
        unset($_SESSION['is_authorized_mundane_id']);
        $r = (new EventHistory())->GetHistory([
            'Token' => $who['token'],
            'EventId' => $ctx['event_id'],
            'EventCalendarDetailId' => $ctx['detail_id'],
        ]);
        $this->assertOk($r);

        return $r['Entries'];
    }

    private function details(array $who, array $ctx, string $start, string $end): array
    {
        return [
            'Token' => $who['token'],
            'EventId' => $ctx['event_id'],
            'EventCalendarDetailId' => $ctx['detail_id'],
            'Current' => 1,
            'Price' => 0,
            'EventStart' => $start,
            'EventEnd' => $end,
            'Description' => 'History test',
            'Url' => '',
            'UrlName' => '',
            'Address' => '',
            'Province' => '',
            'PostalCode' => '',
            'City' => '',
            'Country' => '',
            'MapUrl' => '',
            'MapUrlName' => '',
            'AtParkId' => 0,
        ];
    }

    /** @return array<string, mixed>|false */
    private function detailRow(int $detailId): array|false
    {
        return $this->pdo->query(
            'SELECT event_start, event_end, occurrence_status, status_note FROM ' . DB_PREFIX
            . 'event_calendardetail WHERE event_calendardetail_id = ' . $detailId
        )->fetch(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    private function notifications(int $mundaneId): array
    {
        return $this->pdo->query(
            'SELECT type, message, link FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ' . $mundaneId
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    private function rsvpCount(int $detailId): int
    {
        return (int) $this->pdo->query(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_rsvp WHERE event_calendardetail_id = ' . $detailId
        )->fetchColumn();
    }

    private function maxId(string $table, string $column): int
    {
        return (int) $this->pdo->query("SELECT MAX($column) FROM " . DB_PREFIX . $table)->fetchColumn();
    }

    private function ics(int $kingdomId): string
    {
        // Unfold, so a long line can be searched.
        return str_replace("\r\n ", '', (new KingdomProfile())->ExportKingdomEventsIcs($kingdomId));
    }

    private function icsEvent(array $ctx): string
    {
        foreach (explode('BEGIN:VEVENT', $this->ics($ctx['kingdom_id'])) as $entry) {
            if (str_contains($entry, "Event/detail/{$ctx['event_id']}/{$ctx['detail_id']}") || str_contains($entry, 'Event ics-off')) {
                return $entry;
            }
        }
        $this->fail('the occurrence is not in the calendar feed');
    }

    private function statusOf(array $r): int
    {
        return (int) (is_array($r['Status'] ?? null) ? $r['Status']['Status'] : ($r['Status'] ?? -1));
    }

    private function assertOk(array $r): void
    {
        $this->assertSame(0, $this->statusOf($r), json_encode($r));
    }

    private function assertNotOk(array $r): void
    {
        $this->assertNotSame(0, $this->statusOf($r), json_encode($r));
    }
}
