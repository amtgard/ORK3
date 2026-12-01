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
        $this->assertProblem($this->call('GET', $draft, ['key' => self::WRITE_KEY, 'actor' => $w->stranger]), 403, 'forbidden');
        $this->assertProblem($this->call('GET', $draft, ['key' => self::WRITE_KEY, 'actor' => $w->scheduleStaff]), 403, 'forbidden');
        $this->assertSame([$w->stranger], array_column($this->json($this->call('GET', $draft, ['key' => self::WRITE_KEY, 'actor' => $w->eventOfficer]))['data'], 'player_id'));
    }

    // ---- dietary summary -------------------------------------------------------------------------------------------

    public function testDietarySummaryDropsAnonymousIdentity(): void
    {
        $w = $this->w;
        foreach ([$this->feastStaff, $w->eventOfficer] as $actor) {
            $r = $this->call('GET', $this->path($w->published, $w->publishedOcc, 'dietary-summary'), ['key' => self::WRITE_KEY, 'actor' => $actor]);
            $this->assertSame(200, $r->status, "actor $actor: " . $r->body);
            $this->assertMatchesSchema($r, 'EventDietarySummary');
            $rows = $this->json($r)['data'];
            $this->assertSame(2, $this->json($r)['meta']['count']); // the two going; interested RSVPs are not counted
            $named = array_values(array_filter($rows, fn ($x) => $x['player_id'] === $w->stranger))[0];
            $this->assertSame(['vegetarian'], $named['diets']);
            $this->assertSame(['pork'], $named['restrictions']);
            $this->assertSame(['peanuts'], $named['allergens']);
            $this->assertFalse($named['anonymous']);
            $anon = array_values(array_filter($rows, fn ($x) => $x['anonymous']))[0];
            $this->assertNull($anon['player_id']);
            $this->assertNull($anon['persona']);
            $this->assertSame(['vegan'], $anon['diets']);
            $this->assertStringNotContainsString($w->tag . ' Creator', (string) $r->body);
            $this->assertStringNotContainsString((string) $w->creator . ',', (string) $r->body);
        }
    }

    public function testDietarySummaryRefusals(): void
    {
        $w = $this->w;
        $path = $this->path($w->published, $w->publishedOcc, 'dietary-summary');
        foreach ([$w->stranger, $this->attendanceStaff] as $actor) {
            $this->assertProblem($this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $actor]), 403, 'forbidden');
        }
        $this->assertProblem($this->call('GET', $this->path($w->kingdomEvent, $w->publishedOcc, 'dietary-summary'), ['key' => self::WRITE_KEY, 'actor' => $w->admin]), 404, 'not_found');
        $this->assertProblem($this->call('GET', $this->path($w->draft, $w->draftOcc, 'dietary-summary'), ['key' => self::WRITE_KEY, 'actor' => $w->stranger]), 403, 'forbidden');
    }
}
