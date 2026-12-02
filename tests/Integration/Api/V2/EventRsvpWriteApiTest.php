<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/AttendanceWriteFixture.php';

/**
 * Phase 3 W-12: RSVPs, event attendance and reconciliation. Run `php tools/api-spec/build.php` first (assertBoundary reads
 * the built spec).
 *
 * World: AttendanceWriteFixture (park and kingdom officers, event staff with and without the attendance flag, an event officer,
 * a Legend, a published and a draft event whose occurrences start on the database's today). Occurrences these tests need at
 * other dates are added here and removed with their RSVP and attendance rows. Dates come from `dbDate()`; the sign-in window is
 * proved with start times days away from the 24-hour edge, so neither the PHP zone nor the database's UTC matters.
 */
final class EventRsvpWriteApiTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['rsvps:write', 'events:write', 'attendance:write']];

    private ApiFactsFixture $fx;
    private AttendanceWriteFixture $w;
    private string $today;
    private int $future;       // published event occurrence three days ahead (RSVP open)
    private int $ended;        // published event occurrence three days ago (RSVP closed)
    private int $draftFuture;  // draft event occurrence three days ahead
    private int $creator;      // create authority on the published and the draft event
    /** @var list<string> */
    private array $idemKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->today = $this->dbDate();
        $this->w = new AttendanceWriteFixture($this->fx, $this->pdo, $this->today);
        $ahead = $this->dbDate(3);
        $back = $this->dbDate(-3);
        $this->creator = $this->fx->player(['persona' => "{$this->w->tag} Creator", 'kingdom_id' => $this->w->kingdom, 'park_id' => $this->w->park]);
        foreach ([$this->w->event, $this->w->draft] as $e) {
            $this->fx->insert('authorization', ['mundane_id' => $this->creator, 'event_id' => $e, 'park_id' => 0, 'kingdom_id' => 0, 'unit_id' => 0, 'role' => 'create']);
        }
        $this->future = $this->w->occurrence($this->w->event, "$ahead 10:00:00", "$ahead 18:00:00");
        $this->ended = $this->w->occurrence($this->w->event, "$back 10:00:00", "$back 18:00:00");
        $this->draftFuture = $this->w->occurrence($this->w->draft, "$ahead 10:00:00", "$ahead 18:00:00");
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo, $this->w)) {
            $p = DB_PREFIX;
            $ev = implode(',', [(int) $this->w->event, (int) $this->w->draft]);
            $this->pdo->exec("DELETE FROM {$p}event_rsvp WHERE event_calendardetail_id IN (SELECT event_calendardetail_id FROM {$p}event_calendardetail WHERE event_id IN ($ev))");
            $this->pdo->exec("DELETE FROM {$p}attendance WHERE event_id IN ($ev)");
            $this->pdo->exec("DELETE FROM {$p}event_calendardetail WHERE event_id IN ($ev)");
            foreach ($this->idemKeys as $k) {
                $this->pdo->prepare("DELETE FROM {$p}api_idempotency WHERE idem_key_hash = ?")->execute([hash('sha256', $k)]);
            }
        }
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w, $this->fx);
        }
        parent::tearDown();
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    private function idem(): array
    {
        $k = 'w12-' . bin2hex(random_bytes(8));
        $this->idemKeys[] = $k;
        return ['Idempotency-Key' => $k];
    }

    private function send(string $method, string $path, ?int $actor, ?array $body = null, ?array $key = null, array $headers = []): \Ork\Api\Kernel\Response
    {
        $o = ['key' => $key ?? self::KEY];
        if ($actor !== null) {
            $o['actor'] = $actor;
        }
        if ($body !== null) {
            $o['body'] = $body;
        }
        if ($headers !== []) {
            $o['headers'] = $headers;
        }
        return $this->call($method, $path, $o);
    }

    private function rsvp(int $occ): string
    {
        return "/v2/events/{$this->eventOf($occ)}/occurrences/$occ/rsvps";
    }

    private function eventOf(int $occ): int
    {
        $st = $this->pdo->prepare('SELECT event_id FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = ?');
        $st->execute([$occ]);
        return (int) $st->fetchColumn();
    }

    private function rsvpStatus(int $occ, int $player): ?string
    {
        $st = $this->pdo->prepare('SELECT status FROM ' . DB_PREFIX . 'event_rsvp WHERE event_calendardetail_id = ? AND mundane_id = ?');
        $st->execute([$occ, $player]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    private function seedRsvp(int $occ, int $player, string $status = 'going'): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'event_rsvp (event_calendardetail_id, mundane_id, status, modified) VALUES (?, ?, ?, NOW())')->execute([$occ, $player, $status]);
    }

    private function signInPath(int $occ): string
    {
        return "/v2/events/{$this->eventOf($occ)}/occurrences/$occ/attendance";
    }

    private function signInBody(array $over = []): array
    {
        return $over + ['player_id' => $this->w->attendee, 'class_id' => $this->w->classA, 'credits' => 1];
    }

    /** @return list<array<string,mixed>> */
    private function attendanceOf(int $player, int $occ): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'attendance WHERE mundane_id = ? AND event_calendardetail_id = ?');
        $st->execute([$player, $occ]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- boundary -----------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $w = $this->w;
        $ids = ['event_id' => $w->event, 'occurrence_id' => $this->future];
        $this->assertBoundary('setMyEventOccurrenceRsvp', $ids, ['status' => 'going']);
        $this->assertBoundary('withdrawMyEventOccurrenceRsvp', $ids);
        $this->assertBoundary('removeEventOccurrenceRsvp', $ids + ['player_id' => $w->attendee]);
        $this->assertBoundary('createEventOccurrenceAttendance', $ids, $this->signInBody(), null, $this->idem());
        $this->assertBoundary('createEventOccurrenceAttendanceReconciliation', $ids, null, null, $this->idem());
    }

    // ---- PUT/DELETE rsvps/me ------------------------------------------------------------------------------------

    public function testSetMyRsvpAlwaysActsOnThePrincipalAndSwitchesAnswers(): void
    {
        $w = $this->w;
        $path = $this->rsvp($this->future) . '/me';
        $r = $this->send('PUT', $path, $w->attendee, ['status' => 'going']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame(['occurrence_id' => $this->future, 'status' => 'going', 'going' => 1, 'interested' => 0, 'total' => 1], $d);
        $this->assertMatchesSchema($r, 'EventMyRsvp');
        $this->assertSame('going', $this->rsvpStatus($this->future, $w->attendee));

        // The same answer again keeps it (no toggle-off); another answer replaces it.
        $again = $this->send('PUT', $path, $w->attendee, ['status' => 'going']);
        $this->assertSame(200, $again->status);
        $this->assertSame('going', $this->json($again)['data']['status']);
        $this->assertSame('going', $this->rsvpStatus($this->future, $w->attendee));
        $sw = $this->send('PUT', $path, $w->attendee, ['status' => 'interested']);
        $this->assertSame(['status' => 'interested', 'going' => 0, 'interested' => 1, 'total' => 1], array_intersect_key($this->json($sw)['data'], array_flip(['status', 'going', 'interested', 'total'])));

        // Nobody else's answer is touched, and the body cannot name another player.
        $other = $this->send('PUT', $path, $w->stranger, ['status' => 'going', 'player_id' => $w->attendee]);
        $this->assertSame(422, $other->status);
        $this->assertSame('interested', $this->rsvpStatus($this->future, $w->attendee));
        $this->assertNull($this->rsvpStatus($this->future, $w->stranger));
    }

    public function testSetMyRsvpValidatesTheStatusWithoutCoercion(): void
    {
        $path = $this->rsvp($this->future) . '/me';
        foreach ([['status' => 'maybe'], ['status' => 'GOING'], ['status' => ''], ['status' => null], []] as $body) {
            $r = $this->send('PUT', $path, $this->w->attendee, $body);
            $this->assertSame(422, $r->status, json_encode($body));
        }
        $this->assertNull($this->rsvpStatus($this->future, $this->w->attendee));
    }

    public function testAnEndedOccurrenceCannotBeRsvpedButCanBeWithdrawnFrom(): void
    {
        $w = $this->w;
        $path = $this->rsvp($this->ended) . '/me';
        $this->assertProblem($this->send('PUT', $path, $w->attendee, ['status' => 'going']), 422, 'validation_failed');
        $this->assertNull($this->rsvpStatus($this->ended, $w->attendee));
        $this->seedRsvp($this->ended, $w->attendee);
        $this->assertSame(200, $this->send('DELETE', $path, $w->attendee)->status);
        $this->assertNull($this->rsvpStatus($this->ended, $w->attendee));
    }

    public function testWithdrawIsHarmlessWhenThereIsNoAnswerAndOnlyTouchesTheCaller(): void
    {
        $w = $this->w;
        $this->seedRsvp($this->future, $w->stranger, 'going');
        $this->seedRsvp($this->future, $w->attendee, 'interested');
        $path = $this->rsvp($this->future) . '/me';
        $r = $this->send('DELETE', $path, $w->attendee);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['occurrence_id' => $this->future, 'status' => null, 'going' => 1, 'interested' => 0, 'total' => 1], $this->json($r)['data']);
        $this->assertNull($this->rsvpStatus($this->future, $w->attendee));
        $this->assertSame('going', $this->rsvpStatus($this->future, $w->stranger));
        $this->assertSame(200, $this->send('DELETE', $path, $w->attendee)->status);
    }

    public function testASelfRsvpToAHiddenDraftOrAnotherEventsOccurrenceIs404(): void
    {
        $w = $this->w;
        $draft = "/v2/events/{$w->draft}/occurrences/{$this->draftFuture}/rsvps/me";
        $this->assertProblem($this->send('PUT', $draft, $w->attendee, ['status' => 'going']), 404, 'not_found');
        $this->assertProblem($this->send('DELETE', $draft, $w->attendee), 404, 'not_found');
        $this->assertNull($this->rsvpStatus($this->draftFuture, $w->attendee));
        // Someone who may see the draft can answer it.
        $this->assertSame(200, $this->send('PUT', $draft, $w->eventOfficer, ['status' => 'going'])->status);
        $this->assertSame('going', $this->rsvpStatus($this->draftFuture, $w->eventOfficer));
        // The occurrence must belong to the path event.
        $wrong = "/v2/events/{$w->draft}/occurrences/{$this->future}/rsvps/me";
        $this->assertProblem($this->send('PUT', $wrong, $w->eventOfficer, ['status' => 'going']), 404, 'not_found');
    }

    public function testALegendCannotRsvp(): void
    {
        $r = $this->send('PUT', $this->rsvp($this->future) . '/me', $this->w->legend, ['status' => 'going']);
        $this->assertContains($r->status, [401, 403], (string) $r->body);
        $this->assertNull($this->rsvpStatus($this->future, $this->w->legend));
    }

    public function testAnActingKeyRsvpsAsItsOwner(): void
    {
        $w = $this->w;
        $acting = ['key_type' => 'secret', 'scopes' => ['rsvps:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->attendee];
        $r = $this->send('PUT', $this->rsvp($this->future) . '/me', null, ['status' => 'going'], $acting);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('going', $this->rsvpStatus($this->future, $w->attendee));
        $this->assertSame(200, $this->send('DELETE', $this->rsvp($this->future) . '/me', null, null, $acting)->status);
        $this->assertNull($this->rsvpStatus($this->future, $w->attendee));
    }

    // ---- DELETE rsvps/{player_id} -------------------------------------------------------------------------------

    public function testRemovingAnotherPlayersRsvpNeedsEventAuthorityAndRefusalsChangeNothing(): void
    {
        $w = $this->w;
        $this->seedRsvp($this->future, $w->attendee);
        $path = $this->rsvp($this->future) . '/' . $w->attendee;
        foreach ([$w->stranger, $w->noFlagStaff, $w->farOfficer] as $who) {
            $r = $this->send('DELETE', $path, $who);
            $this->assertContains($r->status, [403, 404], "actor $who: " . $r->body);
            $this->assertSame('going', $this->rsvpStatus($this->future, $w->attendee), "actor $who must not remove it");
        }
        // The player cannot remove their own answer through this route either (they use /me).
        $this->assertContains($this->send('DELETE', $path, $w->attendee)->status, [403, 404]);
        $this->assertSame('going', $this->rsvpStatus($this->future, $w->attendee));
        $this->assertSame(204, $this->send('DELETE', $path, $w->eventOfficer)->status);
        $this->assertNull($this->rsvpStatus($this->future, $w->attendee));
        // A second removal is harmless.
        $this->assertSame(204, $this->send('DELETE', $path, $w->eventOfficer)->status);
    }

    public function testStaffWithOnlyTheAttendanceFlagOfThatOccurrenceMayRemoveAnRsvp(): void
    {
        $w = $this->w;
        $this->seedRsvp($this->future, $w->attendee);
        $path = $this->rsvp($this->future) . '/' . $w->attendee;
        // The flag belongs to $w->occ, not to this occurrence: refused.
        $this->assertProblem($this->send('DELETE', $path, $w->eventStaff), 403, 'forbidden');
        $this->fx->insert('event_staff', ['event_calendardetail_id' => $this->future, 'mundane_id' => $w->eventStaff, 'role_name' => 'S', 'can_manage' => 0, 'can_attendance' => 1, 'can_schedule' => 0, 'can_feast' => 0]);
        $this->assertSame(204, $this->send('DELETE', $path, $w->eventStaff)->status);
        $this->assertNull($this->rsvpStatus($this->future, $w->attendee));
    }

    public function testRemovingAnRsvpOfAHiddenDraftIs404ForAStrangerAndOpenToAttendanceStaff(): void
    {
        $w = $this->w;
        $this->seedRsvp($this->draftFuture, $w->attendee);
        $this->w->fx->insert('event_staff', ['event_calendardetail_id' => $this->draftFuture, 'mundane_id' => $w->eventStaff, 'role_name' => 'S', 'can_manage' => 0, 'can_attendance' => 1, 'can_schedule' => 0, 'can_feast' => 0]);
        $path = "/v2/events/{$w->draft}/occurrences/{$this->draftFuture}/rsvps/{$w->attendee}";
        $this->assertProblem($this->send('DELETE', $path, $w->stranger), 404, 'not_found');
        $this->assertSame('going', $this->rsvpStatus($this->draftFuture, $w->attendee));
        $this->assertSame(204, $this->send('DELETE', $path, $w->eventOfficer)->status);
        $this->assertNull($this->rsvpStatus($this->draftFuture, $w->attendee));
    }

    public function testAnActingKeyRemovesAnRsvpAsItsOwnerAndAStrangerKeyIsRefused(): void
    {
        $w = $this->w;
        $this->seedRsvp($this->future, $w->attendee);
        $path = $this->rsvp($this->future) . '/' . $w->attendee;
        $no = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->stranger];
        $this->assertProblem($this->send('DELETE', $path, null, null, $no), 403, 'forbidden');
        $this->assertSame('going', $this->rsvpStatus($this->future, $w->attendee));
        $yes = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->eventOfficer];
        $this->assertSame(204, $this->send('DELETE', $path, null, null, $yes)->status);
        $this->assertNull($this->rsvpStatus($this->future, $w->attendee));
    }

    // ---- POST attendance ----------------------------------------------------------------------------------------

    public function testRecordASignInAtTheOccurrence(): void
    {
        $w = $this->w;
        $r = $this->send('POST', $this->signInPath($w->occ), $w->eventStaff, $this->signInBody(['online' => true]), null, $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame($w->event, $d['event_id']);
        $this->assertSame($w->occ, $d['occurrence_id']);
        $this->assertSame($this->today, $d['date']);
        $this->assertMatchesSchema($r, 'AttendanceEntry');
        $rows = $this->attendanceOf($w->attendee, $w->occ);
        $this->assertCount(1, $rows);
        $this->assertSame($w->eventStaff, (int) $rows[0]['by_whom_id']);
        $this->assertSame($w->event, (int) $rows[0]['event_id']);
        $this->assertSame($w->kingdom, (int) $rows[0]['kingdom_id']);
        $this->assertSame(1, (int) $rows[0]['online']);
        $this->assertStringContainsString("/players/{$w->attendee}/attendance", $this->header($r, 'Location'));
    }

    public function testTheSignInIsCreditedToTheOccurrencesPark(): void
    {
        $w = $this->w;
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event_calendardetail SET at_park_id = ? WHERE event_calendardetail_id = ?')->execute([$w->park, $w->occ]);
        $this->assertSame(201, $this->send('POST', $this->signInPath($w->occ), $this->creator, $this->signInBody(), null, $this->idem())->status);
        $this->assertSame($w->park, (int) $this->attendanceOf($w->attendee, $w->occ)[0]['park_id']);
    }

    public function testSignInsAreNotOpenMoreThan24HoursBeforeTheStart(): void
    {
        $w = $this->w;
        $r = $this->send('POST', $this->signInPath($this->future), $this->creator, $this->signInBody(), null, $this->idem());
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('sign_in_not_open', $this->json($r)['errors'][0]['code'] ?? null, (string) $r->body);
        $this->assertSame([], $this->attendanceOf($w->attendee, $this->future));
        // An occurrence that started three days ago is open.
        $this->assertSame(201, $this->send('POST', $this->signInPath($this->ended), $this->creator, $this->signInBody(), null, $this->idem())->status);
        // So is one starting within the 24 hours.
        $soon = $w->occurrence($w->event, date('Y-m-d H:i:s', time() + 20 * 3600), date('Y-m-d H:i:s', time() + 28 * 3600));
        $this->assertSame(201, $this->send('POST', $this->signInPath($soon), $this->creator, $this->signInBody(), null, $this->idem())->status);
        $far = $w->occurrence($w->event, date('Y-m-d H:i:s', time() + 26 * 3600), date('Y-m-d H:i:s', time() + 34 * 3600));
        $this->assertProblem($this->send('POST', $this->signInPath($far), $this->creator, $this->signInBody(), null, $this->idem()), 422, 'validation_failed');
    }

    /** CL-P3B: the exact edges of the 24-hour window, on the database clock (the instant), written as the PHP wall clock reads it. */
    public function testTheSignInWindowEdgesOnTheDatabaseClock(): void
    {
        $w = $this->w;
        $dbNow = (int) $this->pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
        $at = fn (int $ts): string => date('Y-m-d H:i:s', $ts);
        $justShut = $w->occurrence($w->event, $at($dbNow + 86400 + 60), $at($dbNow + 86400 + 8 * 3600));
        $r = $this->send('POST', $this->signInPath($justShut), $this->creator, $this->signInBody(), null, $this->idem());
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('sign_in_not_open', $this->json($r)['errors'][0]['code'] ?? null, '24h + 1 min before the start: ' . $r->body);
        $this->assertSame([], $this->attendanceOf($w->attendee, $justShut));
        $justOpen = $w->occurrence($w->event, $at($dbNow + 86400 - 60), $at($dbNow + 86400 + 8 * 3600));
        $ok = $this->send('POST', $this->signInPath($justOpen), $this->creator, $this->signInBody(), null, $this->idem());
        $this->assertSame(201, $ok->status, '24h - 1 min before the start: ' . $ok->body);
        $this->assertCount(1, $this->attendanceOf($w->attendee, $justOpen));
    }

    /**
     * CL-P3B: the domain answers InvalidParameter for a duplicate (the row's unique key) and for other failures alike. Only the
     * duplicate, proven by re-reading the row, is 409 (flat 3); any other refusal of pre-validated input is a 500 (flat 1).
     */
    public function testOnlyTheDuplicateSignInIsAConflict(): void
    {
        $w = $this->w;
        $refusing = new class () extends ApiDataEvents {
            protected function domain_add_attendance(array $request): array
            {
                return InvalidParameter('refused for a reason that is not a duplicate');
            }
        };
        $token = $this->sessions->seedSession($this->creator);
        $call = fn (): array => $refusing->add_occurrence_attendance($token, $w->event, $w->occ, $w->attendee, $w->classA, 1.0, false);
        $this->assertSame(1, (int) $call()['Status'], 'no such row: not a conflict');
        $this->assertSame(201, $this->send('POST', $this->signInPath($w->occ), $this->creator, $this->signInBody(), null, $this->idem())->status);
        $this->assertSame(3, (int) $call()['Status'], 'the identical row exists: a conflict');
        $other = $refusing->add_occurrence_attendance($token, $w->event, $w->occ, $w->attendee, $w->classB, 1.0, false);
        $this->assertSame(1, (int) $other['Status'], 'a sign-in with another class is not that row');
    }

    public function testSignInAuthorityTenantsAndDrafts(): void
    {
        $w = $this->w;
        foreach ([$w->stranger, $w->noFlagStaff, $w->farOfficer] as $who) {
            $this->assertProblem($this->send('POST', $this->signInPath($w->occ), $who, $this->signInBody(), null, $this->idem()), 403, 'forbidden');
        }
        $this->assertSame([], $this->attendanceOf($w->attendee, $w->occ));
        $draft = "/v2/events/{$w->draft}/occurrences/{$w->draftOcc}/attendance";
        $this->assertProblem($this->send('POST', $draft, $w->stranger, $this->signInBody(), null, $this->idem()), 404, 'not_found');
        $this->assertSame(201, $this->send('POST', $draft, $this->creator, $this->signInBody(), null, $this->idem())->status);
        // An occurrence of another event is 404, never a write.
        $wrong = "/v2/events/{$w->draft}/occurrences/{$w->occ}/attendance";
        $this->assertProblem($this->send('POST', $wrong, $this->creator, $this->signInBody(['player_id' => $w->inactive]), null, $this->idem()), 404, 'not_found');
        $this->assertSame([], $this->attendanceOf($w->inactive, $w->occ));
    }

    public function testSignInValidationReactivationAndDuplicates(): void
    {
        $w = $this->w;
        $path = $this->signInPath($w->occ);
        $bad = fn (array $over, string $field) => $this->assertContains($field, array_column($this->json($this->send('POST', $path, $this->creator, $this->signInBody($over), null, $this->idem()))['errors'] ?? [], 'field'));
        $bad(['player_id' => $w->legend], 'body.player_id');
        $bad(['player_id' => 2147000000], 'body.player_id');
        $bad(['class_id' => $w->classRetired], 'body.class_id');
        $bad(['credits' => 0], 'body.credits');
        $this->assertSame(422, $this->send('POST', $path, $this->creator, $this->signInBody(['date' => $this->today]), null, $this->idem())->status);
        $this->assertSame(422, $this->send('POST', $path, $this->creator, $this->signInBody(['occurrence_id' => 1]), null, $this->idem())->status);
        $this->assertSame([], $this->attendanceOf($w->legend, $w->occ));

        // An inactive player is reactivated by the sign-in (ReactivateInactive), as on the website.
        $this->assertSame(201, $this->send('POST', $path, $this->creator, $this->signInBody(['player_id' => $w->inactive]), null, $this->idem())->status);
        $this->assertSame(1, (int) $this->pdo->query('SELECT active FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $w->inactive)->fetchColumn());

        $this->assertSame(201, $this->send('POST', $path, $this->creator, $this->signInBody(), null, $this->idem())->status);
        $this->assertProblem($this->send('POST', $path, $this->creator, $this->signInBody(), null, $this->idem()), 409, 'conflict');
        $this->assertCount(1, $this->attendanceOf($w->attendee, $w->occ));
    }

    public function testSignInReplaysOnTheSameIdempotencyKey(): void
    {
        $w = $this->w;
        $h = $this->idem();
        $first = $this->send('POST', $this->signInPath($w->occ), $this->creator, $this->signInBody(), null, $h);
        $this->assertSame(201, $first->status, (string) $first->body);
        $replay = $this->send('POST', $this->signInPath($w->occ), $this->creator, $this->signInBody(), null, $h);
        $this->assertSame(201, $replay->status);
        $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
        $this->assertSame($this->json($first)['data']['attendance_id'], $this->json($replay)['data']['attendance_id']);
        $this->assertCount(1, $this->attendanceOf($w->attendee, $w->occ));
        $this->assertProblem($this->send('POST', $this->signInPath($w->occ), $this->creator, $this->signInBody(['credits' => 2]), null, $h), 422, 'idempotency_key_reuse');
    }

    public function testAnActingKeySignsInAsItsOwnerAndAStrangerKeyIsRefused(): void
    {
        $w = $this->w;
        $no = ['key_type' => 'secret', 'scopes' => ['attendance:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->stranger];
        $this->assertProblem($this->send('POST', $this->signInPath($w->occ), null, $this->signInBody(), $no, $this->idem()), 403, 'forbidden');
        $this->assertSame([], $this->attendanceOf($w->attendee, $w->occ));
        $yes = ['key_type' => 'secret', 'scopes' => ['attendance:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->eventStaff];
        $this->assertSame(201, $this->send('POST', $this->signInPath($w->occ), null, $this->signInBody(), $yes, $this->idem())->status);
        $this->assertSame($w->eventStaff, (int) $this->attendanceOf($w->attendee, $w->occ)[0]['by_whom_id']);
    }

    // ---- POST attendance/reconciliations ------------------------------------------------------------------------

    private function reconcilePath(int $event, int $occ): string
    {
        return "/v2/events/$event/occurrences/$occ/attendance/reconciliations";
    }

    private function seedPast(int $occ, int $days = -5): int
    {
        $w = $this->w;
        return $w->attend($w->attendee, $this->dbDate($days), ['event_id' => $w->event, 'event_calendardetail_id' => $occ, 'park_id' => 0]);
    }

    public function testReconciliationMovesPastSignInsToANewNonCurrentOccurrence(): void
    {
        $w = $this->w;
        $past = $this->seedPast($w->occ, -5);
        $keep = $w->attend($w->inactive, $this->dbDate(1), ['event_id' => $w->event, 'event_calendardetail_id' => $w->occ, 'park_id' => 0]);
        $r = $this->send('POST', $this->reconcilePath($w->event, $w->occ), $w->parkOfficer, null, null, $this->idem());
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame($w->occ, $d['occurrence_id']);
        $new = $d['new_occurrence_id'];
        $this->assertGreaterThan($w->occ, $new);
        $this->assertMatchesSchema($r, 'EventAttendanceReconciliation');
        $this->assertSame($new, $this->occurrenceOfRow($past));
        $this->assertSame($w->occ, $this->occurrenceOfRow($keep), 'a sign-in dated today or later stays');
        $row = $this->pdo->query('SELECT event_id, current FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = ' . $new)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame([$w->event, 0], [(int) $row['event_id'], (int) $row['current']]);
    }

    private function occurrenceOfRow(int $attendanceId): int
    {
        return (int) $this->pdo->query('SELECT event_calendardetail_id FROM ' . DB_PREFIX . 'attendance WHERE attendance_id = ' . $attendanceId)->fetchColumn();
    }

    public function testReconciliationReplaysAndNeedsSomethingToMove(): void
    {
        $w = $this->w;
        $this->assertProblem($this->send('POST', $this->reconcilePath($w->event, $w->occ), $w->parkOfficer, null, null, $this->idem()), 422, 'validation_failed');
        $this->seedPast($w->occ);
        $h = $this->idem();
        $count = fn (): int => (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ' . (int) $w->event)->fetchColumn();
        $before = $count();
        $first = $this->send('POST', $this->reconcilePath($w->event, $w->occ), $w->parkOfficer, null, null, $h);
        $this->assertSame(200, $first->status, (string) $first->body);
        $replay = $this->send('POST', $this->reconcilePath($w->event, $w->occ), $w->parkOfficer, null, null, $h);
        $this->assertSame(200, $replay->status);
        $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
        $this->assertSame($this->json($first)['data'], $this->json($replay)['data']);
        $this->assertSame($before + 1, $count(), 'the replay created no second occurrence');
        // A fresh key finds nothing left to move.
        $this->assertProblem($this->send('POST', $this->reconcilePath($w->event, $w->occ), $w->parkOfficer, null, null, $this->idem()), 422, 'validation_failed');
    }

    public function testReconciliationIsRefusedAcrossTenantsAndNeedsCreateAuthority(): void
    {
        $w = $this->w;
        $row = $this->seedPast($w->occ);
        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ' . (int) $w->event)->fetchColumn();
        foreach ([$w->stranger, $w->farOfficer, $w->eventStaff] as $who) {
            $this->assertProblem($this->send('POST', $this->reconcilePath($w->event, $w->occ), $who, null, null, $this->idem()), 403, 'forbidden');
        }
        $this->assertSame($w->occ, $this->occurrenceOfRow($row));
        $this->assertSame($before, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ' . (int) $w->event)->fetchColumn());
        // The occurrence must belong to the path event.
        $this->assertProblem($this->send('POST', $this->reconcilePath($w->draft, $w->occ), $w->parkOfficer, null, null, $this->idem()), 404, 'not_found');
        // A draft the caller may not see is 404.
        $this->assertProblem($this->send('POST', $this->reconcilePath($w->draft, $w->draftOcc), $w->stranger, null, null, $this->idem()), 404, 'not_found');
    }

    public function testAnActingKeyReconcilesAsItsOwner(): void
    {
        $w = $this->w;
        $row = $this->seedPast($w->occ);
        $no = ['key_type' => 'secret', 'scopes' => ['attendance:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->stranger];
        $this->assertProblem($this->send('POST', $this->reconcilePath($w->event, $w->occ), null, null, $no, $this->idem()), 403, 'forbidden');
        $this->assertSame($w->occ, $this->occurrenceOfRow($row));
        $yes = ['key_type' => 'secret', 'scopes' => ['attendance:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->parkOfficer];
        $r = $this->send('POST', $this->reconcilePath($w->event, $w->occ), null, null, $yes, $this->idem());
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->json($r)['data']['new_occurrence_id'], $this->occurrenceOfRow($row));
    }
}
