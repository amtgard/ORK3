<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Gate Mode: who may open it, checking in and undoing it, the payment log, tickets
 * without an RSVP and who is shown them, and registering a newcomer at the gate.
 */
final class EventGateTest extends TestCase
{
    private EventPlanningFixture $fixture;

    private EventGate $gate;

    private PDO $pdo;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        $this->fixture = EventPlanningFixture::create();
        $this->gate = new EventGate();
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

    // ---- Access -------------------------------------------------------------

    public function testOnlyThoseWhoTakeAttendanceMayUseTheGate(): void
    {
        [$ctx, $staff] = $this->todaysEvent('access');
        $cook = $this->fixture->createGrantorWithoutAuth('access-cook');
        $this->fixture->insertStaff($ctx['detail_id'], $cook['mundane_id'], 'Cook');
        $player = $this->fixture->createPlayer('access-player');

        $calls = [
            'GetGate' => [],
            'GetState' => [],
            'GetCard' => ['MundaneId' => $player],
            'CheckIn' => ['MundaneId' => $player, 'ClassId' => $this->fixture->firstClassId()],
            'UndoCheckIn' => ['AttendanceId' => 1],
            'AddPayment' => $this->payment($player, [['Weekend', 20]]),
            'VoidPayment' => ['PaymentIds' => [1]],
            'CreateNewcomerLink' => ['ParkId' => $ctx['park_id']],
        ];
        foreach ($calls as $method => $extra) {
            $this->assertSame(ServiceErrorIds::NoAuthorization, $this->code($this->call($method, $ctx, $cook, $extra)), $method);
            $this->assertNotSame(0, $this->code($this->call($method, $ctx, ['token' => ''], $extra)), $method . ' signed out');
        }
        $this->assertOk($this->call('GetState', $ctx, $staff));

        // Rights on one occurrence are not rights on another.
        $other = $this->fixture->createPublishedEventOn('access-other', date('Y-m-d'));
        $this->assertSame(ServiceErrorIds::NoAuthorization, $this->code($this->call('GetState', $other, $staff)));
        $this->assertNotSame(0, $this->code($this->call('GetState', ['event_id' => $ctx['event_id'], 'detail_id' => $other['detail_id']], $staff)));
    }

    // ---- State --------------------------------------------------------------

    public function testEveryStationSeesWhatAnotherOneDid(): void
    {
        [$ctx, $staff] = $this->todaysEvent('sync');
        $player = $this->fixture->createPlayer('sync-player');
        $this->fixture->insertRsvp($ctx['detail_id'], $player, 'going');

        $first = $this->call('GetState', $ctx, $staff);
        $this->assertSame([$player], array_column($first['People'], 'MundaneId'));
        $this->assertFalse($this->call('GetState', $ctx, $staff, ['Version' => $first['Version']])['Changed']);

        $seen = [$first['Version']];
        $changes = [
            fn () => $this->call('CheckIn', $ctx, $staff, ['MundaneId' => $player, 'ClassId' => $this->fixture->firstClassId()]),
            fn () => $this->call('AddPayment', $ctx, $staff, $this->payment($player, [['Weekend', 20]])),
            fn () => $this->call('VoidPayment', $ctx, $staff, ['PaymentIds' => [$this->paymentIds($ctx)[0]]]),
            fn () => $this->call('VoidPayment', $ctx, $staff, ['PaymentIds' => [$this->paymentIds($ctx)[0]], 'Restore' => true]),
            fn () => $this->call('UndoCheckIn', $ctx, $staff, ['AttendanceId' => $this->person($ctx, $staff, $player)['AttendanceId']]),
            fn () => ['Status' => $this->pdo->exec('UPDATE ' . DB_PREFIX . "event_calendardetail SET occurrence_status = 'cancelled' WHERE event_calendardetail_id = " . $ctx['detail_id']) - 1],
        ];
        foreach ($changes as $i => $change) {
            $this->assertOk($change());
            $state = $this->call('GetState', $ctx, $staff, ['Version' => end($seen)]);
            $this->assertTrue($state['Changed'], 'change ' . $i);
            $seen[] = $state['Version'];
        }
    }

    // ---- Check-in -----------------------------------------------------------

    public function testCheckInCreditsOnceAndCanBeUndone(): void
    {
        [$ctx, $staff] = $this->todaysEvent('once');
        $player = $this->fixture->createPlayer('once-player');
        $request = ['MundaneId' => $player, 'ClassId' => $this->fixture->firstClassId(), 'Credits' => 2];

        $r = $this->call('CheckIn', $ctx, $staff, $request);
        $this->assertOk($r);
        $person = $this->person($ctx, $staff, $player);
        $this->assertSame($r['AttendanceId'], $person['AttendanceId']);
        $this->assertSame(2.0, $person['Credits']);

        $again = $this->call('CheckIn', $ctx, $staff, $request);
        $this->assertStringContainsString('already checked in', $again['Detail']);
        $this->assertSame(1, $this->fixture->countAttendanceOnDetail($ctx['detail_id']));

        $this->assertOk($this->call('UndoCheckIn', $ctx, $staff, ['AttendanceId' => $r['AttendanceId']]));
        $this->assertSame(0, $this->fixture->countAttendanceOnDetail($ctx['detail_id']));
        $this->assertNotSame(0, $this->code($this->call('UndoCheckIn', $ctx, $staff, ['AttendanceId' => $r['AttendanceId']])));
    }

    public function testUndoReachesOnlyThisOccurrence(): void
    {
        [$ctx, $staff] = $this->todaysEvent('undo-scope');
        [$other, $otherStaff] = $this->todaysEvent('undo-other');
        $player = $this->fixture->createPlayer('undo-player');
        $r = $this->call('CheckIn', $other, $otherStaff, ['MundaneId' => $player, 'ClassId' => $this->fixture->firstClassId()]);
        $this->assertOk($r);

        $this->assertNotSame(0, $this->code($this->call('UndoCheckIn', $ctx, $staff, ['AttendanceId' => $r['AttendanceId']])));
        $this->assertSame(1, $this->fixture->countAttendanceOnDetail($other['detail_id']));
    }

    /** Both ways the ORK bans someone. */
    public static function bans(): array
    {
        return ['suspended' => ["suspended = 1, suspended_until = '2099-01-01'", '2099-01-01'], 'ban flag' => ['penalty_box = 1', '']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bans')]
    public function testABannedPlayerNeedsConfirming(string $ban, string $until): void
    {
        [$ctx, $staff] = $this->todaysEvent('ban');
        $player = $this->fixture->createPlayer('ban-player');
        $this->ban($player, $ban);
        $request = ['MundaneId' => $player, 'ClassId' => $this->fixture->firstClassId()];

        $person = $this->call('GetCard', $ctx, $staff, $request)['Person'];
        $this->assertTrue($person['Banned']);
        $this->assertSame($until, $person['BannedUntil']);
        $this->assertStringContainsString('monarchy', $this->call('CheckIn', $ctx, $staff, $request)['Detail']);
        $this->assertSame(0, $this->fixture->countAttendanceOnDetail($ctx['detail_id']));
        $this->assertOk($this->call('CheckIn', $ctx, $staff, $request + ['ConfirmBanned' => true]));
    }

    public function testASuspensionThatRanOutIsNoBan(): void
    {
        [$ctx, $staff] = $this->todaysEvent('ranout');
        $player = $this->fixture->createPlayer('ranout-player');
        $this->ban($player, "suspended = 1, suspended_until = '2020-01-01'");
        $this->assertFalse($this->call('GetCard', $ctx, $staff, ['MundaneId' => $player])['Person']['Banned']);
        $this->ban($player, "suspended_until = '" . date('Y-m-d') . "'");
        $this->assertTrue($this->call('GetCard', $ctx, $staff, ['MundaneId' => $player])['Person']['Banned'], 'its last day counts');
    }

    // ---- Search ----

    public function testSearchGoesFromTheParkOutwards(): void
    {
        [$ctx, $staff] = $this->todaysEvent('search');
        $name = 'Zq' . bin2hex(random_bytes(4));
        $far = $this->named($name . ' A', 0, 0);
        $kingdom = $this->named($name . ' B', $ctx['kingdom_id'], 0);
        $park = $this->named($name . ' C', $ctx['kingdom_id'], $ctx['park_id']);

        $groups = $this->search($ctx, $staff, $name);
        $this->assertSame(['Park Members' => [$park], 'Kingdom Members' => [$kingdom], 'Everyone Else' => [$far]], $groups);
    }

    public function testSearchNeverLeavesOutABannedPlayer(): void
    {
        [$ctx, $staff] = $this->todaysEvent('searchban');
        $name = 'Zq' . bin2hex(random_bytes(4));
        for ($i = 0; $i < 16; $i++) {
            $this->named($name . sprintf(' %02d', $i), 0, 0);
        }
        $banned = $this->named($name . ' zz', 0, 0);
        $this->ban($banned, 'penalty_box = 1');

        $r = $this->call('SearchPlayers', $ctx, $staff, ['Query' => $name]);
        $this->assertOk($r);
        $players = array_column(array_merge(...array_column($r['Groups'], 'Players')), 'Banned', 'MundaneId');
        $this->assertCount(16, $players);
        $this->assertSame([$banned => true], array_filter($players));
    }

    public function testOnlyTheGateMaySearchIt(): void
    {
        [$ctx] = $this->todaysEvent('searchauth');
        $stranger = $this->fixture->createGrantorWithoutAuth('searchauth-stranger');
        $this->assertNotSame(0, $this->code($this->call('SearchPlayers', $ctx, $stranger, ['Query' => 'arden'])));
    }

    // ---- Breadcrumbs ----

    public function testAKingdomEventShowsNoPark(): void
    {
        [$ctx, $staff] = $this->todaysEvent('crumbs');
        $path = $ctx['event_id'] . '/' . $ctx['detail_id'];
        $visited = ['park_id' => 987654, 'park_name' => 'Last Park Visited'];
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'event SET park_id = 0 WHERE event_id = ' . $ctx['event_id']);
        $html = $this->render($staff, 'gate', $path, $visited);
        $this->assertStringContainsString('GateConfig', $html);
        $this->assertStringNotContainsString('Last Park Visited', $html);
    }

    public function testCheckInWaitsForTheWindowButPaymentsDoNot(): void
    {
        [$ctx, $staff] = $this->todaysEvent('early', '+7 days');
        $player = $this->fixture->createPlayer('early-player');

        $r = $this->call('CheckIn', $ctx, $staff, ['MundaneId' => $player, 'ClassId' => $this->fixture->firstClassId()]);
        $this->assertStringContainsString('Check-in opens', $r['Detail']);
        $this->assertOk($this->call('AddPayment', $ctx, $staff, $this->payment($player, [['Weekend', 20]])));
    }

    public function testStaffCannotCreditSomeoneWhoSignedInThemselves(): void
    {
        // The second day of the event: a self sign-in is dated the first day, so the
        // unique key alone let both rows in.
        [$ctx, $staff] = $this->todaysEvent('double', '-1 day');
        $player = $this->fixture->createGrantorWithoutAuth('double-player');
        $class = $this->fixture->firstClassId();
        $attendance = new Attendance();
        $link = $attendance->CreateAttendanceLink([
            'Token' => $staff['token'], 'EventId' => $ctx['event_id'], 'EventCalendarDetailId' => $ctx['detail_id'], 'Credits' => 1,
        ]);
        $this->assertOk($link);
        $linkToken = $this->pdo->query('SELECT token FROM ' . DB_PREFIX . 'attendance_link WHERE event_calendardetail_id = ' . $ctx['detail_id'])->fetchColumn();
        unset($_SESSION['is_authorized_mundane_id']);
        $this->assertOk($attendance->UseAttendanceLink(['Token' => $player['token'], 'LinkToken' => $linkToken, 'ClassId' => $class]));

        unset($_SESSION['is_authorized_mundane_id']);
        $r = $attendance->AddAttendance([
            'Token' => $staff['token'], 'MundaneId' => $player['mundane_id'], 'ClassId' => $class,
            'Date' => date('Y-m-d'), 'Credits' => 1, 'EventCalendarDetailId' => $ctx['detail_id'],
        ]);
        $this->assertStringContainsString('already checked in', (string) $r['Detail']);
        $this->assertSame(1, $this->fixture->countAttendanceOnDetail($ctx['detail_id']));
        $this->assertSame('self sign-in', $this->person($ctx, $staff, $player['mundane_id'])['ArrivedBy']);
    }

    public function testACancelledEventTakesNoSignIns(): void
    {
        [$ctx, $staff] = $this->todaysEvent('off');
        $player = $this->fixture->createGrantorWithoutAuth('off-player');
        $class = $this->fixture->firstClassId();
        $attendance = new Attendance();
        $linkRequest = ['Token' => $staff['token'], 'EventId' => $ctx['event_id'], 'EventCalendarDetailId' => $ctx['detail_id'], 'Credits' => 1];
        $this->assertOk($attendance->CreateAttendanceLink($linkRequest));
        $linkToken = $this->pdo->query('SELECT token FROM ' . DB_PREFIX . 'attendance_link WHERE event_calendardetail_id = ' . $ctx['detail_id'])->fetchColumn();
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "event_calendardetail SET occurrence_status = 'cancelled' WHERE event_calendardetail_id = " . $ctx['detail_id']);

        $this->assertStringContainsString('cancelled', (string) $attendance->CreateAttendanceLink($linkRequest)['Detail']);
        $add = ['Token' => $staff['token'], 'MundaneId' => $player['mundane_id'], 'ClassId' => $class, 'Date' => date('Y-m-d'), 'Credits' => 1, 'EventCalendarDetailId' => $ctx['detail_id']];
        $this->assertStringContainsString('cancelled', (string) $attendance->AddAttendance($add)['Detail']);
        $this->assertNotSame(0, $this->code($this->call('CheckIn', $ctx, $staff, ['MundaneId' => $player['mundane_id'], 'ClassId' => $class])));
        unset($_SESSION['is_authorized_mundane_id']);
        $this->assertStringContainsString('cancelled', (string) $attendance->UseAttendanceLink(['Token' => $player['token'], 'LinkToken' => $linkToken, 'ClassId' => $class])['Detail']);
        $this->assertSame(0, $this->fixture->countAttendanceOnDetail($ctx['detail_id']));
    }

    // ---- Payments -----------------------------------------------------------

    public function testARepeatedPaymentRequestIsRecordedOnce(): void
    {
        [$ctx, $staff] = $this->todaysEvent('twice');
        $player = $this->fixture->createPlayer('twice-player');
        $request = $this->payment($player, [['Weekend', 20], ['Weekend', 20], ['Cloak hire', '5.5']]);

        $first = $this->call('AddPayment', $ctx, $staff, $request);
        $this->assertOk($first);
        $this->assertSame($first['PaymentIds'], $this->call('AddPayment', $ctx, $staff, $request)['PaymentIds']);
        $payments = $this->call('GetState', $ctx, $staff)['Payments'];
        $this->assertCount(3, $payments);
        $this->assertSame(45.5, array_sum(array_column($payments, 'Amount')));
        $this->assertSame(['Weekend', 'Weekend', 'Cloak hire'], $this->person($ctx, $staff, $player)['Tickets']);
    }

    public function testAPaymentMustMakeSense(): void
    {
        [$ctx, $staff] = $this->todaysEvent('bad-pay');
        $player = $this->fixture->createPlayer('bad-pay-player');
        $bad = [
            'nothing' => $this->payment($player, []),
            'negative' => $this->payment($player, [['Weekend', -5]]),
            'not a number' => $this->payment($player, [['Weekend', 'free']]),
            'no type' => $this->payment($player, [['', 5]]),
            'one bad line' => $this->payment($player, [['Weekend', 5], ['Feast', '']]),
            'method' => ['Method' => 'barter'] + $this->payment($player, [['Weekend', 5]]),
            'no token' => ['RequestToken' => ''] + $this->payment($player, [['Weekend', 5]]),
            'no such player' => $this->payment(999999999, [['Weekend', 5]]),
        ];
        foreach ($bad as $why => $request) {
            $this->assertNotSame(0, $this->code($this->call('AddPayment', $ctx, $staff, $request)), $why);
        }
        $this->assertSame([], $this->paymentIds($ctx));
        $this->assertOk($this->call('AddPayment', $ctx, $staff, $this->payment($player, [['Volunteer', 0]])));
    }

    public function testAPaymentOutlivesAChangeToTheEventsFees(): void
    {
        [$ctx, $staff] = $this->todaysEvent('fees');
        $player = $this->fixture->createPlayer('fees-player');
        $this->fixture->insertFee($ctx['detail_id'], 'Weekend', 20.0);
        $this->assertSame([['Type' => 'Weekend', 'Cost' => 20.0]], $this->call('GetGate', $ctx, $staff)['TicketTypes']);
        $this->assertOk($this->call('AddPayment', $ctx, $staff, $this->payment($player, [['Weekend', 20]])));
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_fees WHERE event_calendardetail_id = ' . $ctx['detail_id']);

        $this->assertSame(['Weekend'], $this->person($ctx, $staff, $player)['Tickets']);
    }

    public function testAVoidedPaymentStaysInTheLogAndIsNoTicket(): void
    {
        [$ctx, $staff] = $this->todaysEvent('void', '+7 days');
        $player = $this->fixture->createPlayer('void-player');
        $ids = $this->call('AddPayment', $ctx, $staff, $this->payment($player, [['Weekend', 20]]))['PaymentIds'];
        $this->assertCount(1, $this->invitations($player));

        $this->assertOk($this->call('VoidPayment', $ctx, $staff, ['PaymentIds' => $ids]));
        $state = $this->call('GetState', $ctx, $staff);
        $this->assertTrue($state['Payments'][0]['Voided']);
        $this->assertSame([], $state['People']);
        $this->assertSame([], $this->gate->GetTickets($player));
        $this->assertSame([], $this->invitations($player), 'an unread invitation goes with the ticket');

        $this->assertOk($this->call('VoidPayment', $ctx, $staff, ['PaymentIds' => $ids, 'Restore' => true]));
        $this->assertSame(['Weekend'], $this->gate->GetTickets($player)[0]['Tickets']);

        [$other, $otherStaff] = $this->todaysEvent('void-other');
        $this->assertNotSame(0, $this->code($this->call('VoidPayment', $other, $otherStaff, ['PaymentIds' => $ids])));
    }

    public function testMergingTwoAccountsKeepsTheTicket(): void
    {
        [$ctx, $staff] = $this->todaysEvent('merge');
        $from = $this->fixture->createPlayer('merge-from');
        $to = $this->fixture->createPlayer('merge-to');
        $admin = $this->fixture->createGrantorWithAuth(AUTH_ADMIN, 0, AUTH_ADMIN, 'merge-admin');
        $this->assertOk($this->call('AddPayment', $ctx, $staff, $this->payment($from, [['Weekend', 20]])));

        unset($_SESSION['is_authorized_mundane_id']);
        $this->assertOk((new Player())->MergePlayer(['Token' => $admin['token'], 'FromMundaneId' => $from, 'ToMundaneId' => $to]));
        $this->assertSame(['Weekend'], $this->person($ctx, $staff, $to)['Tickets']);
    }

    // ---- Paid, not RSVP'd ----------------------------------------------------

    public function testAPaidPlayerIsAskedToRsvpAndIsNotPutOnTheList(): void
    {
        [$ctx, $staff] = $this->todaysEvent('ask', '+7 days');
        $player = $this->fixture->createGrantorWithoutAuth('ask-player');
        $id = $player['mundane_id'];
        $this->assertOk($this->call('AddPayment', $ctx, $staff, $this->payment($id, [['Weekend', 20]])));
        $this->assertOk($this->call('AddPayment', $ctx, $staff, $this->payment($id, [['Feast', 10]])));

        $this->assertCount(1, $this->invitations($id), 'asked once, not once per ticket');
        $this->assertStringContainsString("It looks like you're attending", $this->invitations($id)[0]);
        $event = new Event();
        $this->assertSame([], $event->GetRsvpList(['Token' => $staff['token'], 'EventCalendarDetailId' => $ctx['detail_id']])['RsvpPlayers'], 'the RSVP list');
        $this->assertStringContainsString('<strong>0</strong> Going', $this->render($staff, 'detail', $ctx['event_id'] . '/' . $ctx['detail_id']), 'the public count');
        unset($_SESSION['is_authorized_mundane_id']);
        $this->assertSame([], $event->GetUpcomingRsvps(['MundaneId' => $id])['UpcomingRsvps'], 'what others see on the profile');

        $ticket = $this->gate->GetTickets($id)[0];
        $this->assertSame([true, '', ['Weekend', 'Feast']], [$ticket['AskToRsvp'], $ticket['Rsvp'], $ticket['Tickets']]);

        unset($_SESSION['is_authorized_mundane_id']);
        $this->assertOk($event->SetRsvp(['Token' => $player['token'], 'EventCalendarDetailId' => $ctx['detail_id'], 'MundaneId' => $id, 'Status' => 'going']));
        $ticket = $this->gate->GetTickets($id)[0];
        $this->assertSame([false, 'going'], [$ticket['AskToRsvp'], $ticket['Rsvp']]);
        $this->assertSame([], $this->gate->PaidWithoutRsvp($ctx['detail_id']));
    }

    public function testSomeoneWithAnRsvpOrAlreadyHereIsNotAsked(): void
    {
        [$ctx, $staff] = $this->todaysEvent('no-ask');
        $going = $this->fixture->createPlayer('no-ask-going');
        $this->fixture->insertRsvp($ctx['detail_id'], $going, 'going');
        $here = $this->fixture->createPlayer('no-ask-here');
        $this->assertOk($this->call('CheckIn', $ctx, $staff, ['MundaneId' => $here, 'ClassId' => $this->fixture->firstClassId()]));
        foreach ([$going, $here] as $player) {
            $this->assertOk($this->call('AddPayment', $ctx, $staff, $this->payment($player, [['Weekend', 20]])));
            $this->assertSame([], $this->invitations($player));
            $this->assertFalse($this->gate->GetTickets($player)[0]['AskToRsvp']);
        }
    }

    public function testThePageTellsStaffAndThePayerOnly(): void
    {
        [$ctx, $staff] = $this->todaysEvent('page', '+7 days');
        $payer = $this->fixture->createGrantorWithoutAuth('page-payer');
        $stranger = $this->fixture->createGrantorWithoutAuth('page-stranger');
        $this->assertOk($this->call('AddPayment', $ctx, $staff, $this->payment($payer['mundane_id'], [['Sapphire weekend', 20]])));
        $path = $ctx['event_id'] . '/' . $ctx['detail_id'];

        $html = $this->render($staff, 'detail', $path);
        $this->assertStringContainsString('Paid, no RSVP (1)', $html);
        $this->assertStringContainsString('page-payer', $html);
        $this->assertStringContainsString('data-pay="' . $payer['mundane_id'] . '"', $html, 'staff can work the payments a week ahead');
        $this->assertStringContainsString('EvPayConfig', $html);
        $html = $this->render($payer, 'detail', $path);
        $this->assertStringNotContainsString('EvPayConfig', $html);
        $this->assertStringContainsString("It looks like you're attending", $html);
        $this->assertStringNotContainsString('Paid, no RSVP (', $html);
        foreach ([$stranger, ['mundane_id' => 0, 'token' => '']] as $viewer) {
            $html = $this->render($viewer, 'detail', $path);
            $this->assertStringNotContainsString('page-payer', $html);
            $this->assertStringNotContainsString('Sapphire weekend', $html);
            $this->assertStringNotContainsString('Event/gate', $html);
            $this->assertStringNotContainsString('EvPayConfig', $html);
        }
        $this->assertStringContainsString('window.GateConfig', $this->render($staff, 'gate', $path));
        $this->assertStringNotContainsString('GateConfig', $this->render($stranger, 'gate', $path));
    }

    public function testAPaidPlayerHearsOfACancellationAndProtectsTheOccurrence(): void
    {
        [$ctx, $staff] = $this->todaysEvent('tell', '+7 days');
        $boss = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $ctx['event_id'], AUTH_CREATE, 'tell-boss');
        $player = $this->fixture->createPlayer('tell-player');
        $ids = $this->call('AddPayment', $ctx, $staff, $this->payment($player, [['Weekend', 20]]))['PaymentIds'];
        $this->assertOk($this->call('VoidPayment', $ctx, $staff, ['PaymentIds' => $ids, 'Restore' => true]));

        unset($_SESSION['is_authorized_mundane_id']);
        $r = (new EventPlanning())->SetOccurrenceStatus([
            'Token' => $boss['token'], 'EventId' => $ctx['event_id'], 'EventCalendarDetailId' => $ctx['detail_id'], 'OccurrenceStatus' => 'cancelled', 'Note' => '',
        ]);
        $this->assertOk($r);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "notification WHERE type = 'event_cancelled' AND mundane_id = " . $player)->fetchColumn());

        $delete = (new Event())->DeleteEventDetail(['Token' => $boss['token'], 'EventCalendarDetailId' => $ctx['detail_id']]);
        $this->assertStringContainsString('payments', (string) $delete['Detail']);
    }

    // ---- Newcomers ----------------------------------------------------------

    public function testANewcomerRegistersAtTheGateAndIsCheckedInOnce(): void
    {
        [$ctx, $staff] = $this->todaysEvent('new');
        $parks = array_column($this->call('GetGate', $ctx, $staff)['Parks'], 'ParkId');
        $this->assertSame($ctx['park_id'], $parks[0], 'the host park is offered first');
        $this->assertNotSame(0, $this->code($this->call('CreateNewcomerLink', $ctx, $staff, ['ParkId' => 999999999])));
        $link = $this->call('CreateNewcomerLink', $ctx, $staff, ['ParkId' => $ctx['park_id']]);
        $this->assertOk($link);

        $name = 'gate' . bin2hex(random_bytes(4));
        $r = (new Player())->SelfRegister([
            'SelfRegToken' => $link['LinkToken'], 'Persona' => 'New ' . $name, 'GivenName' => 'New', 'Surname' => 'Comer',
            'Email' => $name . '@example.test', 'UserName' => $name, 'Password' => 'correct horse',
        ]);
        $this->assertOk($r);
        $id = (int) $r['Detail']['mundane_id'];
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'attendance WHERE mundane_id = ' . $id)->fetchColumn(), 'the first credit comes from checking in');

        $person = $this->person($ctx, $staff, $id);
        $this->assertSame([true, false, 0], [$person['IsNew'], $person['Waivered'], $person['AttendanceId']]);
        $this->assertSame($ctx['event_id'], $this->gate->GetNewcomerWelcome($link['LinkToken'], $id)['EventId']);
        $this->assertNull($this->gate->GetNewcomerWelcome($link['LinkToken'], $staff['mundane_id']));

        $this->assertOk($this->call('CheckIn', $ctx, $staff, ['MundaneId' => $id, 'ClassId' => $this->fixture->firstClassId()]));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'attendance WHERE mundane_id = ' . $id)->fetchColumn());
    }

    // ---- Helpers ------------------------------------------------------------

    /** @return array{0: array, 1: array} the event, and someone who may take its attendance but no more */
    private function todaysEvent(string $suffix, string $day = 'today'): array
    {
        $ctx = $this->fixture->createPublishedEventOn($suffix, date('Y-m-d', strtotime($day)));
        $staff = $this->fixture->createGrantorWithoutAuth($suffix . '-gate');
        $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], 'Gate', canAttendance: true);

        return [$ctx, $staff];
    }

    private function call(string $method, array $ctx, array $actor, array $extra = []): array
    {
        unset($_SESSION['is_authorized_mundane_id']);

        return $this->gate->$method([
            'Token' => $actor['token'],
            'EventId' => $ctx['event_id'],
            'EventCalendarDetailId' => $ctx['detail_id'],
        ] + $extra);
    }

    private function payment(int $mundaneId, array $tickets): array
    {
        return [
            'MundaneId' => $mundaneId,
            'Tickets' => array_map(fn ($t) => ['Type' => $t[0], 'Amount' => $t[1]], $tickets),
            'Method' => 'cash',
            'RequestToken' => bin2hex(random_bytes(16)),
        ];
    }

    private function person(array $ctx, array $actor, int $mundaneId): ?array
    {
        return array_column($this->call('GetState', $ctx, $actor)['People'], null, 'MundaneId')[$mundaneId] ?? null;
    }

    /** @return list<int> */
    private function paymentIds(array $ctx): array
    {
        return array_map('intval', $this->pdo->query(
            'SELECT event_payment_id FROM ' . DB_PREFIX . 'event_payment WHERE event_calendardetail_id = ' . $ctx['detail_id'] . ' ORDER BY event_payment_id'
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<string> */
    private function invitations(int $mundaneId): array
    {
        return $this->pdo->query('SELECT message FROM ' . DB_PREFIX . "notification WHERE type = 'event_ticket' AND mundane_id = " . $mundaneId)->fetchAll(PDO::FETCH_COLUMN);
    }

    private function code(array $r): int
    {
        return (int) (is_array($r['Status'] ?? null) ? $r['Status']['Status'] : ($r['Status'] ?? 1));
    }

    private function assertOk(array $r): void
    {
        $this->assertSame(0, $this->code($r), json_encode($r));
    }

    private function ban(int $mundaneId, string $set): void
    {
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET {$set} WHERE mundane_id = {$mundaneId}");
    }

    private function named(string $persona, int $kingdomId, int $parkId): int
    {
        $id = $this->fixture->createPlayer(strtolower(str_replace(' ', '-', $persona)));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET persona = ?, kingdom_id = ?, park_id = ? WHERE mundane_id = ?')
            ->execute([$persona, $kingdomId, $parkId, $id]);

        return $id;
    }

    /** @return array<string, list<int>> player ids by group label */
    private function search(array $ctx, array $actor, string $query): array
    {
        $r = $this->call('SearchPlayers', $ctx, $actor, ['Query' => $query]);
        $this->assertOk($r);

        return array_map(static fn ($players) => array_column($players, 'MundaneId'), array_column($r['Groups'], 'Players', 'Label'));
    }

    /** A redirect leaves no page: '' then. */
    private function render(array $viewer, string $call, string $path, array $session = []): string
    {
        $arg = json_encode(['session' => $session, 'call' => $call, 'path' => $path, 'uid' => $viewer['mundane_id'], 'token' => $viewer['token']], JSON_THROW_ON_ERROR);
        $driver = dirname(__DIR__) . '/Support/event_page_driver.php';
        exec(PHP_BINARY . ' ' . escapeshellarg($driver) . ' ' . escapeshellarg($arg) . ' 2>/dev/null', $out, $exit);
        $this->assertSame(0, $exit, 'the page did not render');

        return implode("\n", $out);
    }
}
