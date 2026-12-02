<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/EventScheduleWriteFixture.php';

/**
 * Phase 3 W-11: the event schedule and staff write routes through the real kernel and the compiled routes (run
 * `php tools/api-spec/build.php` first). W-11.1: schedule items (POST, PATCH, DELETE). W-11.2: batches, copies, staff.
 *
 * The world is EventScheduleWriteFixture (the Events read world plus one player per staff capability). Items the API
 * creates sit on the fixture's occurrences and go with them when the fixture cleans up.
 */
final class EventScheduleWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['events:write']];

    private ApiFactsFixture $fx;
    private EventScheduleWriteFixture $s;
    private int $e;
    private int $occ;
    /** @var list<string> idempotency keys to remove */
    private array $idemKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->s = new EventScheduleWriteFixture($this->fx, $this->pdo);
        $this->e = $this->s->w->published;
        $this->occ = $this->s->w->publishedOcc;
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach ($this->idemKeys as $k) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $k)]);
            }
        }
        if (isset($this->s)) {
            $this->s->cleanupAudit();
        }
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx, $this->s);
        }
        parent::tearDown();
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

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

    private function idem(): array
    {
        $k = 'w11-' . bin2hex(random_bytes(8));
        $this->idemKeys[] = $k;
        return ['Idempotency-Key' => $k];
    }

    private function scheduleUrl(?int $occ = null, ?int $event = null): string
    {
        return '/v2/events/' . ($event ?? $this->e) . '/occurrences/' . ($occ ?? $this->occ) . '/schedule';
    }

    /** A valid item body inside the fixture occurrence's window (2026-12-12). */
    private function itemBody(array $over = []): array
    {
        return $over + ['title' => "{$this->s->w->tag} item", 'start' => '2026-12-12T12:00:00', 'end' => '2026-12-12T13:00:00', 'category' => 'Court'];
    }

    /** @return array<string,mixed>|null the stored item */
    private function row(int $item): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'event_schedule WHERE event_schedule_id = ?');
        $st->execute([$item]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    /** Items on an occurrence (the fixture's own occurrence, so the count is ours alone). */
    private function itemCount(?int $occ = null): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_schedule WHERE event_calendardetail_id = ' . ($occ ?? $this->occ))->fetchColumn();
    }

    private function etagOf(int $item): string
    {
        return '"' . $this->row($item)['modified'] . '"';
    }

    private function create(?int $actor, array $body = [], ?int $occ = null): \Ork\Api\Kernel\Response
    {
        return $this->send('POST', $this->scheduleUrl($occ), $actor, $this->itemBody($body));
    }

    // ---- W-11.1: POST .../schedule --------------------------------------------------------------------------------

    public function testCreateItemBoundaryCases(): void
    {
        $before = $this->itemCount();
        $this->assertBoundary('createEventOccurrenceScheduleItem', ['event_id' => $this->e, 'occurrence_id' => $this->occ], $this->itemBody(['title' => $this->s->w->tag . ' boundary']));
        $this->assertSame($before, $this->itemCount(), 'no boundary case reached the domain');
    }

    public function testAnEventOfficerAddsAnItemThatReadsBackLikeTheList(): void
    {
        $r = $this->create($this->s->creator, ['location' => 'Main field', 'description' => 'Be there.']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertMatchesSchema($r, 'EventScheduleItem');
        $this->assertSame("/api/v2/events/{$this->e}/occurrences/{$this->occ}/schedule/{$d['schedule_item_id']}", $this->header($r, 'Location'));
        $this->assertSame($d['etag'], $this->header($r, 'ETag'));
        $this->assertSame(['title' => "{$this->s->w->tag} item", 'start' => '2026-12-12T12:00:00', 'end' => '2026-12-12T13:00:00', 'location' => 'Main field', 'description' => 'Be there.', 'category' => 'Court'],
            array_intersect_key($d, array_flip(['title', 'start', 'end', 'location', 'description', 'category'])));
        $list = $this->json($this->call('GET', $this->scheduleUrl(), ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']]]))['data'];
        $this->assertContains($d, $list, 'the create body equals the list entry');
        $this->assertSame($this->occ, (int) $this->row($d['schedule_item_id'])['event_calendardetail_id']);
    }

    public function testAnInvalidItemIs422AndWritesNothing(): void
    {
        $before = $this->itemCount();
        $cases = [
            [['category' => 'Not a category'], 'body.category'],
            [['end' => '2026-12-12T11:00:00'], 'body.end'],
            [['start' => '2026-12-30T10:00:00', 'end' => '2026-12-30T11:00:00'], null],
            [['title' => '   '], 'body.title'],
            [['leads' => [['player_id' => 1], ['player_id' => 2]], 'secondary_category' => 'Nope'], 'body.secondary_category'],
        ];
        foreach ($cases as [$over, $field]) {
            $r = $this->create($this->s->creator, $over);
            $this->assertProblem($r, 422, 'validation_failed');
            if ($field !== null) {
                $this->assertContains($field, array_column($this->json($r)['errors'] ?? [], 'field'), (string) $r->body);
            }
        }
        $this->assertSame($before, $this->itemCount());
    }

    public function testMealFieldsAreDroppedForScheduleOnlyStaffAndKeptForFeastRights(): void
    {
        $meal = ['menu' => 'Roast boar', 'cost' => 4.5, 'dietary' => 'No nuts', 'allergens' => 'Pork'];
        $r = $this->create($this->s->sched, $meal + ['title' => 't1']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertNull($d['menu']);
        $this->assertNull($d['cost']);
        $this->assertNull($this->row($d['schedule_item_id'])['menu'], 'schedule-only staff: the meal fields are dropped, not refused');
        $r = $this->create($this->s->manager, $meal + ['title' => 't2', 'category' => 'Feast and Food']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $m = $this->json($r)['data'];
        $this->assertSame(['Roast boar', 4.5, 'No nuts', 'Pork'], [$m['menu'], $m['cost'], $m['dietary'], $m['allergens']]);
    }

    public function testFeastOnlyStaffAddFeastItemsOnly(): void
    {
        $before = $this->itemCount();
        $this->assertProblem($this->create($this->s->feast, ['title' => 'sneaky']), 403, 'forbidden');
        $this->assertSame($before, $this->itemCount());
        $r = $this->create($this->s->feast, ['title' => 'Supper', 'category' => 'Feast and Food', 'menu' => 'Stew']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame('Stew', $this->json($r)['data']['menu']);
        $r = $this->create($this->s->feast, ['title' => 'Sweets', 'category' => 'Other', 'secondary_category' => 'Feast and Food']);
        $this->assertSame(201, $r->status, (string) $r->body);
    }

    public function testCreateItemRefusesWhoHoldsNoScheduleCapabilityAndChangesNothing(): void
    {
        $before = $this->itemCount();
        foreach ([$this->s->w->stranger, $this->s->w->farOfficer, $this->s->attend, $this->s->w->scheduleStaff, $this->s->target] as $actor) {
            $this->assertProblem($this->create($actor), 403, 'forbidden');
        }
        $this->assertSame($before, $this->itemCount());
        // an occurrence of another event is not this event's: 404 for everyone, the officer included
        $this->assertProblem($this->send('POST', $this->scheduleUrl($this->s->w->farOcc), $this->s->creator, $this->itemBody()), 404, 'not_found');
    }

    public function testCreateItemReplaysWithTheSameIdempotencyKey(): void
    {
        $h = $this->idem();
        $before = $this->itemCount();
        $first = $this->send('POST', $this->scheduleUrl(), $this->s->creator, $this->itemBody(['title' => 'once']), null, $h);
        $this->assertSame(201, $first->status, (string) $first->body);
        $again = $this->send('POST', $this->scheduleUrl(), $this->s->creator, $this->itemBody(['title' => 'once']), null, $h);
        $this->assertSame(201, $again->status);
        $this->assertSame('true', $this->header($again, 'Idempotent-Replayed'));
        $this->assertSame($this->json($first)['data'], $this->json($again)['data']);
        $this->assertSame($before + 1, $this->itemCount());
        $this->assertProblem($this->send('POST', $this->scheduleUrl(), $this->s->creator, $this->itemBody(['title' => 'other']), null, $h), 422, 'idempotency_key_reuse');
    }

    public function testCreateItemWithLeadsStoresThemAndAnEmptyListMeansNone(): void
    {
        $r = $this->create($this->s->creator, ['leads' => [['player_id' => $this->s->target]]]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame([[ 'player_id' => $this->s->target, 'persona' => "{$this->s->w->tag} Target", 'auto' => false]], $this->json($r)['data']['leads']);
        $r = $this->create($this->s->creator, ['title' => 'no leads', 'leads' => []]);
        $this->assertSame([], $this->json($r)['data']['leads']);
    }

    // ---- W-11.1: PATCH .../schedule/{schedule_item_id} --------------------------------------------------------------

    public function testUpdateItemBoundaryCases(): void
    {
        $item = $this->s->item("{$this->s->w->tag} bd");
        $this->assertBoundary('updateEventOccurrenceScheduleItem', ['event_id' => $this->e, 'occurrence_id' => $this->occ, 'schedule_item_id' => $item], ['location' => 'x'], null, ['If-Match' => $this->etagOf($item)]);
        $this->assertSame('Field', $this->row($item)['location']);
    }

    public function testPatchMergesAndTheEtagMoves(): void
    {
        $item = $this->s->item("{$this->s->w->tag} merge", 'Court');
        $etag = $this->etagOf($item);
        $r = $this->send('PATCH', $this->scheduleUrl() . "/$item", $this->s->sched, ['location' => 'Hall B', 'description' => null], null, ['If-Match' => $etag]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertMatchesSchema($r, 'EventScheduleItem');
        $this->assertSame('Hall B', $d['location']);
        $this->assertNull($d['description'], 'null clears');
        $this->assertSame("{$this->s->w->tag} merge", $d['title'], 'what was not sent is unchanged');
        $this->assertSame('Court', $d['category']);
        $this->assertSame('2026-12-12T10:00:00', $d['start']);
        $this->assertNotSame($etag, $d['etag']);
        $this->assertSame($d['etag'], $this->header($r, 'ETag'));
        $this->assertSame($d['etag'], $this->etagOf($item));
        $list = $this->json($this->call('GET', $this->scheduleUrl(), ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']]]))['data'];
        $this->assertContains($d, $list, 'the PATCH body equals the list entry');
    }

    public function testPatchWithAStaleIfMatchIs412AndChangesNothing(): void
    {
        $item = $this->s->item("{$this->s->w->tag} stale");
        $old = $this->etagOf($item);
        $first = $this->send('PATCH', $this->scheduleUrl() . "/$item", $this->s->creator, ['location' => 'First'], null, ['If-Match' => $old]);
        $this->assertSame(200, $first->status, (string) $first->body);
        $r = $this->send('PATCH', $this->scheduleUrl() . "/$item", $this->s->creator, ['location' => 'Second'], null, ['If-Match' => $old]);
        $this->assertProblem($r, 412, 'stale_resource');
        $this->assertSame('First', $this->row($item)['location']);
        // missing is 428, a weak tag never matches
        $this->assertProblem($this->send('PATCH', $this->scheduleUrl() . "/$item", $this->s->creator, ['location' => 'Third']), 428, 'precondition_required');
        $this->assertProblem($this->send('PATCH', $this->scheduleUrl() . "/$item", $this->s->creator, ['location' => 'Third'], null, ['If-Match' => 'W/' . $this->etagOf($item)]), 412, 'stale_resource');
        $this->assertSame('First', $this->row($item)['location']);
        // `*` matches the current version
        $this->assertSame(200, $this->send('PATCH', $this->scheduleUrl() . "/$item", $this->s->creator, ['location' => 'Star'], null, ['If-Match' => '*'])->status);
        $this->assertSame('Star', $this->row($item)['location']);
    }

    /** The domain's own `Seen` check (P3-16): a version that moved between the pre-read and the write is reported, not applied. */
    public function testTheDomainSeenCheckIsReportedAsStale(): void
    {
        $item = $this->s->item("{$this->s->w->tag} seen");
        $token = $this->sessions->seedSession($this->s->creator);
        $data = new ApiDataEventSchedule();
        $r = $data->update_item($token, $this->e, $this->occ, $item, ['location' => 'Lost'], '2020-01-01 00:00:00');
        $this->assertSame(4, $r['Status']);
        $this->assertTrue($r['Stale'] ?? false, json_encode($r));
        $this->assertSame('Field', $this->row($item)['location']);
    }

    public function testPatchRefusalsChangeNothing(): void
    {
        $item = $this->s->item("{$this->s->w->tag} refuse", 'Court');
        $h = ['If-Match' => $this->etagOf($item)];
        foreach ([$this->s->w->stranger, $this->s->w->farOfficer, $this->s->attend] as $actor) {
            $this->assertProblem($this->send('PATCH', $this->scheduleUrl() . "/$item", $actor, ['location' => 'Hacked'], null, $h), 403, 'forbidden');
        }
        // feast-only staff may not touch a non-feast item
        $this->assertProblem($this->send('PATCH', $this->scheduleUrl() . "/$item", $this->s->feast, ['location' => 'Hacked'], null, $h), 403, 'forbidden');
        $this->assertSame('Field', $this->row($item)['location']);
        // a body that tries to set the version or the id is refused as an unknown property
        foreach (['etag', 'schedule_item_id', 'modified'] as $k) {
            $this->assertProblem($this->send('PATCH', $this->scheduleUrl() . "/$item", $this->s->creator, [$k => 'x'], null, $h), 422, 'validation_failed');
        }
        // title cannot be cleared; times must stay in order
        $this->assertProblem($this->send('PATCH', $this->scheduleUrl() . "/$item", $this->s->creator, ['title' => null], null, $h), 422, 'validation_failed');
        $this->assertProblem($this->send('PATCH', $this->scheduleUrl() . "/$item", $this->s->creator, ['end' => '2026-12-12T09:00:00'], null, $h), 422, 'validation_failed');
        $this->assertSame("{$this->s->w->tag} refuse", $this->row($item)['title']);
    }

    public function testFeastOnlyStaffChangeFeastItemsAndMustKeepThemFeast(): void
    {
        $feastItem = $this->s->item("{$this->s->w->tag} supper", 'Feast and Food');
        $h = ['If-Match' => $this->etagOf($feastItem)];
        $r = $this->send('PATCH', $this->scheduleUrl() . "/$feastItem", $this->s->feast, ['menu' => 'Stew', 'cost' => 3], null, $h);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertEquals(['Stew', 3.0], [$this->json($r)['data']['menu'], $this->json($r)['data']['cost']]);
        $r = $this->send('PATCH', $this->scheduleUrl() . "/$feastItem", $this->s->feast, ['category' => 'Court'], null, ['If-Match' => $this->etagOf($feastItem)]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('Feast and Food', $this->row($feastItem)['category']);
    }

    public function testPatchItemOfAnotherOccurrenceOrUnknownIsNotFound(): void
    {
        $item = $this->s->item("{$this->s->w->tag} elsewhere", 'Other', $this->s->w->kingdomOcc);
        $h = ['If-Match' => '"2026-01-01 00:00:00"'];
        $this->assertProblem($this->send('PATCH', $this->scheduleUrl() . "/$item", $this->s->creator, ['location' => 'x'], null, $h), 404, 'not_found');
        $this->assertProblem($this->send('PATCH', $this->scheduleUrl() . '/4294967290', $this->s->creator, ['location' => 'x'], null, $h), 404, 'not_found');
        $this->assertSame('Field', $this->row($item)['location']);
    }

    public function testPatchLeadsReplacesThem(): void
    {
        $item = $this->s->item("{$this->s->w->tag} leads");
        $r = $this->send('PATCH', $this->scheduleUrl() . "/$item", $this->s->creator, ['leads' => [['player_id' => $this->s->target]]], null, ['If-Match' => $this->etagOf($item)]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([$this->s->target], array_column($this->json($r)['data']['leads'], 'player_id'));
        $r = $this->send('PATCH', $this->scheduleUrl() . "/$item", $this->s->creator, ['leads' => []], null, ['If-Match' => $this->etagOf($item)]);
        $this->assertSame([], $this->json($r)['data']['leads']);
    }

    // ---- W-11.1: DELETE .../schedule/{schedule_item_id} -------------------------------------------------------------

    public function testDeleteItemBoundaryCases(): void
    {
        $item = $this->s->item("{$this->s->w->tag} dbd");
        $this->assertBoundary('deleteEventOccurrenceScheduleItem', ['event_id' => $this->e, 'occurrence_id' => $this->occ, 'schedule_item_id' => $item], null, null, ['If-Match' => $this->etagOf($item)]);
        $this->assertNotNull($this->row($item));
    }

    public function testDeleteNeedsTheCurrentVersion(): void
    {
        $item = $this->s->item("{$this->s->w->tag} del");
        $this->assertProblem($this->send('DELETE', $this->scheduleUrl() . "/$item", $this->s->creator), 428, 'precondition_required');
        $this->assertProblem($this->send('DELETE', $this->scheduleUrl() . "/$item", $this->s->creator, null, null, ['If-Match' => '"2020-01-01 00:00:00"']), 412, 'stale_resource');
        $this->assertNotNull($this->row($item), 'a stale delete removes nothing');
        $r = $this->send('DELETE', $this->scheduleUrl() . "/$item", $this->s->sched, null, null, ['If-Match' => $this->etagOf($item)]);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertNull($this->row($item));
        $this->assertProblem($this->send('DELETE', $this->scheduleUrl() . "/$item", $this->s->creator, null, null, ['If-Match' => '*']), 404, 'not_found');
    }

    public function testDeleteRefusalsRemoveNothing(): void
    {
        $item = $this->s->item("{$this->s->w->tag} keep", 'Court');
        $h = ['If-Match' => $this->etagOf($item)];
        foreach ([$this->s->w->stranger, $this->s->w->farOfficer, $this->s->attend, $this->s->feast] as $actor) {
            $this->assertProblem($this->send('DELETE', $this->scheduleUrl() . "/$item", $actor, null, null, $h), 403, 'forbidden');
        }
        $this->assertNotNull($this->row($item));
        $feastItem = $this->s->item("{$this->s->w->tag} feastdel", 'Feast and Food');
        $this->assertSame(204, $this->send('DELETE', $this->scheduleUrl() . "/$feastItem", $this->s->feast, null, null, ['If-Match' => $this->etagOf($feastItem)])->status);
        $this->assertNull($this->row($feastItem));
        // an item of another occurrence is 404 even for the officer
        $other = $this->s->item("{$this->s->w->tag} other", 'Other', $this->s->w->kingdomOcc);
        $this->assertProblem($this->send('DELETE', $this->scheduleUrl() . "/$other", $this->s->creator, null, null, ['If-Match' => '*']), 404, 'not_found');
        $this->assertNotNull($this->row($other));
    }

    // ---- hidden drafts and acting keys ----------------------------------------------------------------------------

    public function testAHiddenDraftIs404OnEveryScheduleWrite(): void
    {
        $e = $this->s->w->draft;
        $o = $this->s->w->draftOcc;
        $item = $this->s->w->draftItem;
        $h = ['If-Match' => $this->etagOf($item)];
        $before = $this->itemCount($o);
        foreach ([$this->s->w->stranger, $this->s->w->farOfficer, $this->s->attend] as $actor) {
            $this->assertProblem($this->send('POST', $this->scheduleUrl($o, $e), $actor, $this->itemBody(['start' => '2026-12-20T11:00:00', 'end' => '2026-12-20T12:00:00'])), 404, 'not_found');
            $this->assertProblem($this->send('PATCH', $this->scheduleUrl($o, $e) . "/$item", $actor, ['location' => 'x'], null, $h), 404, 'not_found');
            $this->assertProblem($this->send('DELETE', $this->scheduleUrl($o, $e) . "/$item", $actor, null, null, $h), 404, 'not_found');
        }
        $this->assertSame($before, $this->itemCount($o));
        // staff of the draft may write to it
        $r = $this->send('POST', $this->scheduleUrl($o, $e), $this->s->w->scheduleStaff, $this->itemBody(['start' => '2026-12-20T11:00:00', 'end' => '2026-12-20T12:00:00']));
        $this->assertSame(201, $r->status, (string) $r->body);
    }

    public function testAnActingKeyWritesAsItsOwner(): void
    {
        $acting = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->s->sched];
        $r = $this->send('POST', $this->scheduleUrl(), null, $this->itemBody(['title' => 'acting']), $acting);
        $this->assertSame(201, $r->status, (string) $r->body);
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertSame($this->s->sched, (int) ($write[0]['actor_mundane_id'] ?? 0));
        $item = $this->json($r)['data']['schedule_item_id'];
        $p = $this->send('PATCH', $this->scheduleUrl() . "/$item", null, ['location' => 'By key'], $acting, ['If-Match' => $this->json($r)['data']['etag']]);
        $this->assertSame(200, $p->status, (string) $p->body);
        $d = $this->send('DELETE', $this->scheduleUrl() . "/$item", null, null, $acting, ['If-Match' => $this->json($p)['data']['etag']]);
        $this->assertSame(204, $d->status);
        // a key owned by a player without the capability is refused
        $actingNo = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->s->w->stranger];
        $before = $this->itemCount();
        $this->assertProblem($this->send('POST', $this->scheduleUrl(), null, $this->itemBody(), $actingNo), 403, 'forbidden');
        $this->assertSame($before, $this->itemCount());
    }

    public function testTheBatchCapMatchesTheDomain(): void
    {
        $this->assertSame(EventPlanning::ScheduleBatchMaxOps(), 200);
    }
}
