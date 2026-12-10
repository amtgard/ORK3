<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/AttendanceWriteFixture.php';

/**
 * W-05.2 (attendance links and by-token sign-ins). Run `php tools/api-spec/build.php` first: assertBoundary reads the built spec.
 * Link secrets are never printed: assertions compare them, they are not put in failure messages.
 */
final class AttendanceLinksWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['attendance:write']];

    private ApiFactsFixture $fx;
    private AttendanceWriteFixture $w;
    private string $today;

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

    private function createLink(array $body, ?int $actor, array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', '/v2/attendance-links', ['key' => $key, 'body' => $body] + ($actor !== null ? ['actor' => $actor] : []));
    }

    /** A park link made by the park officer; returns [attendance_link_id, link_token]. */
    private function parkLink(array $over = []): array
    {
        $r = $this->createLink($over + ['scope_type' => 'park', 'scope_id' => $this->w->park, 'credits' => 1.5], $this->w->parkOfficer);
        $this->assertSame(201, $r->status, 'park link was not created: ' . $r->status);
        $d = $this->json($r)['data'];
        return [$d['attendance_link_id'], $d['link_token']];
    }

    private function eventLink(): array
    {
        $r = $this->createLink(['event_id' => $this->w->event, 'occurrence_id' => $this->w->occ, 'credits' => 2], $this->w->eventStaff);
        $this->assertSame(201, $r->status, 'event link was not created: ' . $r->status);
        $d = $this->json($r)['data'];
        return [$d['attendance_link_id'], $d['link_token']];
    }

    private function signIn(string $token, array $body, ?int $actor, array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', "/v2/attendance-links/by-token/$token/sign-ins", ['key' => $key, 'body' => $body] + ($actor !== null ? ['actor' => $actor] : []));
    }

    private function linkRow(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'attendance_link WHERE link_id = ?');
        $st->execute([$id]);
        return (array) $st->fetch(PDO::FETCH_ASSOC);
    }

    private function rowsOf(int $player): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'attendance WHERE mundane_id = ? ORDER BY attendance_id');
        $st->execute([$player]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** The fixture's own link rows (by creator, park, kingdom or event). */
    private function linkCount(): int
    {
        $w = $this->w;
        $st = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'attendance_link WHERE park_id IN (?, ?) OR kingdom_id IN (?, ?) OR event_id IN (?, ?)'
        );
        $st->execute([$w->park, $w->farPark, $w->kingdom, $w->farKingdom, $w->event, $w->draft]);
        return (int) $st->fetchColumn();
    }

    // ---- generic boundary ---------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        [$id, $token] = $this->parkLink();
        $this->assertBoundary('createAttendanceLink', [], ['scope_type' => 'park', 'scope_id' => $this->w->park, 'credits' => 1]);
        $this->assertBoundary('deleteAttendanceLink', ['attendance_link_id' => $id]);
        $this->assertBoundary('createAttendanceLinkSignIn', ['link_token' => $token], ['class_id' => $this->w->classA]);
    }

    // ---- POST /attendance-links ---------------------------------------------------------------------------------------

    public function testParkOfficerCreatesAParkLinkAndTheSecretIsEmittedOnce(): void
    {
        $w = $this->w;
        $r = $this->createLink(['scope_type' => 'park', 'scope_id' => $w->park, 'credits' => 1.5, 'hours' => 5, 'online' => true], $w->parkOfficer);
        $this->assertSame(201, $r->status, (string) $r->status);
        $this->assertMatchesSchema($r, 'AttendanceLink');
        $d = $this->json($r)['data'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $d['link_token']);
        $this->assertSame(1.5, (float) $d['credits']);
        $this->assertSame($w->park, $d['park_id']);
        $this->assertTrue($d['online']);
        $this->assertArrayNotHasKey('token', $d);
        // The secret is in the body only: never in a header.
        foreach ($r->headers as $name => $value) {
            $this->assertStringNotContainsString($d['link_token'], (string) $value, "header $name");
        }
        $this->assertSame("/api/v2/attendance-links?scope_type=park&scope_id={$w->park}", $this->header($r, 'Location'));
        $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
        $row = $this->linkRow($d['attendance_link_id']);
        $this->assertSame($d['link_token'], $row['token']);
        $this->assertSame((string) $w->parkOfficer, (string) $row['by_whom_id']);
        $this->assertNull($row['revoked_at']);
        // Valid for about 5 hours (UTC clock of the database).
        $hours = (strtotime($d['expires_at']) - time()) / 3600;
        $this->assertGreaterThan(4.9, $hours);
        $this->assertLessThan(5.1, $hours);
        // The list route shows the same link to a manager.
        $list = $this->call('GET', '/v2/attendance-links', ['key' => self::KEY, 'actor' => $w->parkOfficer, 'query' => ['scope_type' => 'park', 'scope_id' => $w->park]]);
        $this->assertSame(200, $list->status);
        $this->assertContains($d['link_token'], array_column($this->json($list)['data'], 'link_token'));
    }

    public function testKingdomLinkAndTheDefaultHours(): void
    {
        $w = $this->w;
        $r = $this->createLink(['scope_type' => 'kingdom', 'scope_id' => $w->kingdom, 'credits' => 1], $w->kingdomOfficer);
        $this->assertSame(201, $r->status);
        $d = $this->json($r)['data'];
        $this->assertNull($d['park_id']);
        $row = $this->linkRow($d['attendance_link_id']);
        $this->assertSame((string) $w->kingdom, (string) $row['kingdom_id']);
        $hours = (strtotime($d['expires_at']) - time()) / 3600;
        $this->assertGreaterThan(2.9, $hours);
        $this->assertLessThan(3.1, $hours);
        $this->assertSame("/api/v2/attendance-links?scope_type=kingdom&scope_id={$w->kingdom}", $this->header($r, 'Location'));
    }

    public function testEventStaffCreateAnEventLinkWithTheOccurrencePair(): void
    {
        $w = $this->w;
        $r = $this->createLink(['event_id' => $w->event, 'occurrence_id' => $w->occ, 'credits' => 2], $w->eventStaff);
        $this->assertSame(201, $r->status, (string) $r->status);
        $d = $this->json($r)['data'];
        $row = $this->linkRow($d['attendance_link_id']);
        $this->assertSame((string) $w->event, (string) $row['event_id']);
        $this->assertSame((string) $w->occ, (string) $row['event_calendardetail_id']);
        $this->assertSame("/api/v2/attendance-links?event_id={$w->event}&occurrence_id={$w->occ}", $this->header($r, 'Location'));
        // The event form without its occurrence is a 422 on the missing half; with a hours property, also 422.
        $half = $this->createLink(['event_id' => $w->event, 'credits' => 2], $w->parkOfficer);
        $this->assertProblem($half, 422, 'validation_failed');
        $this->assertContains('body.occurrence_id', array_column($this->json($half)['errors'], 'field'));
        $hrs = $this->createLink(['event_id' => $w->event, 'occurrence_id' => $w->occ, 'credits' => 2, 'hours' => 4], $w->eventStaff);
        $this->assertProblem($hrs, 422, 'validation_failed');
        $this->assertContains('body.hours', array_column($this->json($hrs)['errors'], 'field'));
    }

    public function testRefusedCallersCreateNothing(): void
    {
        $w = $this->w;
        // A refused caller of the park or kingdom form gets 404: the policy is `any[org, event.cap]`, and an `any` answers the not-found of
        // the event branch, which does not apply (the same accepted answer as GET /attendance-links, catalog section 9).
        $base = ['scope_type' => 'park', 'scope_id' => $w->park, 'credits' => 1];
        $this->assertProblem($this->createLink($base, $w->stranger), 404, 'not_found');
        $this->assertProblem($this->createLink($base, $w->farOfficer), 404, 'not_found');
        $this->assertProblem($this->createLink(['scope_type' => 'kingdom', 'scope_id' => $w->kingdom, 'credits' => 1], $w->parkOfficer), 404, 'not_found');
        $this->assertProblem($this->createLink(['scope_type' => 'park', 'scope_id' => 2147000000, 'credits' => 1], $w->parkOfficer), 404, 'not_found');
        $ev = ['event_id' => $w->event, 'occurrence_id' => $w->occ, 'credits' => 1];
        // The event form is 403 for a published event (the park branch has nothing to say, and the event branch denies).
        $this->assertProblem($this->createLink($ev, $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->createLink($ev, $w->noFlagStaff), 403, 'forbidden');
        // A draft the caller may not see is 404 (P3-04); an occurrence that is not the event's is 404 (P3-13).
        $this->assertProblem($this->createLink(['event_id' => $w->draft, 'occurrence_id' => $w->draftOcc, 'credits' => 1], $w->stranger), 404, 'not_found');
        $this->assertProblem($this->createLink(['event_id' => $w->draft, 'occurrence_id' => $w->occ, 'credits' => 1], $w->eventStaff), 404, 'not_found');
        // Neither form: nothing to authorise.
        $this->assertProblem($this->createLink(['credits' => 1], $w->parkOfficer), 404, 'not_found');
        $this->assertSame(0, $this->linkCount());
    }

    public function testBodyValidation(): void
    {
        $w = $this->w;
        $field = function (array $body, string $f) use ($w): void {
            $r = $this->createLink($body, $w->parkOfficer);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains($f, array_column($this->json($r)['errors'], 'field'), json_encode($body));
        };
        $park = ['scope_type' => 'park', 'scope_id' => $w->park];
        $field($park + ['credits' => 11], 'body.credits');       // greater than 10 is refused, not silently capped
        $field($park + ['credits' => 0], 'body.credits');
        $field($park + ['credits' => 1.234], 'body.credits');
        $field($park + ['credits' => 1, 'hours' => 0], 'body.hours');
        $field($park + ['credits' => 1, 'hours' => 121], 'body.hours');
        $field($park + ['credits' => 1, 'event_id' => $w->event, 'occurrence_id' => $w->occ], 'body.event_id');
        // Half a pair reaches no policy branch: 404, nothing written (the 422 `required` of bothOrNeither answers only a caller the policy admitted).
        $this->assertProblem($this->createLink(['scope_type' => 'park', 'credits' => 1], $w->parkOfficer), 404, 'not_found');
        $field(['scope_type' => 'unit', 'scope_id' => 3, 'credits' => 1], 'body.scope_type');
        $field($park, 'body.credits');
        $field($park + ['credits' => 1, 'mundane_id' => 3], 'body.mundane_id');
        $this->assertSame(0, $this->linkCount());
        $this->assertSame(201, $this->createLink($park + ['credits' => 10, 'hours' => 120], $w->parkOfficer)->status);
    }

    // ---- POST …/by-token/{token}/sign-ins -----------------------------------------------------------------------------

    public function testAPlayerSignsInThroughAParkLinkOnce(): void
    {
        $w = $this->w;
        [$linkId, $token] = $this->parkLink();
        $phpBefore = date('Y-m-d');
        $r = $this->signIn($token, ['class_id' => $w->classB], $w->attendee);
        $this->assertSame(201, $r->status, (string) $r->status);
        $this->assertMatchesSchema($r, 'AttendanceEntry');
        $d = $this->json($r)['data'];
        $this->assertSame($w->attendee, $d['player_id']);
        $this->assertSame($w->classB, $d['class_id']);
        $this->assertSame(1.5, (float) $d['credits']);
        $this->assertSame($w->park, $d['park_id']);
        // A park or kingdom link is dated by the domain on the PHP clock (America/Chicago), as on the website: not the database clock.
        $this->assertContains($d['date'], [$phpBefore, date('Y-m-d')]);
        $this->assertSame("/api/v2/players/{$w->attendee}/attendance", $this->header($r, 'Location'));
        // The secret appears nowhere in the response.
        $this->assertStringNotContainsString($token, (string) $r->body);
        foreach ($r->headers as $value) {
            $this->assertStringNotContainsString($token, (string) $value);
        }
        $row = $this->rowsOf($w->attendee)[0];
        $this->assertSame('signin_link', $row['entry_method']);
        $this->assertSame((string) $w->attendee, (string) $row['by_whom_id']);
        // The link says it is used: the existing-sign-in read (Phase 2) now answers signed_in.
        $me = $this->call('GET', "/v2/attendance-links/by-token/$token/sign-ins/me", ['key' => ['key_type' => 'secret', 'scopes' => ['attendance:read']], 'actor' => $w->attendee]);
        $this->assertTrue($this->json($me)['data']['signed_in']);
        // A second sign-in is 409 and adds nothing.
        $again = $this->signIn($token, ['class_id' => $w->classA], $w->attendee);
        $this->assertProblem($again, 409, 'conflict');
        $this->assertStringNotContainsString($token, (string) $again->body);
        $this->assertCount(1, $this->rowsOf($w->attendee));
        // And someone else may sign in through the same link.
        $this->assertSame(201, $this->signIn($token, ['class_id' => $w->classA], $w->inactive)->status);
        $this->assertNotSame(0, $linkId);
    }

    public function testSigningInThroughAnEventLinkUsesTheOccurrence(): void
    {
        $w = $this->w;
        [, $token] = $this->eventLink();
        $r = $this->signIn($token, ['class_id' => $w->classA], $w->attendee);
        $this->assertSame(201, $r->status, (string) $r->status);
        $d = $this->json($r)['data'];
        $this->assertSame($w->event, $d['event_id']);
        $this->assertSame($w->occ, $d['occurrence_id']);
        $this->assertSame($this->today, $d['date']);
        $this->assertSame(2.0, (float) $d['credits']);
        $this->assertProblem($this->signIn($token, ['class_id' => $w->classB], $w->attendee), 409, 'conflict');
    }

    /**
     * CL-P3A (website parity, documented on the route): an event link opens a day before the event, and a sign-in through it is
     * dated the day the occurrence starts, so it can be dated tomorrow. The domain reads the start on the PHP clock.
     */
    public function testAnEventLinkSignInCanBeDatedTomorrow(): void
    {
        $w = $this->w;
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $occ = $w->occurrence($w->event, $tomorrow . ' 00:00:01', $tomorrow . ' 18:00:00');
        $w->fx->insert('event_staff', [
            'event_calendardetail_id' => $occ, 'mundane_id' => $w->eventStaff, 'role_name' => 'Staff',
            'can_manage' => 0, 'can_attendance' => 1, 'can_schedule' => 0, 'can_feast' => 0,
        ]);
        $r = $this->createLink(['event_id' => $w->event, 'occurrence_id' => $occ, 'credits' => 1], $w->eventStaff);
        $this->assertSame(201, $r->status, (string) $r->body);
        $in = $this->signIn($this->json($r)['data']['link_token'], ['class_id' => $w->classA], $w->attendee);
        $this->assertSame(201, $in->status, (string) $in->body);
        $this->assertSame($tomorrow, $this->json($in)['data']['date']);
        $this->assertSame($occ, $this->json($in)['data']['occurrence_id']);
    }

    /**
     * H-13 F-5: the duplicate check and the insert ran with no lock between them, and the API has no PHP session to queue
     * one player's requests, so two simultaneous sign-ins with different classes both passed the check and recorded two
     * credited rows (the unique key includes class_id). A player's sign-ins are now serialised under a named lock: while
     * another sign-in of theirs holds it, this one is 503 busy and writes nothing.
     */
    public function testASignInWaitsForThePlayersOtherSignIn(): void
    {
        $w = $this->w;
        [, $token] = $this->parkLink();
        $name = ApiDataAttendance::signin_lock_name($w->attendee);
        $this->assertSame(1, (int) $this->pdo->query('SELECT GET_LOCK(' . $this->pdo->quote($name) . ', 0)')->fetchColumn());
        try {
            $r = $this->signIn($token, ['class_id' => $w->classA], $w->attendee);
            $this->assertProblem($r, 503, 'busy');
            $this->assertCount(0, $this->rowsOf($w->attendee));
        } finally {
            $this->pdo->query('SELECT RELEASE_LOCK(' . $this->pdo->quote($name) . ')')->fetchColumn();
        }
        $this->assertSame(201, $this->signIn($token, ['class_id' => $w->classA], $w->attendee)->status);
        // Released after the sign-in (seen from another connection; GET_LOCK is re-entrant on the kernel's own).
        $this->assertSame(1, (int) $this->pdo->query('SELECT IS_FREE_LOCK(' . $this->pdo->quote($name) . ')')->fetchColumn());
        $this->assertProblem($this->signIn($token, ['class_id' => $w->classB], $w->attendee), 409, 'conflict');
        $this->assertSame(1, (int) $this->pdo->query('SELECT IS_FREE_LOCK(' . $this->pdo->quote($name) . ')')->fetchColumn(), 'released after a refusal too');
        $this->assertCount(1, $this->rowsOf($w->attendee));
    }

    /**
     * CL-P3A: a kingdom link has no park, so the existing-sign-in read (park or occurrence) finds nothing and the domain's own
     * duplicate check (date, park 0, kingdom) refuses the second sign-in: still 409, one row.
     */
    public function testASecondSignInThroughAKingdomLinkIs409(): void
    {
        $w = $this->w;
        $r = $this->createLink(['scope_type' => 'kingdom', 'scope_id' => $w->kingdom, 'credits' => 1], $w->kingdomOfficer);
        $this->assertSame(201, $r->status);
        $token = $this->json($r)['data']['link_token'];
        $first = $this->signIn($token, ['class_id' => $w->classA], $w->attendee);
        $this->assertSame(201, $first->status, (string) $first->status);
        $this->assertSame($w->kingdom, $this->json($first)['data']['kingdom_id']);
        $again = $this->signIn($token, ['class_id' => $w->classB], $w->attendee);
        $this->assertProblem($again, 409, 'conflict');
        $this->assertStringNotContainsString($token, (string) $again->body);
        $this->assertCount(1, $this->rowsOf($w->attendee));
    }

    /**
     * CL-P3A: a draft event's link signs its holder in (the token is the capability, as on the website), but the sign-in does not
     * reveal the draft to a player who may not see it: the event fields of the returned entry are null.
     */
    public function testSigningInThroughADraftEventLinkHidesTheDraft(): void
    {
        $w = $this->w;
        $r = $this->createLink(['event_id' => $w->draft, 'occurrence_id' => $w->draftOcc, 'credits' => 1], $w->eventStaff);
        $this->assertSame(201, $r->status, (string) $r->status);
        $token = $this->json($r)['data']['link_token'];
        $in = $this->signIn($token, ['class_id' => $w->classA], $w->attendee);
        $this->assertSame(201, $in->status, (string) $in->body);
        $this->assertMatchesSchema($in, 'AttendanceEntry');
        $d = $this->json($in)['data'];
        $this->assertSame([null, null, null], [$d['event_id'], $d['event_name'], $d['occurrence_id']]);
        $this->assertStringNotContainsString('Secret Draft', (string) $in->body);
        $this->assertSame($this->today, $d['date']);
        $row = $this->rowsOf($w->attendee)[0];
        $this->assertSame([(string) $w->draft, (string) $w->draftOcc], [(string) $row['event_id'], (string) $row['event_calendardetail_id']]);
        $this->assertProblem($this->signIn($token, ['class_id' => $w->classB], $w->attendee), 409, 'conflict');
    }

    public function testEveryDeadLinkIsTheSameGeneric404(): void
    {
        $w = $this->w;
        [$revokedId, $revoked] = $this->parkLink();
        [$expiredId, $expired] = $this->parkLink();
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'attendance_link SET expires_at = ? WHERE link_id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 60), $expiredId]);
        $this->assertSame(204, $this->call('DELETE', "/v2/attendance-links/$revokedId", ['key' => self::KEY, 'actor' => $w->parkOfficer])->status);
        $bodies = [];
        foreach ([$revoked, $expired, str_repeat('0', 48), 'not-a-token-at-all', str_repeat('A', 48)] as $dead) {
            $r = $this->signIn($dead, ['class_id' => $w->classA], $w->attendee);
            $this->assertProblem($r, 404, 'not_found');
            $bodies[] = preg_replace('/"request_id":"[^"]*"/', '', (string) $r->body);
            $this->assertStringNotContainsString($dead, (string) $r->body);
        }
        $this->assertCount(1, array_unique($bodies), 'a dead link looks the same whatever is wrong with it');
        $this->assertSame([], $this->rowsOf($w->attendee));
    }

    public function testSignInRefusals(): void
    {
        $w = $this->w;
        [, $token] = $this->parkLink();
        $r = $this->signIn($token, ['class_id' => $w->classRetired], $w->attendee);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.class_id', array_column($this->json($r)['errors'], 'field'));
        $more = $this->signIn($token, ['class_id' => $w->classA, 'player_id' => $w->stranger], $w->attendee);
        $this->assertProblem($more, 422, 'validation_failed');
        $this->assertSame([], $this->rowsOf($w->attendee));
        $this->assertSame([], $this->rowsOf($w->stranger));
    }

    // ---- DELETE /attendance-links/{id} --------------------------------------------------------------------------------

    public function testRevokingIsIdempotentAndKeepsTheFirstRevocation(): void
    {
        $w = $this->w;
        [$id, $token] = $this->parkLink();
        $r = $this->call('DELETE', "/v2/attendance-links/$id", ['key' => self::KEY, 'actor' => $w->parkOfficer]);
        $this->assertSame(204, $r->status);
        $this->assertSame('', (string) $r->body);
        $first = $this->linkRow($id);
        $this->assertNotNull($first['revoked_at']);
        $this->assertSame((string) $w->parkOfficer, (string) $first['revoked_by']);
        // The list no longer shows it, and signing in fails.
        $list = $this->call('GET', '/v2/attendance-links', ['key' => self::KEY, 'actor' => $w->parkOfficer, 'query' => ['scope_type' => 'park', 'scope_id' => $w->park]]);
        $this->assertNotContains($token, array_column($this->json($list)['data'], 'link_token'));
        $this->assertProblem($this->signIn($token, ['class_id' => $w->classA], $w->attendee), 404, 'not_found');
        // A second revocation, by someone else, answers 204 and does not replace when and by whom.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'attendance_link SET revoked_at = ? WHERE link_id = ?')->execute(['2026-01-02 03:04:05', $id]);
        $this->assertSame(204, $this->call('DELETE', "/v2/attendance-links/$id", ['key' => self::KEY, 'actor' => $w->kingdomOfficer])->status);
        $again = $this->linkRow($id);
        $this->assertSame('2026-01-02 03:04:05', $again['revoked_at']);
        $this->assertSame((string) $w->parkOfficer, (string) $again['revoked_by']);
    }

    public function testRefusedCallersGet404AndTheLinkStaysActive(): void
    {
        $w = $this->w;
        [$id] = $this->parkLink();
        [$eventLinkId] = $this->eventLink();
        foreach ([$w->stranger, $w->farOfficer, $w->noFlagStaff, $w->attendee] as $caller) {
            $this->assertProblem($this->call('DELETE', "/v2/attendance-links/$id", ['key' => self::KEY, 'actor' => $caller]), 404, 'not_found');
        }
        // Staff of the occurrence without the attendance flag may not revoke its link.
        $this->assertProblem($this->call('DELETE', "/v2/attendance-links/$eventLinkId", ['key' => self::KEY, 'actor' => $w->noFlagStaff]), 404, 'not_found');
        $this->assertProblem($this->call('DELETE', '/v2/attendance-links/2147000000', ['key' => self::KEY, 'actor' => $w->parkOfficer]), 404, 'not_found');
        $this->assertNull($this->linkRow($id)['revoked_at']);
        $this->assertNull($this->linkRow($eventLinkId)['revoked_at']);
        // An officer over the event (here through the kingdom) revokes the event link; the kingdom officer also revokes the park link.
        $this->assertSame(204, $this->call('DELETE', "/v2/attendance-links/$eventLinkId", ['key' => self::KEY, 'actor' => $w->kingdomOfficer])->status);
        $this->assertSame(204, $this->call('DELETE', "/v2/attendance-links/$id", ['key' => self::KEY, 'actor' => $w->kingdomOfficer])->status);
        $this->assertNotNull($this->linkRow($eventLinkId)['revoked_at']);
    }

    /**
     * CL-P3A: the link fact carries its occurrence, so event staff holding the attendance flag of THAT occurrence revoke its link
     * (website parity: Attendance::DeleteAttendanceLink accepts them). Staff of another event's occurrence are refused like anyone
     * else on a parentless fact (G-05, CO-4): 404, and the link is untouched.
     */
    public function testEventAttendanceStaffRevokeTheirOwnEventLinkOnly(): void
    {
        $w = $this->w;
        [$eventLinkId, $token] = $this->eventLink();
        // Another published event of the same kingdom today, with its own attendance staff.
        $other = $w->fx->insert('event', ['kingdom_id' => $w->kingdom, 'park_id' => $w->park, 'mundane_id' => $w->parkOfficer, 'unit_id' => 0, 'name' => "{$w->tag} Other", 'status' => 'published']);
        $otherOcc = $w->occurrence($other, $this->today . ' 10:00:00', $this->today . ' 18:00:00');
        $otherStaff = $w->fx->player(['persona' => "{$w->tag} OtherStaff", 'kingdom_id' => $w->farKingdom, 'park_id' => $w->farPark]);
        $w->fx->insert('event_staff', [
            'event_calendardetail_id' => $otherOcc, 'mundane_id' => $otherStaff, 'role_name' => 'Staff',
            'can_manage' => 0, 'can_attendance' => 1, 'can_schedule' => 0, 'can_feast' => 0,
        ]);

        $before = $this->linkRow($eventLinkId);
        $this->assertProblem($this->call('DELETE', "/v2/attendance-links/$eventLinkId", ['key' => self::KEY, 'actor' => $otherStaff]), 404, 'not_found');
        $this->assertSame($before, $this->linkRow($eventLinkId), 'a refused revoke changes nothing');
        $this->assertSame(201, $this->signIn($token, ['class_id' => $w->classA], $w->attendee)->status, 'the link still signs in');

        $r = $this->call('DELETE', "/v2/attendance-links/$eventLinkId", ['key' => self::KEY, 'actor' => $w->eventStaff]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $row = $this->linkRow($eventLinkId);
        $this->assertNotNull($row['revoked_at']);
        $this->assertSame((string) $w->eventStaff, (string) $row['revoked_by']);
    }

    /** CL-P3A: a draft event's link. Its attendance staff revoke it; a caller who may not see the draft gets the same 404 as an unknown id. */
    public function testADraftEventLinkIsRevokedByItsStaffAndHiddenFromOthers(): void
    {
        $w = $this->w;
        $r = $this->createLink(['event_id' => $w->draft, 'occurrence_id' => $w->draftOcc, 'credits' => 1], $w->eventStaff);
        $this->assertSame(201, $r->status, (string) $r->status);
        $id = $this->json($r)['data']['attendance_link_id'];
        $hidden = $this->call('DELETE', "/v2/attendance-links/$id", ['key' => self::KEY, 'actor' => $w->stranger]);
        $unknown = $this->call('DELETE', '/v2/attendance-links/2147000000', ['key' => self::KEY, 'actor' => $w->stranger]);
        $this->assertProblem($hidden, 404, 'not_found');
        $this->assertProblem($unknown, 404, 'not_found');
        $strip = static fn (string $b): string => (string) preg_replace('/"request_id":"[^"]*"/', '', $b);
        $this->assertSame($strip((string) $unknown->body), $strip((string) $hidden->body));
        $this->assertNull($this->linkRow($id)['revoked_at']);
        $this->assertSame(204, $this->call('DELETE', "/v2/attendance-links/$id", ['key' => self::KEY, 'actor' => $w->eventStaff])->status);
        $this->assertNotNull($this->linkRow($id)['revoked_at']);
    }

    // ---- secrets and keys ---------------------------------------------------------------------------------------------

    /**
     * CL-P3A: every request scanned here writes an audit row (the old version also scanned a request it described as a refused
     * delete but which was a sign-in 422, so nothing showed the redaction of a policy refusal). The sign-in route's policy
     * (`authenticated`) cannot refuse an actor that passed authentication, so the denial row of a request carrying the token in
     * its path is built by the engine's own row builder; the stranger's refused DELETE goes through the real sink.
     */
    public function testNoAuditRowCarriesTheLinkSecret(): void
    {
        $w = $this->w;
        $denials = [];
        $this->kernelOverrides['engine'] = (new \Ork\Api\Policy\PolicyEngine(new \Ork\Api\Policy\PolicyRegistry()))->onDenied(
            static function ($d, $p, $r) use (&$denials): void {
                $denials[] = \Ork\Api\Policy\PolicyEngine::denialAuditRow($d, $p, $r);
            }
        );
        $created = $this->createLink(['scope_type' => 'park', 'scope_id' => $w->park, 'credits' => 1], $w->parkOfficer);
        $createId = $this->lastRequest->requestId;
        $linkId = $this->json($created)['data']['attendance_link_id'];
        $token = $this->json($created)['data']['link_token'];
        $signed = $this->signIn($token, ['class_id' => $w->classA], $w->attendee);
        $signId = $this->lastRequest->requestId;
        // A handler refusal with the token in the path: a class that does not exist (422).
        $invalid = $this->signIn($token, ['class_id' => 2147000000], $w->inactive);
        $invalidId = $this->lastRequest->requestId;
        // A policy refusal of the link: a stranger asking to revoke it (404, parentless fact), then the revocation itself.
        $refused = $this->call('DELETE', "/v2/attendance-links/$linkId", ['key' => self::KEY, 'actor' => $w->stranger]);
        $revoked = $this->call('DELETE', "/v2/attendance-links/$linkId", ['key' => self::KEY, 'actor' => $w->parkOfficer]);
        $revokeId = $this->lastRequest->requestId;
        unset($this->kernelOverrides['engine']);
        $this->assertSame(201, $signed->status);
        $this->assertSame(422, $invalid->status);
        $this->assertProblem($refused, 404, 'not_found');
        $this->assertSame(204, $revoked->status);

        foreach ([$createId, $signId, $invalidId, $revokeId] as $rid) {
            $rows = $this->auditRows($rid);
            $this->assertNotSame([], $rows, 'the request wrote an audit row');
            foreach ($rows as $row) {
                $this->assertStringNotContainsString($token, json_encode($row, JSON_UNESCAPED_SLASHES), 'api_audit row ' . $row['event']);
            }
        }
        $this->assertCount(1, $denials, 'the stranger\'s refusal reached the denial sink');
        $this->assertStringNotContainsString($token, json_encode($denials[0], JSON_UNESCAPED_SLASHES));
        // A denial on the sign-in path: the engine's row names the route with the token redacted.
        $r = new \Ork\Api\Kernel\Request('POST', "/v2/attendance-links/by-token/$token/sign-ins", [], [], '', [], '127.0.0.1', \Ork\Api\Kernel\Request::newRequestId());
        $r->params = ['link_token' => $token];
        $row = \Ork\Api\Policy\PolicyEngine::denialAuditRow(\Ork\Api\Policy\Decision::deny('forbidden'), new \Ork\Api\Auth\Principal(['api_key_id' => 1], $w->attendee, 'session', 't', []), $r);
        $this->assertSame('POST /v2/attendance-links/by-token/{link_token}/sign-ins', $row['target']);
        $this->assertStringNotContainsString($token, json_encode($row, JSON_UNESCAPED_SLASHES));
        // After the DELETE: no danger_audit row anywhere carries the secret.
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'danger_audit WHERE parameters LIKE ? OR prior_state LIKE ? OR post_state LIKE ?');
        $like = '%' . $token . '%';
        $st->execute([$like, $like, $like]);
        $this->assertSame(0, (int) $st->fetchColumn());
        foreach ([$signed, $invalid, $refused, $revoked] as $resp) {
            $this->assertStringNotContainsString($token, (string) $resp->body);
        }
    }

    public function testAnActingKeyCreatesAndRevokesAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['attendance:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->parkOfficer];
        $r = $this->createLink(['scope_type' => 'park', 'scope_id' => $w->park, 'credits' => 1], null, $key);
        $this->assertSame(201, $r->status, (string) $r->status);
        $d = $this->json($r)['data'];
        $this->assertSame((string) $w->parkOfficer, (string) $this->linkRow($d['attendance_link_id'])['by_whom_id']);
        $audit = array_values(array_filter($this->auditRows($this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->parkOfficer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('createAttendanceLink', $audit[0]['operation']);
        $del = $this->call('DELETE', '/v2/attendance-links/' . $d['attendance_link_id'], ['key' => $key]);
        $this->assertSame(204, $del->status);
        $this->assertSame((string) $w->parkOfficer, (string) $this->linkRow($d['attendance_link_id'])['revoked_by']);
    }

    public function testAnAdminWithoutAGrantNeedsTheAdminWriteScope(): void
    {
        $w = $this->w;
        $body = ['scope_type' => 'park', 'scope_id' => $w->park, 'credits' => 1];
        $this->assertProblem($this->createLink($body, $w->admin), 403, 'insufficient_scope');
        $this->assertSame(0, $this->linkCount());
        $ok = $this->createLink($body, $w->admin, ['key_type' => 'secret', 'scopes' => ['attendance:write', 'admin:write'], 'owner_mundane_id' => $w->admin]);
        $this->assertSame(201, $ok->status, (string) $ok->status);
    }
}
