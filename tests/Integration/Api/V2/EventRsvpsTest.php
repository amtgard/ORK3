<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/EventsReadFixture.php';

/**
 * R-05.4 (P2-18): GET …/occurrences/{occurrence_id}/rsvps and …/dietary-summary. Run `php tools/api-spec/build.php` first.
 */
final class EventRsvpsTest extends ApiTestCase
{
    private const WRITE_KEY = ['key_type' => 'secret', 'scopes' => ['events:write']];

    private ApiFactsFixture $fx;
    private EventsReadFixture $w;
    private int $attendanceStaff;
    private int $feastStaff;
    /** @var list<int> mundane_dietary rows (no auto-increment key, so the fixture cannot track them) */
    private array $diets = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $w = $this->w = new EventsReadFixture($this->fx, $this->pdo);
        $this->attendanceStaff = $this->fx->player(['persona' => "{$w->tag} Gate", 'kingdom_id' => $w->kingdom, 'park_id' => $w->park]);
        $this->feastStaff = $this->fx->player(['persona' => "{$w->tag} Cook", 'kingdom_id' => $w->kingdom, 'park_id' => $w->park]);
        $w->staff($w->publishedOcc, $this->attendanceStaff, 'Gate', ['can_attendance' => 1]);
        $w->staff($w->publishedOcc, $this->feastStaff, 'Cook', ['can_feast' => 1]);

        $this->fx->updatePlayer($w->stranger, ['waivered' => 1]);
        $this->fx->updatePlayer($w->creator, ['waivered' => 0]);
        foreach ([[$w->stranger, 'going'], [$w->creator, 'going'], [$w->farOfficer, 'interested']] as [$p, $s]) {
            $this->fx->insert('event_rsvp', ['event_calendardetail_id' => $w->publishedOcc, 'mundane_id' => $p, 'status' => $s]);
        }
        $this->fx->insert('event_rsvp', ['event_calendardetail_id' => $w->draftOcc, 'mundane_id' => $w->stranger, 'status' => 'going']);
        $this->diet($w->stranger, ['is_anonymous' => 0, 'diet_vegetarian' => 1, 'allergen_peanuts' => 1, 'restrict_pork' => 1]);
        $this->diet($w->creator, ['is_anonymous' => 1, 'diet_vegan' => 1]);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            foreach ($this->diets as $id) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane_dietary WHERE mundane_id = ?')->execute([$id]);
            }
            $this->fx->cleanup();
            unset($this->fx, $this->w);
        }
        parent::tearDown();
    }

    private function diet(int $player, array $values): void
    {
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane_dietary WHERE mundane_id = ?')->execute([$player]);
        $cols = ['mundane_id' => $player] + $values;
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'mundane_dietary (`' . implode('`,`', array_keys($cols)) . '`) VALUES ('
            . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($cols));
        $this->diets[] = $player;
    }

    private function path(int $event, int $occ, string $tail): string
    {
        return "/v2/events/$event/occurrences/$occ/$tail";
    }

    public function testBoundaryCases(): void
    {
        $params = ['event_id' => $this->w->published, 'occurrence_id' => $this->w->publishedOcc];
        $this->assertBoundary('listEventOccurrenceRsvps', $params);
        $this->assertBoundary('listEventOccurrenceDietarySummary', $params);
    }

    // ---- rsvps -----------------------------------------------------------------------------------------------------

    public function testRsvpListForManagersAndAttendanceStaff(): void
    {
        $w = $this->w;
        foreach ([$w->eventOfficer, $this->attendanceStaff, $w->admin] as $actor) {
            $r = $this->call('GET', $this->path($w->published, $w->publishedOcc, 'rsvps'), ['key' => self::WRITE_KEY, 'actor' => $actor]);
            $this->assertSame(200, $r->status, "actor $actor: " . $r->body);
            $this->assertMatchesSchema($r, 'EventRsvp');
            $body = $this->json($r);
            $this->assertSame(3, $body['meta']['count']);
            $this->assertSame([$w->creator, $w->stranger, $w->farOfficer], array_column($body['data'], 'player_id')); // going by persona, then interested
            $byId = array_column($body['data'], null, 'player_id');
            $this->assertTrue($byId[$w->stranger]['waivered']);
            $this->assertFalse($byId[$w->creator]['waivered']);
            $this->assertSame('interested', $byId[$w->farOfficer]['status']);
            $this->assertSame($w->park, $byId[$w->creator]['park_id']);
            // Leak canary: per-person rows carry persona, never usernames or real names.
            foreach ($w->usernames as $u) {
                $this->assertStringNotContainsString($u, (string) $r->body);
            }
            $this->assertStringNotContainsString('Realsurname', (string) $r->body);
            $this->assertStringNotContainsString('evr@example.org', (string) $r->body);
        }
    }

    public function testRsvpListRefusals(): void
    {
        $w = $this->w;
        $path = $this->path($w->published, $w->publishedOcc, 'rsvps');
        foreach ([$w->stranger, $w->farOfficer, $this->feastStaff] as $actor) {
            $this->assertProblem($this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $actor]), 403, 'forbidden');
        }
        // Child id under the wrong event: 404 for a caller the event allows (P2-04).
        $this->assertProblem($this->call('GET', $this->path($w->kingdomEvent, $w->publishedOcc, 'rsvps'), ['key' => self::WRITE_KEY, 'actor' => $w->admin]), 404, 'not_found');
        $this->assertProblem($this->call('GET', $this->path($w->published, 2147000000, 'rsvps'), ['key' => self::WRITE_KEY, 'actor' => $w->admin]), 404, 'not_found');
        // Draft: a stranger is refused; the schedule-only staff member too (wrong capability); the creator's event officer may.
        $draft = $this->path($w->draft, $w->draftOcc, 'rsvps');
        // I3: a stranger may not see the draft, so the refusal is 404 like a missing or wrong-parent id; the schedule-only
        // staff member may see it, so their refusal stays 403 (no oracle: they know it exists).
        $this->assertProblem($this->call('GET', $draft, ['key' => self::WRITE_KEY, 'actor' => $w->stranger]), 404, 'not_found');
        $this->assertProblem($this->call('GET', $draft, ['key' => self::WRITE_KEY, 'actor' => $w->scheduleStaff]), 403, 'forbidden');
        $this->assertSame([$w->stranger], array_column($this->json($this->call('GET', $draft, ['key' => self::WRITE_KEY, 'actor' => $w->eventOfficer]))['data'], 'player_id'));
    }

    // ---- dietary summary -------------------------------------------------------------------------------------------

    private function dietary(int $actor): array
    {
        $r = $this->call('GET', $this->path($this->w->published, $this->w->publishedOcc, 'dietary-summary'), ['key' => self::WRITE_KEY, 'actor' => $actor]);
        $this->assertSame(200, $r->status, "actor $actor: " . $r->body);
        $this->assertMatchesSchema($r, 'EventDietarySummary');
        return $this->json($r);
    }

    public function testDietarySummaryListsNamedRowsOnly(): void
    {
        $w = $this->w;
        foreach ([$this->feastStaff, $w->eventOfficer, $w->admin] as $actor) {
            $b = $this->dietary($actor);
            // Only the stranger is named (prefs recorded, not anonymous); the creator chose anonymity.
            $this->assertSame([$w->stranger], array_column($b['data'], 'player_id'));
            $this->assertSame(1, $b['meta']['count']);
            $named = $b['data'][0];
            $this->assertSame($w->tag . ' Stranger', $named['persona']);
            $this->assertSame(['vegetarian'], $named['diets']);
            $this->assertSame(['pork'], $named['restrictions']);
            $this->assertSame([['name' => 'peanuts', 'severity' => 'mild']], $named['allergens']);
            $this->assertStringNotContainsString($w->tag . ' Creator', (string) json_encode($b));
        }
    }

    /** C2: severity 2 is severe, not dropped. */
    public function testSevereAllergiesAreKept(): void
    {
        $w = $this->w;
        $this->diet($w->stranger, ['is_anonymous' => 0, 'allergen_peanuts' => 2, 'allergen_milk' => 1]);
        $named = $this->dietary($w->eventOfficer)['data'][0];
        $this->assertSame([['name' => 'milk', 'severity' => 'mild'], ['name' => 'peanuts', 'severity' => 'severe']], $named['allergens']);
    }

    /** I1: anonymous attendees appear only as counts in meta; nothing about them is in the items or their order. */
    public function testAnonymousAttendeesAreAggregatedInMeta(): void
    {
        $w = $this->w;
        $a = $this->fx->player(['persona' => "{$w->tag} Aaron", 'kingdom_id' => $w->kingdom, 'park_id' => $w->park]);
        $b = $this->fx->player(['persona' => "{$w->tag} Bethany", 'kingdom_id' => $w->kingdom, 'park_id' => $w->park]);
        $c = $this->fx->player(['persona' => "{$w->tag} Cyrus", 'kingdom_id' => $w->kingdom, 'park_id' => $w->park]);
        foreach ([$a, $b, $c] as $p) {
            $this->fx->insert('event_rsvp', ['event_calendardetail_id' => $w->publishedOcc, 'mundane_id' => $p, 'status' => 'going']);
        }
        // Bethany is anonymous AND checked in, with a severe allergy.
        $this->fx->insert('attendance', ['mundane_id' => $b, 'event_calendardetail_id' => $w->publishedOcc, 'event_id' => $w->published, 'park_id' => $w->park, 'kingdom_id' => $w->kingdom, 'date' => '2026-12-12', 'class_id' => 1, 'credits' => 1]);
        $this->diet($a, ['is_anonymous' => 0, 'diet_vegan' => 1]);
        $this->diet($b, ['is_anonymous' => 1, 'allergen_shellfish' => 2, 'diet_keto' => 1]);
        $this->diet($c, ['is_anonymous' => 0, 'no_restrictions' => 1]);

        $body = $this->dietary($w->eventOfficer);
        $this->assertSame([$a, $c, $w->stranger], array_column($body['data'], 'player_id')); // persona order of NAMED rows only
        foreach ($body['data'] as $row) {
            $this->assertFalse($row['checked_in']); // the only checked-in attendee is anonymous
        }
        $this->assertStringNotContainsString('Bethany', (string) json_encode($body));
        $this->assertStringNotContainsString((string) $b, (string) json_encode($body['data']));

        $anon = $body['meta']['anonymous'];
        // The creator (anonymous, vegan) and Bethany (anonymous, keto, severe shellfish).
        $this->assertSame(2, $anon['count']);
        $this->assertSame(1, $anon['diets']['vegan']);
        $this->assertSame(1, $anon['diets']['keto']);
        $this->assertSame(['mild' => 0, 'severe' => 1], $anon['allergens']['shellfish']);
        $this->assertSame(0, $anon['no_restrictions']);
        $this->assertSame(0, $body['meta']['no_preferences']); // everyone going has a dietary row
    }

    public function testDietarySummaryRefusals(): void
    {
        $w = $this->w;
        $path = $this->path($w->published, $w->publishedOcc, 'dietary-summary');
        foreach ([$w->stranger, $this->attendanceStaff] as $actor) {
            $this->assertProblem($this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $actor]), 403, 'forbidden');
        }
        // I2: schedule-only staff are not in the website's CanManageFeast set.
        $sched = $this->fx->player(['persona' => "{$w->tag} SchedOnly", 'kingdom_id' => $w->kingdom, 'park_id' => $w->park]);
        $w->staff($w->publishedOcc, $sched, 'Schedule', ['can_schedule' => 1]);
        $this->assertProblem($this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $sched]), 403, 'forbidden');
        $this->assertProblem($this->call('GET', $this->path($w->draft, $w->draftOcc, 'dietary-summary'), ['key' => self::WRITE_KEY, 'actor' => $w->scheduleStaff]), 403, 'forbidden');

        $this->assertProblem($this->call('GET', $this->path($w->kingdomEvent, $w->publishedOcc, 'dietary-summary'), ['key' => self::WRITE_KEY, 'actor' => $w->admin]), 404, 'not_found');
        $this->assertProblem($this->call('GET', $this->path($w->draft, $w->draftOcc, 'dietary-summary'), ['key' => self::WRITE_KEY, 'actor' => $w->stranger]), 404, 'not_found');
    }

    /** I3: on every event.cap route a stranger cannot tell a hidden draft occurrence from a missing or misplaced one. */
    public function testEventCapRoutesAnswerHiddenDraftsLikeMissingRows(): void
    {
        $w = $this->w;
        $opts = ['key' => self::WRITE_KEY, 'actor' => $w->stranger];
        foreach (['rsvps', 'dietary-summary', 'schedule/copy-sources'] as $tail) {
            $draft = $this->call('GET', $this->path($w->draft, $w->draftOcc, $tail), $opts);
            $unknown = $this->call('GET', $this->path(2147000000, 2147000000, $tail), $opts);
            $wrongParent = $this->call('GET', $this->path($w->published, $w->draftOcc, $tail), $opts);
            $this->assertProblem($draft, 404, 'not_found');
            $this->assertProblem($unknown, 404, 'not_found');
            $this->assertProblem($wrongParent, 404, 'not_found');
            $this->assertSame(404, $this->call('GET', "/v2/occurrences/{$w->draftOcc}", $opts)->status);
            // A published event's occurrence the stranger may not manage stays 403.
            $this->assertProblem($this->call('GET', $this->path($w->published, $w->publishedOcc, $tail), $opts), 403, 'forbidden');
        }
    }
}
