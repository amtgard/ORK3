<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/AttendanceWriteFixture.php';

/**
 * W-05 (attendance writes). Run `php tools/api-spec/build.php` first: assertBoundary reads the built spec.
 *
 * World: AttendanceWriteFixture (park with a park officer, a kingdom officer, event staff, an admin, a Legend, an inactive
 * player and a published and a draft event with an occurrence today). Dates come from the DATABASE clock (dbDate), because
 * the code under test compares with CURDATE() while PHP runs in another zone. Counts are scoped to the fixture's own ids.
 */
final class AttendanceWriteApiTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['attendance:write']];

    private ApiFactsFixture $fx;
    private AttendanceWriteFixture $w;
    private string $today;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->today = $this->dbDate();
        $this->w = new AttendanceWriteFixture($this->fx, $this->pdo, $this->today);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w, $this->fx);
        }
        parent::tearDown();
    }

    /** A POST /attendance body for the park, overridable. */
    private function parkBody(array $over = []): array
    {
        return $over + ['park_id' => $this->w->park, 'player_id' => $this->w->attendee, 'class_id' => $this->w->classA, 'credits' => 1, 'date' => $this->today];
    }

    private function post(array $body, ?int $actor, array $opts = []): \Ork\Api\Kernel\Response
    {
        $idem = $opts['idem'] ?? ('w05-' . bin2hex(random_bytes(8)) . '-' . ++$this->n);
        return $this->call('POST', '/v2/attendance', ['key' => $opts['key'] ?? self::KEY, 'body' => $body, 'headers' => ['Idempotency-Key' => $idem]] + ($actor !== null ? ['actor' => $actor] : []));
    }

    /** @return list<array<string,mixed>> the attendance rows of one player in the fixture's park, kingdom or events */
    private function rowsOf(int $player): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'attendance WHERE mundane_id = ? ORDER BY attendance_id');
        $st->execute([$player]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private function audits(string $method, int $player): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'danger_audit WHERE method_call = ? AND entity = ? AND entity_id = ? ORDER BY danger_audit_id');
        $st->execute([$method, 'Player', $player]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- generic boundary ---------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $row = $this->w->attend($this->w->attendee, $this->today);
        $this->assertBoundary('createAttendance', [], $this->parkBody(), null, ['Idempotency-Key' => 'w05-boundary-' . bin2hex(random_bytes(6))]);
        $this->assertBoundary('updateAttendance', ['attendance_id' => $row], ['class_id' => $this->w->classB]);
        $this->assertBoundary('deleteAttendance', ['attendance_id' => $row]);
        $this->assertBoundary('updateMyAttendance', ['attendance_id' => $row], ['class_id' => $this->w->classB]);
    }

    // ---- POST /attendance ---------------------------------------------------------------------------------------------

    public function testParkOfficerRecordsAParkSignIn(): void
    {
        $w = $this->w;
        $r = $this->post($this->parkBody(['note' => 'late arrival', 'persona' => 'Sir Test']), $w->parkOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AttendanceEntry');
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/players/{$w->attendee}/attendance", $this->header($r, 'Location'));
        $this->assertSame($w->attendee, $d['player_id']);
        $this->assertSame($w->classA, $d['class_id']);
        $this->assertSame($w->park, $d['park_id']);
        $this->assertSame($w->kingdom, $d['kingdom_id']);
        $this->assertSame($this->today, $d['date']);
        $this->assertSame(1.0, (float) $d['credits']);
        $this->assertFalse($d['online']);
        $this->assertNull($d['event_id']);
        // The creator is a park officer over the attendee's home park: the officer tier (note, entered by) is presented.
        $this->assertSame('late arrival', $d['note']);
        $this->assertSame($w->parkOfficer, $d['entered_by_id']);
        $rows = $this->rowsOf($w->attendee);
        $this->assertCount(1, $rows);
        $this->assertSame((string) $w->parkOfficer, (string) $rows[0]['by_whom_id']);
        $this->assertSame('manual', $rows[0]['entry_method']);
        $this->assertSame('Sir Test', $rows[0]['persona']);
        $this->assertDoesNotMatchRegularExpression('/select\s|ork_attendance|from\s+ork_/i', (string) $r->body);
    }

    public function testKingdomOfficerRecordsAKingdomSignInAndOnlineIsHonoured(): void
    {
        $w = $this->w;
        $r = $this->post($this->parkBody(['park_id' => null, 'kingdom_id' => $w->kingdom, 'online' => true]), $w->kingdomOfficer);
        $this->assertSame(422, $r->status, 'null is not an integer');
        $body = $this->parkBody(['kingdom_id' => $w->kingdom, 'online' => true]);
        unset($body['park_id']);
        $r = $this->post($body, $w->kingdomOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertNull($d['park_id']);
        $this->assertSame($w->kingdom, $d['kingdom_id']);
        $this->assertTrue($d['online']);
    }

    public function testAKingdomOfficerMayAlsoRecordAtAParkOfTheirKingdom(): void
    {
        $r = $this->post($this->parkBody(), $this->w->kingdomOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
    }

    public function testEventStaffWithTheAttendanceFlagRecordAtTheOccurrenceOnTheOccurrencesDate(): void
    {
        $w = $this->w;
        $body = ['occurrence_id' => $w->occ, 'player_id' => $w->attendee, 'class_id' => $w->classA, 'credits' => 1];
        $r = $this->post($body, $w->eventStaff);
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame($w->event, $d['event_id']);
        $this->assertSame($w->occ, $d['occurrence_id']);
        $this->assertSame($this->today, $d['date']);
        // A staff member is no officer over the attendee: public tier only.
        $this->assertArrayNotHasKey('note', $d);
        // The same date sent explicitly is fine; a different one is refused (the occurrence's own date is used).
        $other = $this->post($body + ['date' => $this->dbDate(-1)], $w->eventStaff);
        $this->assertSame(422, $other->status);
        $this->assertContains('body.date', array_column($this->json($other)['errors'], 'field'));
        $this->assertCount(1, $this->rowsOf($w->attendee));
    }

    public function testAnEventSignInMayBeDatedOnAnyDayTheEventHasRun(): void
    {
        $w = $this->w;
        $occ = $w->occurrence($w->event, $this->dbDate(-2) . ' 09:00:00', $this->dbDate(1) . ' 17:00:00');
        $body = ['occurrence_id' => $occ, 'player_id' => $w->attendee, 'class_id' => $w->classA, 'credits' => 1];
        foreach ([[], ['date' => $this->dbDate(-2)], ['date' => $this->dbDate(-1)]] as $over) {
            $r = $this->post($body + $over, $w->eventOfficer);
            $this->assertSame(201, $r->status, (string) $r->body);
            $this->assertSame($over['date'] ?? $this->today, $this->json($r)['data']['date']);
        }
        foreach ([$this->dbDate(-3), $this->dbDate(1), $this->dbDate(2)] as $bad) {
            $r = $this->post($body + ['date' => $bad], $w->eventOfficer);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame(['body.date'], array_column($this->json($r)['errors'], 'field'), $bad);
        }
        $this->assertProblem($this->post($body, $w->eventOfficer), 409, 'conflict');
        $this->assertCount(3, $this->rowsOf($w->attendee));
    }

    public function testAnImpossibleDateIsInvalidNotAConflict(): void
    {
        foreach (['1982-12-31', '0000-00-00'] as $date) {
            $r = $this->post($this->parkBody(['date' => $date]), $this->w->parkOfficer);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame(['body.date'], array_column($this->json($r)['errors'], 'field'), $date);
        }
        $this->assertSame([], $this->rowsOf($this->w->attendee));
    }

    public function testEventOfficerRecordsAtADraftOccurrenceAndAStrangerGetsA404(): void
    {
        $w = $this->w;
        $body = ['occurrence_id' => $w->draftOcc, 'player_id' => $w->attendee, 'class_id' => $w->classA, 'credits' => 1];
        $this->assertSame(201, $this->post($body, $w->eventOfficer)->status);
        $staff = $this->post(['class_id' => $w->classB] + $body, $w->eventStaff);
        $this->assertSame(201, $staff->status, 'attendance staff of a draft keep their write (P3-04): ' . $staff->body);
        // P3-04: a refused caller of a draft they may not see gets 404 (not a 403 that shows the draft exists); a published event stays 403.
        $this->assertProblem($this->post($body, $w->stranger), 404, 'not_found');
        $pub = ['occurrence_id' => $w->occ] + $body;
        $this->assertProblem($this->post($pub, $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->post($pub, $w->noFlagStaff), 403, 'forbidden');
        $this->assertCount(2, $this->rowsOf($w->attendee));
        // The identical sign-in again (same class, note and persona) is the row's unique key: 409, nothing added.
        $this->assertProblem($this->post($body, $w->eventOfficer), 409, 'conflict');
        $this->assertCount(2, $this->rowsOf($w->attendee));
    }

    public function testRefusedCallersWriteNothing(): void
    {
        $w = $this->w;
        $this->assertProblem($this->post($this->parkBody(), $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->post($this->parkBody(), $w->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->post($this->parkBody(['park_id' => null, 'kingdom_id' => $w->kingdom] + []), $w->farOfficer), 422, 'validation_failed');
        $kingdomBody = $this->parkBody(['kingdom_id' => $w->kingdom]);
        unset($kingdomBody['park_id']);
        $this->assertProblem($this->post($kingdomBody, $w->parkOfficer), 403, 'forbidden');
        $this->assertProblem($this->post($this->parkBody(['park_id' => 2147000000]), $w->parkOfficer), 404, 'not_found');
        $this->assertSame([], $this->rowsOf($w->attendee));
    }

    public function testExactlyOneScopeIsEnforcedAfterThePolicy(): void
    {
        $w = $this->w;
        // park_id wins the policy (the park officer is allowed); the second scope is then refused by the handler.
        $r = $this->post($this->parkBody(['kingdom_id' => $w->kingdom]), $w->parkOfficer);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.kingdom_id', array_column($this->json($r)['errors'], 'field'));
        $r = $this->post($this->parkBody(['occurrence_id' => $w->occ]), $w->eventStaff);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.park_id', array_column($this->json($r)['errors'], 'field'));
        // No scope at all: the policy has nothing to authorise (404, documented).
        $none = $this->parkBody();
        unset($none['park_id']);
        $this->assertProblem($this->post($none, $w->parkOfficer), 404, 'not_found');
        $this->assertSame([], $this->rowsOf($w->attendee));
    }

    public function testValidationOfTheBody(): void
    {
        $w = $this->w;
        $field = function (array $body, string $f, string $code = 'validation_failed') use ($w): void {
            $r = $this->post($body, $w->parkOfficer);
            $this->assertProblem($r, 422, $code);
            $this->assertContains($f, array_column($this->json($r)['errors'], 'field'), (string) $r->body);
        };
        $field($this->parkBody(['class_id' => $w->classRetired]), 'body.class_id');
        $field($this->parkBody(['class_id' => 2147000000]), 'body.class_id');
        $field($this->parkBody(['credits' => 0]), 'body.credits');
        $field($this->parkBody(['credits' => 100]), 'body.credits');
        $field($this->parkBody(['credits' => 1.234]), 'body.credits');
        $field($this->parkBody(['date' => $this->dbDate(1)]), 'body.date');
        $field($this->parkBody(['date' => 'yesterday']), 'body.date');
        $field($this->parkBody(['note' => str_repeat('n', 21)]), 'body.note');
        $field($this->parkBody(['persona' => str_repeat('p', 201)]), 'body.persona');
        $field($this->parkBody(['player_id' => 2147000000]), 'body.player_id');
        $field($this->parkBody(['player_id' => $w->legend]), 'body.player_id');
        $noDate = $this->parkBody();
        unset($noDate['date']);
        $field($noDate, 'body.date');
        $field($this->parkBody(['mundane_id' => 5]), 'body.mundane_id');
        $field($this->parkBody(['by_whom_id' => 5]), 'body.by_whom_id');
        $this->assertSame([], $this->rowsOf($w->attendee));
        $this->assertSame([], $this->rowsOf($w->legend));
        // Boundaries that are fine: today, 99.99 credits, a two-decimal value, a 20-character note.
        $ok = $this->post($this->parkBody(['credits' => 99.99, 'note' => str_repeat('n', 20)]), $w->parkOfficer);
        $this->assertSame(201, $ok->status, (string) $ok->body);
        $this->assertSame(99.99, (float) $this->json($ok)['data']['credits']);
    }

    public function testAFutureOccurrenceIsRefusedAndTheDatabaseClockDecidesToday(): void
    {
        $w = $this->w;
        $future = $w->occurrence($w->event, $this->dbDate(3) . ' 10:00:00', $this->dbDate(3) . ' 18:00:00');
        $r = $this->post(['occurrence_id' => $future, 'player_id' => $w->attendee, 'class_id' => $w->classA, 'credits' => 1], $w->eventOfficer);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.occurrence_id', array_column($this->json($r)['errors'], 'field'));
        // dbDate(0) is accepted even when PHP's own date differs (evening in America/Chicago, the database in UTC).
        $this->assertSame(201, $this->post($this->parkBody(['date' => $this->dbDate(0)]), $w->parkOfficer)->status);
    }

    public function testASignInReactivatesAnInactivePlayer(): void
    {
        $w = $this->w;
        $r = $this->post($this->parkBody(['player_id' => $w->inactive]), $w->parkOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame('1', (string) $this->pdo->query('SELECT active FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $w->inactive)->fetchColumn());
    }

    public function testIdempotencyIsRequiredAndAReplayCreatesOneRow(): void
    {
        $w = $this->w;
        $opts = ['key' => self::KEY, 'actor' => $w->parkOfficer, 'body' => $this->parkBody()];
        $this->assertProblem($this->call('POST', '/v2/attendance', $opts), 400, 'idempotency_key_required');
        $idem = 'w05-replay-' . bin2hex(random_bytes(8));
        try {
            $first = $this->call('POST', '/v2/attendance', $opts + ['headers' => ['Idempotency-Key' => $idem]]);
            $second = $this->call('POST', '/v2/attendance', $opts + ['headers' => ['Idempotency-Key' => $idem]]);
            $this->assertSame(201, $first->status, (string) $first->body);
            $this->assertSame(201, $second->status);
            $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
            $this->assertSame($this->json($first)['data']['attendance_id'], $this->json($second)['data']['attendance_id']);
            $this->assertCount(1, $this->rowsOf($w->attendee));
            // The same key with another body is refused.
            $other = $this->call('POST', '/v2/attendance', ['body' => $this->parkBody(['credits' => 2])] + $opts + ['headers' => ['Idempotency-Key' => $idem]]);
            $this->assertProblem($other, 422, 'idempotency_key_reuse');
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $idem)]);
        }
    }

    // ---- PATCH /attendance/{id} ---------------------------------------------------------------------------------------

    private function patch(int $id, array $body, ?int $actor, array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        return $this->call('PATCH', "/v2/attendance/$id", ['key' => $key, 'body' => $body] + ($actor !== null ? ['actor' => $actor] : []));
    }

    public function testPatchMergesOnlyTheSentKeys(): void
    {
        $w = $this->w;
        $id = $w->attend($w->attendee, $this->dbDate(-2), ['credits' => 1.5, 'persona' => 'Kept Persona', 'note' => 'kept note', 'online' => 1]);
        $r = $this->patch($id, ['class_id' => $w->classB], $w->parkOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AttendanceEntry');
        $d = $this->json($r)['data'];
        $this->assertSame($w->classB, $d['class_id']);
        $this->assertSame(1.5, (float) $d['credits']);
        $this->assertSame($this->dbDate(-2), $d['date']);
        $this->assertSame('kept note', $d['note']);
        $this->assertTrue($d['online']);
        $this->assertSame($w->attendee, $d['player_id']);
        $row = $this->rowsOf($w->attendee)[0];
        $this->assertSame('Kept Persona', $row['persona']);
        $this->assertSame((string) $w->parkOfficer, (string) $row['by_whom_id']);
        $r2 = $this->patch($id, ['credits' => 3, 'date' => $this->dbDate(-1)], $w->parkOfficer);
        $this->assertSame(200, $r2->status, (string) $r2->body);
        $d2 = $this->json($r2)['data'];
        $this->assertSame($w->classB, $d2['class_id']);
        $this->assertSame(3.0, (float) $d2['credits']);
        $this->assertSame($this->dbDate(-1), $d2['date']);
        $this->assertCount(2, $this->audits('Attendance::SetAttendance', $w->attendee));
        $this->assertSame((string) $w->parkOfficer, (string) $this->audits('Attendance::SetAttendance', $w->attendee)[0]['by_whom_id']);
    }

    public function testPatchValidation(): void
    {
        $w = $this->w;
        $id = $w->attend($w->attendee, $this->today);
        foreach ([
            [['player_id' => $w->stranger], 'body.player_id'],
            [['class_id' => $w->classRetired], 'body.class_id'],
            [['credits' => 0], 'body.credits'],
            [['credits' => 100], 'body.credits'],
            [['credits' => 0.123], 'body.credits'],
            [['date' => $this->dbDate(1)], 'body.date'],
            [[], 'body'],
        ] as [$body, $field]) {
            $r = $this->patch($id, $body, $w->parkOfficer);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains($field, array_column($this->json($r)['errors'], 'field'), json_encode($body));
        }
        $row = $this->rowsOf($w->attendee)[0];
        $this->assertSame((string) $w->classA, (string) $row['class_id']);
        $this->assertSame([], $this->audits('Attendance::SetAttendance', $w->attendee));
    }

    public function testRowRoutesAnswer404ToARefusedCallerAndChangeNothing(): void
    {
        $w = $this->w;
        $id = $w->attend($w->attendee, $this->today);
        $evt = $w->attend($w->attendee, $this->today, ['event_id' => $w->event, 'event_calendardetail_id' => $w->occ, 'park_id' => $w->park]);
        $draft = $w->attend($w->attendee, $this->today, ['event_id' => $w->draft, 'event_calendardetail_id' => $w->draftOcc, 'park_id' => $w->park]);
        foreach ([$w->stranger, $w->farOfficer, $w->noFlagStaff] as $caller) {
            $this->assertProblem($this->patch($id, ['credits' => 2], $caller), 404, 'not_found');
            $this->assertProblem($this->call('DELETE', "/v2/attendance/$id", ['key' => self::KEY, 'actor' => $caller]), 404, 'not_found');
        }
        // Event staff are not park officers: a park row is not theirs.
        $this->assertProblem($this->patch($id, ['credits' => 2], $w->eventStaff), 404, 'not_found');
        // A stranger on an event row, published or draft: 404 as well (the row is a parentless fact).
        $this->assertProblem($this->patch($evt, ['credits' => 2], $w->stranger), 404, 'not_found');
        $this->assertProblem($this->patch($draft, ['credits' => 2], $w->stranger), 404, 'not_found');
        $this->assertProblem($this->patch(2147000000, ['credits' => 2], $w->parkOfficer), 404, 'not_found');
        foreach ($this->rowsOf($w->attendee) as $row) {
            $this->assertSame('1.00', number_format((float) $row['credits'], 2, '.', ''));
        }
        $this->assertCount(3, $this->rowsOf($w->attendee));
        // Staff with the flag change the event rows they are staff of.
        $this->assertSame(200, $this->patch($evt, ['credits' => 2], $w->eventStaff)->status);
        $this->assertSame(200, $this->patch($draft, ['credits' => 2], $w->eventStaff)->status);
        $this->assertSame(204, $this->call('DELETE', "/v2/attendance/$evt", ['key' => self::KEY, 'actor' => $w->eventOfficer])->status);
    }

    public function testALegendsRowIsCorrectedByAKingdomOfficerNotAParkOfficer(): void
    {
        $w = $this->w;
        $id = $w->attend($w->legend, $this->today);
        $this->assertProblem($this->patch($id, ['credits' => 2], $w->parkOfficer), 403, 'forbidden');
        $this->assertProblem($this->call('DELETE', "/v2/attendance/$id", ['key' => self::KEY, 'actor' => $w->parkOfficer]), 403, 'forbidden');
        $this->assertSame(200, $this->patch($id, ['credits' => 2], $w->kingdomOfficer)->status);
    }

    public function testAPatchThatWouldDuplicateAnotherRowIs409(): void
    {
        $w = $this->w;
        $a = $w->attend($w->attendee, $this->today, ['class_id' => $w->classA]);
        $b = $w->attend($w->attendee, $this->today, ['class_id' => $w->classB]);
        $this->assertProblem($this->patch($b, ['class_id' => $w->classA], $w->parkOfficer), 409, 'conflict');
        $classes = array_map('intval', array_column($this->rowsOf($w->attendee), 'class_id'));
        $this->assertSame([$w->classA, $w->classB], $classes);
        $this->assertNotSame($a, $b);
    }

    // ---- DELETE /attendance/{id} --------------------------------------------------------------------------------------

    public function testDeleteRemovesTheRowAndAuditsIt(): void
    {
        $w = $this->w;
        $id = $w->attend($w->attendee, $this->today);
        $r = $this->call('DELETE', "/v2/attendance/$id", ['key' => self::KEY, 'actor' => $w->parkOfficer]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame('', (string) $r->body);
        $this->assertSame([], $this->rowsOf($w->attendee));
        $audit = $this->audits('Attendance::RemoveAttendance', $w->attendee);
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->parkOfficer, (string) $audit[0]['by_whom_id']);
        // Gone: a second removal is a 404.
        $this->assertProblem($this->call('DELETE', "/v2/attendance/$id", ['key' => self::KEY, 'actor' => $w->parkOfficer]), 404, 'not_found');
    }

    // ---- PATCH /me/attendance/{id} ------------------------------------------------------------------------------------

    public function testAPlayerChangesTheClassOnTheirOwnRowOnly(): void
    {
        $w = $this->w;
        $mine = $w->attend($w->attendee, $this->today);
        $theirs = $w->attend($w->stranger, $this->today);
        $r = $this->call('PATCH', "/v2/me/attendance/$mine", ['key' => self::KEY, 'actor' => $w->attendee, 'body' => ['class_id' => $w->classB]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AttendanceEntry');
        $d = $this->json($r)['data'];
        $this->assertSame($w->classB, $d['class_id']);
        $this->assertSame(1.0, (float) $d['credits']);
        $this->assertSame($this->today, $d['date']);
        $this->assertCount(1, $this->audits('Attendance::UpdateSelfSigninClass', $w->attendee));
        // Someone else's row, and an unknown row: 404 from the policy's fact reference; nothing changes.
        $other = $this->call('PATCH', "/v2/me/attendance/$theirs", ['key' => self::KEY, 'actor' => $w->attendee, 'body' => ['class_id' => $w->classB]]);
        $this->assertProblem($other, 404, 'not_found');
        $this->assertProblem($this->call('PATCH', '/v2/me/attendance/2147000000', ['key' => self::KEY, 'actor' => $w->attendee, 'body' => ['class_id' => $w->classB]]), 404, 'not_found');
        $this->assertSame((string) $w->classA, (string) $this->rowsOf($w->stranger)[0]['class_id']);
        // A retired class, and extra properties (credits are not the player's to change).
        $bad = $this->call('PATCH', "/v2/me/attendance/$mine", ['key' => self::KEY, 'actor' => $w->attendee, 'body' => ['class_id' => $w->classRetired]]);
        $this->assertProblem($bad, 422, 'validation_failed');
        $more = $this->call('PATCH', "/v2/me/attendance/$mine", ['key' => self::KEY, 'actor' => $w->attendee, 'body' => ['class_id' => $w->classB, 'credits' => 9]]);
        $this->assertProblem($more, 422, 'validation_failed');
        $this->assertSame('1.00', number_format((float) $this->rowsOf($w->attendee)[0]['credits'], 2, '.', ''));
    }

    // ---- keys ---------------------------------------------------------------------------------------------------------

    public function testAnActingKeyWritesAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['attendance:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->parkOfficer];
        $r = $this->post($this->parkBody(), null, ['key' => $key]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame($w->parkOfficer, $this->json($r)['data']['entered_by_id']);
        $this->assertSame((string) $w->parkOfficer, (string) $this->rowsOf($w->attendee)[0]['by_whom_id']);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->parkOfficer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('createAttendance', $audit[0]['operation']);
    }

    public function testAnAdminWithoutAGrantNeedsTheAdminWriteScope(): void
    {
        $w = $this->w;
        // The admin holds no grant over the park: on a write, authority that rests only on the global grant needs admin:write (U-P3-2).
        $r = $this->post($this->parkBody(), $w->admin);
        $this->assertProblem($r, 403, 'insufficient_scope');
        $this->assertSame([], $this->rowsOf($w->attendee));
        $ok = $this->post($this->parkBody(), $w->admin, ['key' => ['key_type' => 'secret', 'scopes' => ['attendance:write', 'admin:write'], 'owner_mundane_id' => $w->admin]]);
        $this->assertSame(201, $ok->status, (string) $ok->body);
        $this->assertCount(1, $this->rowsOf($w->attendee));
    }
}
