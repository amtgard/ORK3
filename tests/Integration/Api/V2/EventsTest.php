<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/EventsReadFixture.php';

/**
 * Events and the event lists (GET /events, /events/{event_id},
 * /kingdoms/{kingdom_id}/event-templates) through the real kernel and compiled routes.
 * Run `php tools/api-spec/build.php` first. The draft fixture is EventsReadFixture::$draft.
 */
final class EventsTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read']];
    private const WRITE_KEY = ['key_type' => 'secret', 'scopes' => ['events:write']];
    private const EVENT_PUBLIC = ['event_id', 'name', 'kingdom_id', 'kingdom_name', 'park_id', 'park_name', 'unit_id', 'unit_name', 'heraldry_url'];

    private ApiFactsFixture $fx;
    private EventsReadFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->w = new EventsReadFixture($this->fx, $this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx, $this->w);
        }
        parent::tearDown();
    }

    private function ids(array $body): array
    {
        return array_column($body['data'], 'event_id');
    }

    private function assertKeys(array $expected, array $data): void
    {
        $keys = array_keys($data);
        sort($keys);
        sort($expected);
        $this->assertSame($expected, $keys);
    }

    // ---- boundary ------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('listEvents', []);
        $this->assertBoundary('getEvent', ['event_id' => $this->w->published]);
        $this->assertBoundary('listEvents', [], null, ['kingdom_id' => $this->w->kingdom]);
        $this->assertBoundary('listEvents', [], null, ['park_id' => $this->w->park]);
        $this->assertBoundary('listKingdomEventTemplates', ['kingdom_id' => $this->w->kingdom]);
    }

    // ---- GET /events -----------------------------------------------------------------------------------------------

    public function testListEventsIsPublishedOnlyNewestFirstAndNeedsNoKey(): void
    {
        $r = $this->call('GET', '/v2/events', ['query' => ['kingdom_id' => $this->w->kingdom]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EventSummary');
        $this->assertSame([$this->w->kingdomEvent, $this->w->published], $this->ids($this->json($r)));
        $this->assertStringNotContainsString('Secret Draft', (string) $r->body);

        // The draft's own creator and an admin do not see it in a list either.
        foreach ([$this->w->creator, $this->w->admin] as $actor) {
            $r = $this->call('GET', '/v2/events', ['key' => self::KEY, 'actor' => $actor, 'query' => ['kingdom_id' => $this->w->kingdom]]);
            $this->assertNotContains($this->w->draft, $this->ids($this->json($r)));
        }
    }

    public function testListEventsFilters(): void
    {
        $q = fn (array $query) => $this->ids($this->json($this->call('GET', '/v2/events', ['query' => $query])));
        $this->assertSame([$this->w->published], $q(['q' => $this->w->tag . ' Published']));
        $this->assertSame([$this->w->published], $q(['park_id' => $this->w->park]));
        $this->assertSame([$this->w->farEvent], $q(['q' => $this->w->tag, 'kingdom_id' => $this->w->farKingdom]));
        // Window: occurrences starting 2026-12-10..2026-12-13 -> only the published park event (the far one is the 14th).
        $this->assertSame([$this->w->published], $q(['q' => $this->w->tag, 'from' => '2026-12-10', 'to' => '2026-12-13']));
        $this->assertSame([$this->w->kingdomEvent], $q(['q' => $this->w->tag, 'from' => '2027-01-01']));
        // LIKE wildcards in q are literal.
        $this->assertSame([], $q(['q' => '%%' . $this->w->tag]));
    }

    public function testListEventsRejectsBadInput(): void
    {
        $r = $this->call('GET', '/v2/events', ['query' => ['from' => '2026-12-10', 'to' => '2026-12-01']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('query.to', array_column($this->json($r)['errors'], 'field'));
        $this->assertProblem($this->call('GET', '/v2/events', ['query' => ['from' => '12/10/2026']]), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/events', ['query' => ['q' => 'x']]), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/events', ['query' => ['kingdom_id' => 0]]), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/events', ['query' => ['limit' => 201]]), 422, 'validation_failed');
        // An unknown query key is ignored.
        $this->assertSame(200, $this->call('GET', '/v2/events', ['query' => ['kingdom_id' => $this->w->kingdom, 'zz' => 1]])->status);
    }

    public function testListEventsPagesByCursor(): void
    {
        $query = ['kingdom_id' => $this->w->kingdom, 'limit' => 1];
        $one = $this->json($this->call('GET', '/v2/events', ['query' => $query]));
        $this->assertSame([$this->w->kingdomEvent], $this->ids($one));
        $cursor = (string) $one['meta']['next_cursor'];
        $two = $this->json($this->call('GET', '/v2/events', ['query' => $query + ['cursor' => $cursor]]));
        $this->assertSame([$this->w->published], $this->ids($two));
        $this->assertNull($two['meta']['next_cursor'] ?? null);

        // Bound to its filters and operation, and signed.
        $this->assertProblem($this->call('GET', '/v2/events', ['query' => ['kingdom_id' => $this->w->farKingdom, 'cursor' => $cursor]]), 400, 'invalid_cursor');
        $this->assertProblem($this->call('GET', '/v2/events', ['query' => ['park_id' => $this->w->park, 'cursor' => $cursor]]), 400, 'invalid_cursor');
        $this->assertProblem($this->call('GET', '/v2/events', ['query' => $query + ['cursor' => substr($cursor, 0, -2) . 'AA']]), 400, 'invalid_cursor');
    }

    // ---- GET /events/{event_id} ------------------------------------------------------------------------------------

    public function testGetPublishedEventAnonymously(): void
    {
        $r = $this->call('GET', "/v2/events/{$this->w->published}");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Event');
        $d = $this->json($r)['data'];
        $this->assertKeys(self::EVENT_PUBLIC, $d);
        $this->assertSame($this->w->kingdom, $d['kingdom_id']);
        $this->assertSame($this->w->tag . 'Park', $d['park_name']);
        $this->assertNull($d['unit_id']);
        $this->assertNull($d['heraldry_url']);
        $this->assertSame('no-store', $this->header($r, 'Cache-Control'));
    }

    public function testCreatorIdIsForOfficersOfTheEvent(): void
    {
        $d = $this->json($this->call('GET', "/v2/events/{$this->w->published}", ['key' => self::KEY, 'actor' => $this->w->stranger]))['data'];
        $this->assertKeys(self::EVENT_PUBLIC, $d);
        $d = $this->json($this->call('GET', "/v2/events/{$this->w->published}", ['key' => self::KEY, 'actor' => $this->w->eventOfficer]))['data'];
        $this->assertSame($this->w->creator, $d['creator_player_id']);
        $d = $this->json($this->call('GET', "/v2/events/{$this->w->published}", ['key' => self::KEY, 'actor' => $this->w->farOfficer]))['data'];
        $this->assertArrayNotHasKey('creator_player_id', $d);
    }

    public function testDraftEventIs404ExceptForThoseWhoMayManageIt(): void
    {
        $path = "/v2/events/{$this->w->draft}";
        $this->assertProblem($this->call('GET', $path), 404, 'not_found');
        $this->assertProblem($this->call('GET', $path, ['key' => self::KEY]), 404, 'not_found');
        foreach ([$this->w->stranger, $this->w->farOfficer] as $actor) {
            $this->assertProblem($this->call('GET', $path, ['key' => self::KEY, 'actor' => $actor]), 404, 'not_found');
        }
        // Creator, event officer, staff with only the schedule flag on one occurrence, admin (IsDraftBlockedForViewer).
        foreach ([$this->w->creator, $this->w->eventOfficer, $this->w->scheduleStaff, $this->w->admin] as $actor) {
            $r = $this->call('GET', $path, ['key' => self::KEY, 'actor' => $actor]);
            $this->assertSame(200, $r->status, "actor $actor: " . $r->body);
            $this->assertSame($this->w->draft, $this->json($r)['data']['event_id']);
            $this->assertArrayNotHasKey('status', $this->json($r)['data']); // no draft flag
            $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'));
        }
    }

    public function testUnknownEventIs404(): void
    {
        $this->assertProblem($this->call('GET', '/v2/events/2147000000'), 404, 'not_found');
        $this->assertProblem($this->call('GET', '/v2/events/0'), 404, 'not_found');
        $this->assertProblem($this->call('GET', '/v2/events/abc'), 404, 'not_found');
    }

    public function testEventNeverLeaksPersonData(): void
    {
        $r = $this->call('GET', "/v2/events/{$this->w->published}", ['key' => self::KEY, 'actor' => $this->w->eventOfficer]);
        foreach ($this->w->usernames as $u) {
            $this->assertStringNotContainsString($u, (string) $r->body);
        }
        $this->assertStringNotContainsString('Realsurname', (string) $r->body);
        $this->assertStringNotContainsString('evr@example.org', (string) $r->body);
    }

    // ---- kingdom and park lists ----------------------------------------------------------------------------------

    public function testKingdomAndParkEventLists(): void
    {
        $k = $this->call('GET', '/v2/events', ['query' => ['kingdom_id' => $this->w->kingdom]]);
        $this->assertSame(200, $k->status, (string) $k->body);
        $this->assertMatchesSchema($k, 'EventSummary');
        $this->assertSame([$this->w->kingdomEvent, $this->w->published], $this->ids($this->json($k)));
        $this->assertNull($this->json($k)['data'][0]['park_id']);

        $p = $this->call('GET', '/v2/events', ['query' => ['park_id' => $this->w->park], 'key' => self::KEY, 'actor' => $this->w->creator]);
        $this->assertSame([$this->w->published], $this->ids($this->json($p)));

        $w = $this->json($this->call('GET', '/v2/events', ['query' => ['kingdom_id' => $this->w->kingdom, 'from' => '2027-01-01', 'to' => '2027-01-31']]));
        $this->assertSame([$this->w->kingdomEvent], $this->ids($w));

        $this->assertProblem($this->call('GET', '/v2/events', ['query' => ['kingdom_id' => 2147000000]]), 404, 'not_found');
        $this->assertProblem($this->call('GET', '/v2/events', ['query' => ['park_id' => 2147000000]]), 404, 'not_found');
        $this->assertProblem($this->call('GET', '/v2/events', ['query' => ['park_id' => $this->w->park, 'limit' => 0]]), 422, 'validation_failed');
    }

    // ---- GET /kingdoms/{kingdom_id}/event-templates ----------------------------------------------------------------

    public function testTemplatesAreFilteredRowByRow(): void
    {
        $path = "/v2/kingdoms/{$this->w->kingdom}/event-templates";
        $r = $this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $this->w->stranger]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EventSummary');
        $this->assertSame([$this->w->kingdomEvent, $this->w->published], $this->ids($this->json($r))); // by name: "Kingdom..." < "Published..."
        $this->assertStringNotContainsString('Secret Draft', (string) $r->body);

        $mine = $this->ids($this->json($this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $this->w->creator])));
        $this->assertSame([$this->w->kingdomEvent, $this->w->published, $this->w->draft], $mine);
    }

    public function testTemplatesPageAndRefuse(): void
    {
        $path = "/v2/kingdoms/{$this->w->kingdom}/event-templates";
        $one = $this->json($this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $this->w->stranger, 'query' => ['limit' => 1]]));
        $this->assertSame([$this->w->kingdomEvent], $this->ids($one));
        $two = $this->json($this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $this->w->stranger, 'query' => ['limit' => 1, 'cursor' => $one['meta']['next_cursor']]]));
        $this->assertSame([$this->w->published], $this->ids($two));
        // Only the hidden draft remains after it, so the stranger's listing ends here (no empty third page).
        $this->assertNull($two['meta']['next_cursor'] ?? null);

        $this->assertProblem($this->call('GET', '/v2/kingdoms/2147000000/event-templates', ['key' => self::WRITE_KEY, 'actor' => $this->w->stranger]), 404, 'not_found');
        $this->assertProblem($this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $this->w->stranger, 'query' => ['cursor' => 'garbage']]), 400, 'invalid_cursor');
    }

    // ---- fix round 1 -----------------------------------------------------------------------------------------------

    /** The signed (not encrypted) cursor's plaintext. */
    private static function cursorText(string $cursor): string
    {
        $raw = (string) base64_decode(strtr($cursor, '-_', '+/'));
        return substr($raw, 0, -16);
    }

    /** C1: a template page never hands out a cursor built from a hidden draft, and pages fill with visible rows. */
    public function testTemplateCursorNeverCarriesAHiddenRowAndPagesFill(): void
    {
        $w = $this->w;
        $zulu = $w->event("{$w->tag} Zulu Tourney", $w->kingdom, $w->park, $w->creator, 'published'); // sorts after "Secret Draft"
        $path = "/v2/kingdoms/{$w->kingdom}/event-templates";
        $seen = [];
        $cursor = null;
        for ($i = 0; $i < 10; $i++) {
            $b = $this->json($this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $w->stranger, 'query' => ['limit' => 1] + ($cursor !== null ? ['cursor' => $cursor] : [])]));
            $cursor = $b['meta']['next_cursor'] ?? null;
            $this->assertCount(1, $b['data'], "page $i is empty while visible rows remain");
            $seen[] = $b['data'][0]['event_id'];
            if ($cursor === null) {
                break;
            }
            $text = self::cursorText($cursor);
            $this->assertStringNotContainsString('Secret Draft', $text);
            $this->assertStringNotContainsString((string) $w->draft, $text);
            $this->assertStringNotContainsString('"name"', $text, 'the cursor carries only the event id');
        }
        $this->assertSame([$w->kingdomEvent, $w->published, $zulu], $seen);

        // The creator pages through all four, the draft in its sorted place.
        $all = [];
        $cursor = null;
        for ($i = 0; $i < 10; $i++) {
            $b = $this->json($this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $w->creator, 'query' => ['limit' => 2] + ($cursor !== null ? ['cursor' => $cursor] : [])]));
            $all = [...$all, ...array_column($b['data'], 'event_id')];
            $cursor = $b['meta']['next_cursor'] ?? null;
            if ($cursor === null) {
                break;
            }
        }
        $this->assertSame([$w->kingdomEvent, $w->published, $w->draft, $zulu], $all);
    }

    /** Minor: a status of '' is a draft for the single route and the lists alike (the SQL predicate's reading). */
    public function testAnEmptyStatusIsADraftEverywhere(): void
    {
        $w = $this->w;
        $blank = $w->event("{$w->tag} Blank Status", $w->kingdom, $w->park, $w->creator, '');
        $this->assertProblem($this->call('GET', "/v2/events/$blank"), 404, 'not_found');
        $this->assertNotContains($blank, $this->ids($this->json($this->call('GET', '/v2/events', ['query' => ['kingdom_id' => $w->kingdom]]))));
        $this->assertSame(200, $this->call('GET', "/v2/events/$blank", ['key' => self::KEY, 'actor' => $w->creator])->status);
    }

    /** Reviewer gaps: an officer of another park of the same kingdom is a stranger; an admin on a key without admin:read still sees drafts (accepted). */
    public function testDraftVisibilityForOtherParkOfficerAndCappedAdmin(): void
    {
        $w = $this->w;
        $otherPark = $this->fx->insert('park', ['kingdom_id' => $w->kingdom, 'name' => "{$w->tag}Other", 'abbreviation' => 'EO', 'active' => 'Active']);
        $otherOfficer = $this->fx->player(['persona' => "{$w->tag} OtherParkOfficer", 'kingdom_id' => $w->kingdom, 'park_id' => $otherPark]);
        $this->fx->insert('authorization', ['mundane_id' => $otherOfficer, 'park_id' => $otherPark, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'create']);
        $this->assertProblem($this->call('GET', "/v2/events/{$w->draft}", ['key' => self::KEY, 'actor' => $otherOfficer]), 404, 'not_found');
        $this->assertNotContains('admin:read', self::KEY['scopes']);
        $this->assertSame(200, $this->call('GET', "/v2/events/{$w->draft}", ['key' => self::KEY, 'actor' => $w->admin])->status);
    }

    /** Re-review (2): a cursor whose anchor event was deleted is 400, not a silent end. */
    public function testTemplateCursorWithADeletedAnchorIs400(): void
    {
        $w = $this->w;
        $path = "/v2/kingdoms/{$w->kingdom}/event-templates";
        $one = $this->json($this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $w->stranger, 'query' => ['limit' => 1]]));
        $this->assertSame([$w->kingdomEvent], $this->ids($one));
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ?')->execute([$w->kingdomEvent]);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'event WHERE event_id = ?')->execute([$w->kingdomEvent]);
        $this->assertProblem($this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $w->stranger, 'query' => ['limit' => 1, 'cursor' => $one['meta']['next_cursor']]]), 400, 'invalid_cursor');
    }

    /** Re-review (3): the hidden-draft scan stops after 10 batches with a short page continued from its last returned row. */
    public function testTemplateScanIsCappedWithAShortPage(): void
    {
        $w = $this->w;
        for ($i = 1; $i <= 29; $i++) { // sort between "Kingdom Coronation" and "Published Melee"
            $w->event(sprintf('%s M Draft %02d', $w->tag, $i), $w->kingdom, $w->park, $w->creator, 'draft');
        }
        $path = "/v2/kingdoms/{$w->kingdom}/event-templates";
        $opts = ['key' => self::WRITE_KEY, 'actor' => $w->stranger];
        // limit 2 reads batches of 3: ten batches cover "Kingdom Coronation" and 29 drafts, then stop.
        $one = $this->json($this->call('GET', $path, $opts + ['query' => ['limit' => 2]]));
        $this->assertSame([$w->kingdomEvent], $this->ids($one));
        $this->assertNotNull($one['meta']['next_cursor']);
        $this->assertStringNotContainsString('Draft', self::cursorText($one['meta']['next_cursor']));
        $two = $this->json($this->call('GET', $path, $opts + ['query' => ['limit' => 2, 'cursor' => $one['meta']['next_cursor']]]));
        $this->assertSame([$w->published], $this->ids($two));

        for ($i = 30; $i <= 50; $i++) {
            $w->event(sprintf('%s M Draft %02d', $w->tag, $i), $w->kingdom, $w->park, $w->creator, 'draft');
        }
        // limit 1 stops after 20 rows, so one page finds only drafts: it is empty but still leads on to the rest.
        $seen = [];
        $sizes = [];
        $cursor = null;
        do {
            $page = $this->json($this->call('GET', $path, $opts + ['query' => ['limit' => 1] + ($cursor === null ? [] : ['cursor' => $cursor])]));
            $seen = array_merge($seen, $this->ids($page));
            $sizes[] = count($page['data']);
            $cursor = $page['meta']['next_cursor'];
        } while ($cursor !== null && count($sizes) < 20);
        $this->assertSame([$w->kingdomEvent, $w->published], $seen);
        $this->assertContains(0, $sizes);
    }
}
