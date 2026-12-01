<?php

declare(strict_types=1);

/**
 * R-06: /calendar, /calendar-items/{id}, /kingdoms/{id}/calendar, /parks/{id}/calendar (run
 * `php tools/api-spec/build.php` first). The ICS feed is covered at the end of the file.
 *
 * Fixtures (all dates are relative to today, so the ICS window holds them):
 *   kingdom K with park P, and a far kingdom F;
 *   published events: K-level (day 1), at P (day 2), at F (day 3);
 *   a DRAFT event of K by $creator (day 4) with an occurrence, a schedule item and a staff row (P2-28d);
 *   calendar items: public kingdom item (day 5), officer-only item at P (day 6), locals-only item at P (day 7),
 *     public item at F (day 8);
 *   a weekly park day at P.
 */
final class CalendarTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read']];

    private ApiFactsFixture $fx;
    private int $kingdom;
    private int $park;
    private int $farKingdom;
    private int $farPark;
    private int $stranger;
    private int $creator;
    private int $officer;
    private int $local;
    private int $admin;
    private int $eventK;
    private int $eventP;
    private int $eventF;
    private int $draft;
    private int $draftDetail;
    private int $itemPublic;
    private int $itemOfficer;
    private int $itemLocals;
    private int $itemFar;
    private string $from;
    private string $to;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $tag = bin2hex(random_bytes(2));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "CALk$tag", 'abbreviation' => 'CK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "CALp$tag", 'abbreviation' => 'CP', 'active' => 'Active']);
        $this->farKingdom = $this->fx->insert('kingdom', ['name' => "CALf$tag", 'abbreviation' => 'CF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $this->fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "CALfp$tag", 'abbreviation' => 'FP', 'active' => 'Active']);

        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $this->stranger = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0] + $plain);
        $this->creator = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0] + $plain);
        $this->officer = $this->fx->player(['kingdom_id' => $this->kingdom, 'park_id' => $this->park] + $plain);
        $this->local = $this->fx->player(['kingdom_id' => $this->kingdom, 'park_id' => $this->park] + $plain);
        $this->admin = $this->fx->player(['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark] + $plain);
        $grant = fn (int $p, array $scope, string $role) => $this->fx->insert('authorization', $scope + ['mundane_id' => $p, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->officer, ['park_id' => $this->park], 'edit');
        $grant($this->admin, [], 'admin');
        // CalendarItem::IsOfficer reads ork_officer, not ork_authorization.
        $this->fx->insert('officer', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'mundane_id' => $this->officer, 'role' => 'PM', 'authorization_id' => 0]);

        $day = fn (int $n, string $time = '10:00:00'): string => (new DateTimeImmutable("+$n days"))->format('Y-m-d') . ' ' . $time;
        $this->from = (new DateTimeImmutable('+0 days'))->format('Y-m-d');
        $this->to = (new DateTimeImmutable('+' . random_int(100, 300) . ' days'))->format('Y-m-d'); // varies, so the result cache never serves an earlier run

        $event = function (int $kingdom, int $park, string $name, int $n, string $status = 'published', int $owner = 0) use ($day): array {
            $id = $this->fx->insert('event', ['kingdom_id' => $kingdom, 'park_id' => $park, 'mundane_id' => $owner, 'unit_id' => 0, 'name' => $name, 'status' => $status]);
            $detail = $this->fx->insert('event_calendardetail', [
                'event_id' => $id, 'event_start' => $day($n), 'event_end' => $day($n, '18:00:00'), 'description' => "<b>Fun</b>; bring, things\nline two", 'url' => 'https://example.org/e',
                'address' => '1 Main St', 'city' => 'Town', 'province' => 'ST', 'postal_code' => '12345', 'country' => 'US',
            ]);
            return [$id, $detail];
        };
        [$this->eventK] = $event($this->kingdom, 0, "CALevK$tag", 1);
        [$this->eventP] = $event($this->kingdom, $this->park, "CALevP$tag", 2);
        [$this->eventF] = $event($this->farKingdom, 0, "CALevF$tag", 3);
        [$this->draft, $this->draftDetail] = $event($this->kingdom, 0, "CALdraft$tag", 4, 'draft', $this->creator);
        $this->fx->insert('event_schedule', ['event_calendardetail_id' => $this->draftDetail, 'title' => 'Draft schedule', 'start_time' => $day(4), 'end_time' => $day(4, '11:00:00')]);
        $this->fx->insert('event_staff', ['event_calendardetail_id' => $this->draftDetail, 'mundane_id' => $this->officer, 'role_name' => 'Draft staff', 'can_manage' => 1, 'can_attendance' => 1, 'can_schedule' => 1]);

        $item = fn (int $kingdom, int $park, string $name, int $n, int $officerOnly, int $locals) => $this->fx->insert('calendar_item', [
            'kingdom_id' => $kingdom, 'park_id' => $park, 'name' => $name, 'description' => 'About it', 'all_day' => 0, 'is_officer_only' => $officerOnly,
            'is_locals_only' => $locals, 'color' => '#336699', 'event_start' => $day($n), 'event_end' => $day($n, '12:00:00'), 'created_by' => 0,
        ]);
        $this->itemPublic = $item($this->kingdom, 0, "CALitPub$tag", 5, 0, 0);
        $this->itemOfficer = $item($this->kingdom, $this->park, "CALitOff$tag", 6, 1, 0);
        $this->itemLocals = $item($this->kingdom, $this->park, "CALitLoc$tag", 7, 0, 1);
        $this->itemFar = $item($this->farKingdom, 0, "CALitFar$tag", 8, 0, 0);

        $this->fx->insert('parkday', ['park_id' => $this->park, 'recurrence' => 'weekly', 'week_day' => 'Monday', 'purpose' => 'park-day', 'time' => '19:00:00', 'description' => "pd$tag"]);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    /** @return list<array<string,mixed>> */
    private function entries(string $path, array $opts = [], array $query = []): array
    {
        $r = $this->call('GET', $path, $opts + ['query' => $query + ['from' => $this->from, 'to' => $this->to]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CalendarEntry');
        return $this->json($r)['data'];
    }

    /** @param list<array<string,mixed>> $entries */
    private function has(array $entries, string $kind, string $field, int $id): bool
    {
        foreach ($entries as $e) {
            if ($e['kind'] === $kind && $e[$field] === $id) {
                return true;
            }
        }
        return false;
    }

    // ---- /calendar ----

    public function testRangeListsPublishedAndPublicEntriesOnly(): void
    {
        $r = $this->entries('/v2/calendar', ['key' => self::KEY], ['kingdom_id' => $this->kingdom]);
        $this->assertTrue($this->has($r, 'event', 'event_id', $this->eventK));
        $this->assertTrue($this->has($r, 'event', 'event_id', $this->eventP));
        $this->assertTrue($this->has($r, 'calendar_item', 'calendar_item_id', $this->itemPublic));
        $this->assertFalse($this->has($r, 'event', 'event_id', $this->eventF), 'another kingdom');
        $this->assertFalse($this->has($r, 'event', 'event_id', $this->draft), 'a draft is never listed');
        $this->assertFalse($this->has($r, 'calendar_item', 'calendar_item_id', $this->itemOfficer), 'officer-only');
        $this->assertFalse($this->has($r, 'calendar_item', 'calendar_item_id', $this->itemLocals), 'locals-only');
        $starts = array_column($r, 'start');
        $sorted = $starts;
        sort($sorted);
        $this->assertSame($sorted, $starts, 'soonest first');
        $item = array_values(array_filter($r, fn ($e) => $e['kind'] === 'calendar_item'))[0];
        $this->assertSame('#336699', $item['color']);
        $this->assertNull($item['event_id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$/', $item['start']);
    }

    public function testRangeFiltersByParkAndKingdom(): void
    {
        $park = $this->entries('/v2/calendar', ['key' => self::KEY], ['park_id' => $this->park]);
        $this->assertTrue($this->has($park, 'event', 'event_id', $this->eventP));
        $this->assertFalse($this->has($park, 'event', 'event_id', $this->eventK));
        $far = $this->entries('/v2/calendar', ['key' => self::KEY], ['kingdom_id' => $this->farKingdom]);
        $this->assertTrue($this->has($far, 'event', 'event_id', $this->eventF));
        $this->assertTrue($this->has($far, 'calendar_item', 'calendar_item_id', $this->itemFar));
        $this->assertFalse($this->has($far, 'event', 'event_id', $this->eventK));
    }

    public function testRangeNeverShowsDraftsNotEvenToTheirCreator(): void
    {
        $r = $this->entries('/v2/calendar', ['key' => self::KEY, 'actor' => $this->creator], ['kingdom_id' => $this->kingdom]);
        $this->assertFalse($this->has($r, 'event', 'event_id', $this->draft));
        $this->assertNotContains('CALdraft', array_map(fn ($e) => substr($e['title'], 0, 8), $r));
    }

    public function testRangeCacheHeaders(): void
    {
        $opts = ['key' => self::KEY, 'query' => ['from' => $this->from, 'to' => $this->to, 'kingdom_id' => $this->kingdom]];
        $r = $this->call('GET', '/v2/calendar', $opts);
        $this->assertSame(200, $r->status);
        $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'));
        $etag = $this->header($r, 'ETag');
        $this->assertNotSame('', $etag);
        $this->assertSame(304, $this->call('GET', '/v2/calendar', $opts + ['headers' => ['If-None-Match' => $etag]])->status);
        $signed = $this->call('GET', '/v2/calendar', $opts + ['actor' => $this->stranger]);
        $this->assertSame('private, no-store', $this->header($signed, 'Cache-Control'));
    }

    public function testRangeValidation(): void
    {
        $bad = fn (array $q) => $this->call('GET', '/v2/calendar', ['key' => self::KEY, 'query' => $q]);
        $this->assertProblem($bad(['from' => '2031-02-01']), 422, 'validation_failed');
        $this->assertProblem($bad(['from' => '2031-02-30', 'to' => '2031-03-01']), 422, 'validation_failed');
        $this->assertProblem($bad(['from' => '2031-03-02', 'to' => '2031-03-01']), 422, 'validation_failed');
        $long = $bad(['from' => '2031-01-01', 'to' => '2032-01-02']);
        $this->assertProblem($long, 422, 'validation_failed');
        $this->assertContains('query.to', array_column($this->json($long)['errors'], 'field'));
        $this->assertSame(200, $bad(['from' => '2031-01-01', 'to' => '2031-12-31', 'kingdom_id' => $this->kingdom])->status, '365 days is allowed');
        $this->assertSame(200, $bad(['from' => '2032-01-01', 'to' => '2032-12-31', 'kingdom_id' => $this->kingdom])->status, '366 days (a leap year) is allowed');
        $this->assertProblem($bad(['from' => $this->from, 'to' => $this->to, 'kingdom_id' => 'x']), 422, 'validation_failed');
    }

    public function testRangeBoundary(): void
    {
        $this->assertBoundary('listCalendar', []);
    }

    // ---- /calendar-items/{id} ----

    private function item(int $id, ?int $actor = null): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', '/v2/calendar-items/' . $id, ($actor !== null ? ['actor' => $actor] : []) + ['key' => self::KEY]);
    }

    public function testItemPublicAnonymousHidesFlags(): void
    {
        $r = $this->item($this->itemPublic);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'CalendarItem');
        $d = $this->json($r)['data'];
        $this->assertSame($this->itemPublic, $d['calendar_item_id']);
        $this->assertNull($d['park_id']);
        $this->assertSame($this->kingdom, $d['kingdom_id']);
        $this->assertArrayNotHasKey('is_officer_only', $d);
        $this->assertArrayNotHasKey('is_locals_only', $d);
        $this->assertSame(200, $this->call('GET', '/v2/calendar-items/' . $this->itemPublic)->status, 'no key at all: the policy decides, scope is public');
    }

    public function testItemOfficerOnlyIsHiddenAs404(): void
    {
        $this->assertProblem($this->item($this->itemOfficer), 404, 'not_found');
        $this->assertProblem($this->item($this->itemOfficer, $this->stranger), 404, 'not_found');
        $this->assertProblem($this->item($this->itemOfficer, $this->local), 404, 'not_found');
        $o = $this->item($this->itemOfficer, $this->officer);
        $this->assertSame(200, $o->status, (string) $o->body);
        $d = $this->json($o)['data'];
        $this->assertTrue($d['is_officer_only']);
        $this->assertFalse($d['is_locals_only']);
        $this->assertSame($this->park, $d['park_id']);
        $this->assertSame(200, $this->item($this->itemOfficer, $this->admin)->status);
    }

    public function testItemLocalsOnly(): void
    {
        $this->assertProblem($this->item($this->itemLocals), 404, 'not_found');
        $this->assertProblem($this->item($this->itemLocals, $this->stranger), 404, 'not_found');
        $l = $this->item($this->itemLocals, $this->local);
        $this->assertSame(200, $l->status, (string) $l->body);
        $this->assertArrayNotHasKey('is_locals_only', $this->json($l)['data'], 'the flags are for officers');
    }

    public function testItemUnknownId(): void
    {
        $this->assertProblem($this->item(2147000000), 404, 'not_found');
        $this->assertProblem($this->item(0), 404, 'not_found');
    }

    public function testItemBoundary(): void
    {
        $this->assertBoundary('getCalendarItem', ['calendar_item_id' => $this->itemPublic]);
    }

    // ---- /kingdoms/{id}/calendar ----

    public function testKingdomCalendarAnonymous(): void
    {
        $r = $this->entries('/v2/kingdoms/' . $this->kingdom . '/calendar', ['key' => self::KEY]);
        $this->assertTrue($this->has($r, 'event', 'event_id', $this->eventK));
        $this->assertTrue($this->has($r, 'event', 'event_id', $this->eventP));
        $this->assertTrue($this->has($r, 'calendar_item', 'calendar_item_id', $this->itemPublic));
        $this->assertFalse($this->has($r, 'event', 'event_id', $this->eventF));
        $this->assertFalse($this->has($r, 'event', 'event_id', $this->draft), 'draft hidden from a stranger');
        $this->assertFalse($this->has($r, 'calendar_item', 'calendar_item_id', $this->itemOfficer));
        $this->assertFalse($this->has($r, 'calendar_item', 'calendar_item_id', $this->itemLocals));
        $days = array_values(array_filter($r, fn ($e) => $e['kind'] === 'park_day'));
        $this->assertNotEmpty($days, 'recurring park days are listed');
        $this->assertSame($this->park, $days[0]['park_id']);
        $this->assertNull($days[0]['end']);
        $ev = array_values(array_filter($r, fn ($e) => $e['event_id'] === $this->eventK))[0];
        $this->assertNotNull($ev['end'], 'the occurrence end is the stored one');
        $this->assertSame($this->kingdom, $ev['kingdom_id']);
        $this->assertFalse($ev['is_draft']);
    }

    public function testKingdomCalendarDraftIsVisibleToItsCreatorOnly(): void
    {
        $path = '/v2/kingdoms/' . $this->kingdom . '/calendar';
        $mine = $this->entries($path, ['key' => self::KEY, 'actor' => $this->creator]);
        $this->assertTrue($this->has($mine, 'event', 'event_id', $this->draft));
        $draft = array_values(array_filter($mine, fn ($e) => $e['event_id'] === $this->draft))[0];
        $this->assertTrue($draft['is_draft']);
        $this->assertFalse($this->has($this->entries($path, ['key' => self::KEY, 'actor' => $this->stranger]), 'event', 'event_id', $this->draft));
        $this->assertFalse($this->has($this->entries($path, ['key' => self::KEY, 'actor' => $this->local]), 'event', 'event_id', $this->draft));
    }

    public function testDraftIsNotShownToAStaffManagerWhoIsNotTheCreator(): void
    {
        // $officer is a staff row with every capability on the kingdom-level draft; a second draft sits at park P with $local as manager.
        $parkDraft = $this->fx->insert('event', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'mundane_id' => $this->creator, 'unit_id' => 0, 'name' => 'CALparkdraft', 'status' => 'draft']);
        $detail = $this->fx->insert('event_calendardetail', ['event_id' => $parkDraft, 'event_start' => (new DateTimeImmutable('+4 days'))->format('Y-m-d') . ' 10:00:00', 'event_end' => (new DateTimeImmutable('+4 days'))->format('Y-m-d') . ' 18:00:00', 'description' => '', 'url' => '']);
        $this->fx->insert('event_staff', ['event_calendardetail_id' => $detail, 'mundane_id' => $this->local, 'role_name' => 'Mgr', 'can_manage' => 1, 'can_attendance' => 1, 'can_schedule' => 1]);
        $kingdom = $this->entries('/v2/kingdoms/' . $this->kingdom . '/calendar', ['key' => self::KEY, 'actor' => $this->officer]);
        $this->assertFalse($this->has($kingdom, 'event', 'event_id', $this->draft), 'a staff manager is not the creator');
        $this->assertFalse($this->has($kingdom, 'event', 'event_id', $parkDraft));
        $park = $this->entries('/v2/parks/' . $this->park . '/calendar', ['key' => self::KEY, 'actor' => $this->local]);
        $this->assertFalse($this->has($park, 'event', 'event_id', $parkDraft), 'a staff manager is not the creator');
        $this->assertTrue($this->has($this->entries('/v2/parks/' . $this->park . '/calendar', ['key' => self::KEY, 'actor' => $this->creator]), 'event', 'event_id', $parkDraft));
    }

    public function testKingdomCalendarRestrictedItemsFollowTheViewer(): void
    {
        $path = '/v2/kingdoms/' . $this->kingdom . '/calendar';
        $officer = $this->entries($path, ['key' => self::KEY, 'actor' => $this->officer]);
        $this->assertTrue($this->has($officer, 'calendar_item', 'calendar_item_id', $this->itemOfficer));
        $local = $this->entries($path, ['key' => self::KEY, 'actor' => $this->local]);
        $this->assertTrue($this->has($local, 'calendar_item', 'calendar_item_id', $this->itemLocals));
        $this->assertFalse($this->has($local, 'calendar_item', 'calendar_item_id', $this->itemOfficer));
        $stranger = $this->entries($path, ['key' => self::KEY, 'actor' => $this->stranger]);
        $this->assertFalse($this->has($stranger, 'calendar_item', 'calendar_item_id', $this->itemLocals));
    }

    public function testKingdomCalendarHeadersAndErrors(): void
    {
        $path = '/v2/kingdoms/' . $this->kingdom . '/calendar';
        $r = $this->call('GET', $path, ['key' => self::KEY, 'query' => ['from' => $this->from, 'to' => $this->to]]);
        $this->assertSame('no-store', $this->header($r, 'Cache-Control'), 'a viewer-dependent feed is never shared-cached');
        $this->assertProblem($this->call('GET', '/v2/kingdoms/2147000000/calendar', ['key' => self::KEY, 'query' => ['from' => $this->from, 'to' => $this->to]]), 404, 'not_found');
        $this->assertProblem($this->call('GET', $path, ['key' => self::KEY, 'query' => ['from' => $this->to, 'to' => $this->from]]), 422, 'validation_failed');
    }

    public function testKingdomCalendarBoundary(): void
    {
        $this->assertBoundary('listKingdomCalendar', ['kingdom_id' => $this->kingdom]);
    }

    // ---- /parks/{id}/calendar ----

    public function testParkCalendarIsTheKingdomFeedFilteredToThePark(): void
    {
        $path = '/v2/parks/' . $this->park . '/calendar';
        $r = $this->entries($path, ['key' => self::KEY]);
        $this->assertTrue($this->has($r, 'event', 'event_id', $this->eventP));
        $this->assertFalse($this->has($r, 'event', 'event_id', $this->eventK), 'a kingdom-level event is not the park\'s');
        $this->assertFalse($this->has($r, 'calendar_item', 'calendar_item_id', $this->itemPublic));
        $this->assertFalse($this->has($r, 'calendar_item', 'calendar_item_id', $this->itemOfficer), 'officer-only, anonymous caller');
        $this->assertNotEmpty(array_filter($r, fn ($e) => $e['kind'] === 'park_day'));
        foreach ($r as $e) {
            $this->assertSame($this->park, $e['park_id']);
        }
        $officer = $this->entries($path, ['key' => self::KEY, 'actor' => $this->officer]);
        $this->assertTrue($this->has($officer, 'calendar_item', 'calendar_item_id', $this->itemOfficer));
        $local = $this->entries($path, ['key' => self::KEY, 'actor' => $this->local]);
        $this->assertTrue($this->has($local, 'calendar_item', 'calendar_item_id', $this->itemLocals));
    }

    public function testParkCalendarOtherParkAndUnknown(): void
    {
        $r = $this->entries('/v2/parks/' . $this->farPark . '/calendar', ['key' => self::KEY]);
        $this->assertFalse($this->has($r, 'event', 'event_id', $this->eventP));
        $this->assertProblem($this->call('GET', '/v2/parks/2147000000/calendar', ['key' => self::KEY, 'query' => ['from' => $this->from, 'to' => $this->to]]), 404, 'not_found');
    }

    public function testParkCalendarBoundary(): void
    {
        $this->assertBoundary('listParkCalendar', ['park_id' => $this->park]);
    }

    // ---- /kingdoms/{id}/events.ics ----

    private function ics(array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', '/v2/kingdoms/' . $this->kingdom . '/events.ics', $opts + ['key' => self::KEY]);
    }

    private function body(\Ork\Api\Kernel\Response $r): string
    {
        ob_start();
        ($r->emit)();
        return (string) ob_get_clean();
    }

    public function testIcsListsPublishedEventsOnly(): void
    {
        $r = $this->ics();
        $this->assertSame(200, $r->status);
        $this->assertStringStartsWith('text/calendar', $this->header($r, 'Content-Type'));
        $body = $this->body($r);
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\n", $body);
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $body);
        $this->assertStringContainsString("UID:event-{$this->eventK}-", $body);
        $this->assertStringContainsString("UID:event-{$this->eventP}-", $body);
        $this->assertStringNotContainsString("UID:event-{$this->eventF}-", $body, 'another kingdom');
        $this->assertStringNotContainsString("UID:event-{$this->draft}-", $body, 'a draft is never listed');
        $this->assertStringNotContainsString('Draft', $body);
    }

    public function testIcsNeverListsADraftEvenToItsCreator(): void
    {
        $body = $this->body($this->ics(['actor' => $this->creator]));
        $this->assertStringNotContainsString("UID:event-{$this->draft}-", $body);
        $this->assertStringContainsString("UID:event-{$this->eventK}-", $body);
    }

    public function testIcsEscapesTextAndFoldsLines(): void
    {
        $body = $this->body($this->ics());
        // description "<b>Fun</b>; bring, things\nline two": tags stripped, ; and , escaped, newline as \n
        $this->assertStringContainsString('DESCRIPTION:Fun\\; bring\\, things\\nline two', $body);
        $this->assertStringContainsString('LOCATION:1 Main St\\, Town\\, ST\\, 12345\\, US', $body);
        foreach (explode("\r\n", $body) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line), 'a content line is at most 75 octets');
            $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $line);
        }
        // a long, multi-byte name folds without splitting a character and unfolds back to the original
        $long = rtrim(str_repeat('Ünï;cødé, ', 6));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event SET name = ? WHERE event_id = ?')->execute([$long, $this->eventK]);
        $folded = $this->body($this->ics());
        $this->assertTrue(mb_check_encoding($folded, 'UTF-8'), 'no UTF-8 sequence was split');
        $unfolded = str_replace("\r\n ", '', $folded);
        $this->assertStringContainsString('SUMMARY:' . str_replace([';', ','], ['\\;', '\\,'], $long), $unfolded);
        $this->assertStringContainsString("\r\n ", $folded);
    }

    public function testIcsEscapesNewlineAndSemicolonInTheSummaryAndLeavesTheUrlAlone(): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event SET name = ? WHERE event_id = ?')->execute(["Line one;\nLine two, end", $this->eventK]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event_calendardetail SET url = ? WHERE event_id = ?')->execute(["https://example.org/a,b;c?x=1\r\nEVIL:1", $this->eventK]);
        $body = $this->body($this->ics());
        $this->assertStringContainsString('SUMMARY:Line one\\;\\nLine two\\, end', $body);
        $this->assertStringContainsString("URL:https://example.org/a,b;c?x=1EVIL:1\r\n", $body, 'a URI is not escaped, and CR and LF are stripped');
        $this->assertStringNotContainsString("\r\nEVIL:1", $body);
    }

    public function testIcsTimesAreWallClockAndHaveAStableStamp(): void
    {
        $a = $this->body($this->ics());
        $this->assertMatchesRegularExpression('/DTSTART:\d{8}T100000\r\n/', $a);
        $this->assertMatchesRegularExpression('/DTEND:\d{8}T180000\r\n/', $a);
        $this->assertSame($a, $this->body($this->ics()), 'the feed is deterministic between edits');
    }

    public function testIcsEtagCacheAndNotModified(): void
    {
        $r = $this->ics();
        $this->assertSame('public, max-age=900', $this->header($r, 'Cache-Control'));
        $etag = $this->header($r, 'ETag');
        $this->assertNotSame('', $etag);
        $this->assertSame(304, $this->ics(['headers' => ['If-None-Match' => $etag]])->status);
        $this->assertSame('private, no-store', $this->header($this->ics(['actor' => $this->stranger]), 'Cache-Control'));
    }

    public function testIcsEtagChangesOnEditAndOnDeletion(): void
    {
        $etag = fn (): string => $this->header($this->ics(), 'ETag');
        $before = $etag();
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "event_calendardetail SET modified = '2031-01-01 00:00:00' WHERE event_id = ?")->execute([$this->eventK]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "event SET modified = '2031-01-01 00:00:00' WHERE event_id = ?")->execute([$this->eventK]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "event_calendardetail SET modified = '2031-01-01 00:00:00' WHERE event_id = ?")->execute([$this->eventP]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "event SET modified = '2031-01-01 00:00:00' WHERE event_id = ?")->execute([$this->eventP]);
        $edited = $etag();
        $this->assertNotSame($before, $edited, 'an edit changes the tag');

        // Delete the event that is NOT the newest modified: MAX(modified) is unchanged, only the count falls.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "event_calendardetail SET modified = '2030-01-01 00:00:00' WHERE event_id = ?")->execute([$this->eventP]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "event SET modified = '2030-01-01 00:00:00' WHERE event_id = ?")->execute([$this->eventP]);
        $beforeDelete = $etag();
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ?')->execute([$this->eventP]);
        $this->assertNotSame($beforeDelete, $etag(), 'a deletion changes the tag although MAX(modified) is unchanged');
    }

    public function testIcsEtagIgnoresDrafts(): void
    {
        $before = $this->header($this->ics(), 'ETag');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "event SET modified = '2036-01-01 00:00:00', name = 'edited draft' WHERE event_id = ?")->execute([$this->draft]);
        $this->assertSame($before, $this->header($this->ics(), 'ETag'), 'editing a draft does not move the published set');
        // Publishing it adds a row to the set.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "event SET status = 'published' WHERE event_id = ?")->execute([$this->draft]);
        $this->assertNotSame($before, $this->header($this->ics(), 'ETag'));
        $this->assertStringContainsString("UID:event-{$this->draft}-", $this->body($this->ics()));
    }

    public function testIcsUnknownKingdom(): void
    {
        $this->assertProblem($this->call('GET', '/v2/kingdoms/2147000000/events.ics', ['key' => self::KEY]), 404, 'not_found');
    }

    public function testIcsBoundary(): void
    {
        $this->assertBoundary('getKingdomEventsIcs', ['kingdom_id' => $this->kingdom]);
    }
}
