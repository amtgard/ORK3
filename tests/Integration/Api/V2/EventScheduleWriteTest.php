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

    // ---- W-11.2: POST .../schedule/batches ----------------------------------------------------------------------------

    private function batchUrl(?int $occ = null): string
    {
        return $this->scheduleUrl($occ) . '/batches';
    }

    private function batch(?int $actor, array $ops, ?array $key = null, ?array $headers = null, ?int $occ = null): \Ork\Api\Kernel\Response
    {
        return $this->send('POST', $this->batchUrl($occ), $actor, ['ops' => $ops], $key, $headers ?? $this->idem());
    }

    private function addOp(string $title, array $over = [], string $ref = ''): array
    {
        return ['op' => 'add', 'client_ref' => $ref ?: $title, 'item' => $this->itemBody(['title' => $title] + $over)];
    }

    public function testBatchBoundaryCases(): void
    {
        $before = $this->itemCount();
        $this->assertBoundary('createEventOccurrenceScheduleBatch', ['event_id' => $this->e, 'occurrence_id' => $this->occ], ['ops' => [$this->addOp("{$this->s->w->tag} bb")]], null, $this->idem());
        $this->assertSame($before, $this->itemCount());
    }

    public function testABatchAddsUpdatesAndRemovesInOrder(): void
    {
        $upd = $this->s->item("{$this->s->w->tag} bupd", 'Court');
        $del = $this->s->item("{$this->s->w->tag} bdel");
        $r = $this->batch($this->s->sched, [
            $this->addOp('batch-new', ['location' => 'Gate'], 'n1'),
            ['op' => 'update', 'client_ref' => 'u1', 'schedule_item_id' => $upd, 'etag' => $this->etagOf($upd), 'changes' => ['location' => 'Hall C', 'description' => null]],
            ['op' => 'remove', 'client_ref' => 'r1', 'schedule_item_id' => $del],
        ]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'ScheduleBatchResult');
        $res = $this->json($r)['data']['results'];
        $this->assertSame(['add', 'update', 'remove'], array_column($res, 'op'));
        $this->assertSame(['n1', 'u1', 'r1'], array_column($res, 'client_ref'));
        $this->assertSame(['applied', 'applied', 'applied'], array_column($res, 'status'));
        $this->assertSame('Gate', $res[0]['item']['location']);
        $this->assertSame('Hall C', $res[1]['item']['location']);
        $this->assertNull($res[1]['item']['description']);
        $this->assertSame("{$this->s->w->tag} bupd", $res[1]['item']['title'], 'an update touches only what it sends');
        $this->assertNull($res[2]['item']);
        $this->assertSame($del, $res[2]['schedule_item_id']);
        $this->assertNull($this->row($del));
        $list = $this->json($this->call('GET', $this->scheduleUrl(), ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']]]))['data'];
        $this->assertContains($res[0]['item'], $list, 'a result item equals the list entry');
        $this->assertContains($res[1]['item'], $list);
    }

    public function testABatchIsAllOrNone(): void
    {
        $item = $this->s->item("{$this->s->w->tag} aon");
        $before = $this->itemCount();
        $r = $this->batch($this->s->creator, [
            $this->addOp('first'),
            ['op' => 'update', 'schedule_item_id' => $item, 'changes' => ['location' => 'Changed']],
            $this->addOp('outside', ['start' => '2026-12-30T10:00:00', 'end' => '2026-12-30T11:00:00']),
        ]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.ops[2]', array_column($this->json($r)['errors'] ?? [], 'field'), (string) $r->body);
        $this->assertSame($before, $this->itemCount(), 'nothing was added');
        $this->assertSame('Field', $this->row($item)['location'], 'nothing was changed');
    }

    public function testABatchUpdateWithAStaleEtagIsAConflictAndTheRestApplies(): void
    {
        $item = $this->s->item("{$this->s->w->tag} conf");
        $old = $this->etagOf($item);
        $this->assertSame(200, $this->send('PATCH', $this->scheduleUrl() . "/$item", $this->s->creator, ['location' => 'Other editor'], null, ['If-Match' => $old])->status);
        $r = $this->batch($this->s->creator, [
            ['op' => 'update', 'client_ref' => 'stale', 'schedule_item_id' => $item, 'etag' => $old, 'changes' => ['location' => 'Mine']],
            $this->addOp('still-added'),
        ]);
        $res = $this->json($r)['data']['results'];
        $this->assertSame(['conflict', 'applied'], array_column($res, 'status'));
        $this->assertSame('Other editor', $res[0]['item']['location'], 'the conflict shows the current version');
        $this->assertSame('Other editor', $this->row($item)['location']);
        // without an etag the update is applied unchecked
        $r = $this->batch($this->s->creator, [['op' => 'update', 'schedule_item_id' => $item, 'changes' => ['location' => 'Unchecked']]]);
        $this->assertSame('applied', $this->json($r)['data']['results'][0]['status']);
        $this->assertSame('Unchecked', $this->row($item)['location']);
        // a version that is not an etag is refused
        $this->assertProblem($this->batch($this->s->creator, [['op' => 'update', 'schedule_item_id' => $item, 'etag' => 'nonsense', 'changes' => ['location' => 'x']]]), 422, 'validation_failed');
    }

    public function testABatchUpdateOrRemoveOfAnItemThatIsGoneIsNotAnError(): void
    {
        $item = $this->s->item("{$this->s->w->tag} gone");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_schedule WHERE event_schedule_id = ' . $item);
        $r = $this->batch($this->s->creator, [
            ['op' => 'update', 'schedule_item_id' => $item, 'changes' => ['location' => 'x']],
            ['op' => 'remove', 'schedule_item_id' => $item],
        ]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['gone', 'gone'], array_column($this->json($r)['data']['results'], 'status'));
    }

    /** CL-P3B: an item of ANOTHER occurrence answers exactly like one that does not exist, so a batch is no existence oracle. */
    public function testABatchTreatsAnotherOccurrencesItemExactlyLikeAMissingOne(): void
    {
        $otherOcc = $this->s->w->occurrence($this->e, '2026-12-12 10:00:00', '2026-12-12 18:00:00');
        $foreign = $this->s->item("{$this->s->w->tag} foreign", 'Other', $otherOcc);
        $missing = $this->s->item("{$this->s->w->tag} missing");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_schedule WHERE event_schedule_id = ' . $missing);
        $mine = $this->s->item("{$this->s->w->tag} mine");
        $foreignRow = $this->row($foreign);

        $answer = function (int $id) use ($mine): array {
            $r = $this->batch($this->s->creator, [
                ['op' => 'update', 'client_ref' => 'u', 'schedule_item_id' => $id, 'changes' => ['location' => 'Probe']],
                $this->addOp('after-probe', [], 'a'),
                ['op' => 'remove', 'client_ref' => 'r', 'schedule_item_id' => $id],
                ['op' => 'update', 'client_ref' => 'm', 'schedule_item_id' => $mine, 'changes' => ['location' => 'Mine ' . $id]],
            ]);
            $this->assertSame(200, $r->status, (string) $r->body);
            $res = $this->json($r)['data']['results'];
            // the parts that legitimately differ: the probed id itself, the new item and the location written to $mine
            return [array_column($res, 'status'), array_column($res, 'client_ref'), array_column($res, 'op'), $res[0]['item'], $res[2]['item'],
                $res[0]['schedule_item_id'] === $id, $res[2]['schedule_item_id'] === $id];
        };
        $this->assertSame($answer($missing), $answer($foreign), 'a foreign id is indistinguishable from a missing one');
        $this->assertSame(['gone', 'applied', 'gone', 'applied'], $answer($foreign)[0]);
        $this->assertSame($foreignRow, $this->row($foreign), 'the other occurrence\'s item is untouched');
        $this->assertSame('Mine ' . $foreign, $this->row($mine)['location'], 'the rest of the batch applied');

        // a batch of foreign ids only, and a later refused change still names its own index
        $only = $this->batch($this->s->creator, [['op' => 'remove', 'schedule_item_id' => $foreign]]);
        $this->assertSame(200, $only->status, (string) $only->body);
        $this->assertSame(['gone'], array_column($this->json($only)['data']['results'], 'status'));
        $bad = $this->batch($this->s->creator, [
            ['op' => 'remove', 'schedule_item_id' => $foreign],
            $this->addOp('outside', ['start' => '2026-12-30T10:00:00', 'end' => '2026-12-30T11:00:00']),
        ]);
        $this->assertProblem($bad, 422, 'validation_failed');
        $this->assertSame(['body.ops[1]'], array_column($this->json($bad)['errors'], 'field'));
        $this->assertSame($foreignRow, $this->row($foreign));
    }

    public function testABatchRefusesAMalformedChange(): void
    {
        $before = $this->itemCount();
        foreach ([
            [['op' => 'add'], 'body.ops[0].item'],
            [['op' => 'remove'], 'body.ops[0].schedule_item_id'],
            [['op' => 'update', 'schedule_item_id' => 1], 'body.ops[0].changes'],
            [['op' => 'remove', 'schedule_item_id' => 1, 'item' => $this->itemBody()], 'body.ops[0].item'],
            [['op' => 'add', 'item' => $this->itemBody(), 'schedule_item_id' => 1], 'body.ops[0].schedule_item_id'],
            [['op' => 'add', 'item' => $this->itemBody(['category' => 'Nope'])], 'body.ops[0].item.category'],
            [['op' => 'add', 'item' => $this->itemBody(['end' => '2026-12-12T09:00:00'])], 'body.ops[0].item.end'],
        ] as [$op, $field]) {
            $r = $this->batch($this->s->creator, [$op]);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains($field, array_column($this->json($r)['errors'] ?? [], 'field'), (string) $r->body);
        }
        $this->assertProblem($this->batch($this->s->creator, []), 422, 'validation_failed');
        $this->assertSame($before, $this->itemCount());
    }

    /** The cap is the domain's ScheduleBatchMaxOps() as the schema's maxItems: 201 changes are refused before anything runs. */
    public function testTheBatchCapIsTheDomainsAndIsEnforced(): void
    {
        $this->assertSame(200, EventPlanning::ScheduleBatchMaxOps());
        $spec = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/orkservice/Api/spec/openapi.v2.json'), true);
        $this->assertSame(EventPlanning::ScheduleBatchMaxOps(), $spec['components']['schemas']['ScheduleBatchInput']['properties']['ops']['maxItems']);
        $before = $this->itemCount();
        $ops = array_fill(0, EventPlanning::ScheduleBatchMaxOps() + 1, $this->addOp('over'));
        $r = $this->batch($this->s->creator, $ops);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame($before, $this->itemCount());
    }

    public function testABatchReplaysWithTheSameIdempotencyKeyAndTheDomainTokenIsDerived(): void
    {
        $h = $this->idem();
        $before = $this->itemCount();
        $first = $this->batch($this->s->creator, [$this->addOp('replay')], null, $h);
        $this->assertSame(200, $first->status, (string) $first->body);
        $again = $this->batch($this->s->creator, [$this->addOp('replay')], null, $h);
        $this->assertSame('true', $this->header($again, 'Idempotent-Replayed'));
        $this->assertSame($this->json($first)['data'], $this->json($again)['data']);
        $this->assertSame($before + 1, $this->itemCount());
        // the domain's own token: derived (64 hex characters), never the raw header
        $tokens = $this->pdo->query('SELECT token FROM ' . DB_PREFIX . 'event_schedule_batch WHERE event_calendardetail_id = ' . $this->occ)->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(1, $tokens);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $tokens[0]);
        $this->assertNotSame($h['Idempotency-Key'], $tokens[0]);
        // the same token again (as after the kernel's stored response expired): the domain answers with its stored result and adds nothing
        $token = $this->sessions->seedSession($this->s->creator);
        $data = new ApiDataEventSchedule();
        $ops = [['op' => 'add', 'client_ref' => 'x', 'item' => ['title' => 'replay', 'start' => '2026-12-12 12:00:00', 'end' => '2026-12-12 13:00:00']]];
        $again = $data->apply_ops($token, $this->e, $this->occ, $ops, $tokens[0]);
        $this->assertSame(0, $again['Status'], json_encode($again));
        $this->assertSame($before + 1, $this->itemCount());
        // a different key is a different batch
        $this->assertSame(200, $this->batch($this->s->creator, [$this->addOp('replay')])->status);
        $this->assertSame($before + 2, $this->itemCount());
    }

    public function testBatchRefusesCallersWithoutTheScheduleCapabilityAndChangesNothing(): void
    {
        $item = $this->s->item("{$this->s->w->tag} bref");
        $before = $this->itemCount();
        foreach ([$this->s->w->stranger, $this->s->w->farOfficer, $this->s->attend, $this->s->feast, $this->s->target] as $actor) {
            $this->assertProblem($this->batch($actor, [$this->addOp('nope'), ['op' => 'remove', 'schedule_item_id' => $item]]), 403, 'forbidden');
        }
        $this->assertSame($before, $this->itemCount());
        $this->assertNotNull($this->row($item));
        $this->assertProblem($this->send('POST', $this->batchUrl($this->s->w->farOcc), $this->s->creator, ['ops' => [$this->addOp('x')]], null, $this->idem()), 404, 'not_found');
        // a hidden draft is 404 for a refused caller
        $this->assertProblem($this->send('POST', $this->scheduleUrl($this->s->w->draftOcc, $this->s->w->draft) . '/batches', $this->s->w->stranger, ['ops' => [$this->addOp('x')]], null, $this->idem()), 404, 'not_found');
    }

    public function testBatchMealFieldsAreDroppedForScheduleOnlyStaff(): void
    {
        $r = $this->batch($this->s->sched, [$this->addOp('meal', ['menu' => 'Boar', 'cost' => 9, 'category' => 'Feast and Food'])]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $item = $this->json($r)['data']['results'][0]['item'];
        $this->assertNull($item['menu']);
        $this->assertNull($item['cost']);
        $r = $this->batch($this->s->manager, [$this->addOp('meal2', ['menu' => 'Boar', 'cost' => 9, 'category' => 'Feast and Food'])]);
        $this->assertSame('Boar', $this->json($r)['data']['results'][0]['item']['menu']);
    }

    public function testAnActingKeyBatchesAsItsOwner(): void
    {
        $acting = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->s->sched];
        $r = $this->batch(null, [$this->addOp('acting-batch')], $acting);
        $this->assertSame(200, $r->status, (string) $r->body);
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertSame($this->s->sched, (int) ($write[0]['actor_mundane_id'] ?? 0));
        $actingNo = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->s->w->stranger];
        $before = $this->itemCount();
        $this->assertProblem($this->batch(null, [$this->addOp('acting-no')], $actingNo), 403, 'forbidden');
        $this->assertSame($before, $this->itemCount());
    }

    // ---- W-11.2: POST .../schedule/copies -----------------------------------------------------------------------------

    /** @return array{0:int,1:int} [a source occurrence of the published event with a plain and a feast item, an empty target occurrence] */
    private function copyWorld(): array
    {
        $source = $this->s->w->occurrence($this->e, '2026-11-28 10:00:00', '2026-11-28 18:00:00');
        $target = $this->s->w->occurrence($this->e, '2026-12-05 10:00:00', '2026-12-05 18:00:00');
        $a = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'event_schedule (event_calendardetail_id, title, start_time, end_time, location, description, category, secondary_category) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $a->execute([$source, 'Court copy', '2026-11-28 10:00:00', '2026-11-28 11:00:00', 'Field', '', 'Court', '']);
        $a->execute([$source, 'Supper copy', '2026-11-28 17:00:00', '2026-11-28 18:00:00', 'Hall', '', 'Feast and Food', '']);
        $this->s->w->staff($target, $this->s->sched, 'Herald', ['can_schedule' => 1]);
        $this->s->w->staff($target, $this->s->feast, 'Feastmaster', ['can_feast' => 1]);
        return [$source, $target];
    }

    private function copyUrl(int $occ): string
    {
        return $this->scheduleUrl($occ) . '/copies';
    }

    public function testCopyBoundaryCases(): void
    {
        [$source, $target] = $this->copyWorld();
        $this->assertBoundary('createEventOccurrenceScheduleCopy', ['event_id' => $this->e, 'occurrence_id' => $target], ['source_occurrence_id' => $source], null, $this->idem());
        $this->assertSame(0, $this->itemCount($target));
    }

    public function testACopyShiftsTheItemsAndReplaysOnce(): void
    {
        [$source, $target] = $this->copyWorld();
        $h = $this->idem();
        $r = $this->send('POST', $this->copyUrl($target), $this->s->creator, ['source_occurrence_id' => $source], null, $h);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'ScheduleCopyResult');
        $d = $this->json($r)['data'];
        $this->assertSame(0, $d['skipped_feast']);
        $this->assertSame(['Court copy', 'Supper copy'], array_column($d['items'], 'title'));
        $this->assertSame('2026-12-05T10:00:00', $d['items'][0]['start'], 'moved by the 7 days between the occurrences');
        $this->assertSame(2, $this->itemCount($target));
        $again = $this->send('POST', $this->copyUrl($target), $this->s->creator, ['source_occurrence_id' => $source], null, $h);
        $this->assertSame('true', $this->header($again, 'Idempotent-Replayed'));
        $this->assertSame(2, $this->itemCount($target), 'a replay copies nothing');
        $tokens = $this->pdo->query('SELECT token FROM ' . DB_PREFIX . 'event_schedule_batch WHERE event_calendardetail_id = ' . $target)->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(1, $tokens);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $tokens[0]);
    }

    public function testACopyBySchedulerSkipsFeastItemsAndCountsThem(): void
    {
        [$source, $target] = $this->copyWorld();
        $r = $this->send('POST', $this->copyUrl($target), $this->s->sched, ['source_occurrence_id' => $source], null, $this->idem());
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame(1, $d['skipped_feast']);
        $this->assertSame(['Court copy'], array_column($d['items'], 'title'));
        $this->assertSame(1, $this->itemCount($target));
    }

    public function testACopyRefusesAnOutsideSourceAndForeignCallersAndChangesNothing(): void
    {
        [$source, $target] = $this->copyWorld();
        // not one of the copy sources: the far event's occurrence
        $this->assertProblem($this->send('POST', $this->copyUrl($target), $this->s->creator, ['source_occurrence_id' => $this->s->w->farOcc], null, $this->idem()), 403, 'forbidden');
        foreach ([$this->s->w->stranger, $this->s->w->farOfficer, $this->s->attend, $this->s->feast] as $actor) {
            $this->assertProblem($this->send('POST', $this->copyUrl($target), $actor, ['source_occurrence_id' => $source], null, $this->idem()), 403, 'forbidden');
        }
        $this->assertSame(0, $this->itemCount($target));
        $this->assertProblem($this->send('POST', $this->copyUrl($target), $this->s->w->stranger, ['source_occurrence_id' => $source, 'zz' => 1], null, $this->idem()), 422, 'validation_failed');
        // an occurrence of another event is 404 on the path
        $this->assertProblem($this->send('POST', '/v2/events/' . $this->e . '/occurrences/' . $this->s->w->farOcc . '/schedule/copies', $this->s->creator, ['source_occurrence_id' => $source], null, $this->idem()), 404, 'not_found');
    }

    public function testAnActingKeyCopiesAsItsOwner(): void
    {
        [$source, $target] = $this->copyWorld();
        $acting = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->s->creator];
        $r = $this->send('POST', $this->copyUrl($target), null, ['source_occurrence_id' => $source], $acting, $this->idem());
        $this->assertSame(200, $r->status, (string) $r->body);
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertSame($this->s->creator, (int) ($write[0]['actor_mundane_id'] ?? 0));
        $actingNo = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->s->w->stranger];
        $this->assertProblem($this->send('POST', $this->copyUrl($target), null, ['source_occurrence_id' => $source], $actingNo, $this->idem()), 403, 'forbidden');
        $this->assertSame(2, $this->itemCount($target));
    }

    // ---- W-11.2: staff --------------------------------------------------------------------------------------------

    private function staffUrl(?int $occ = null, ?int $event = null): string
    {
        return '/v2/events/' . ($event ?? $this->e) . '/occurrences/' . ($occ ?? $this->occ) . '/staff';
    }

    /** @return list<array<string,mixed>> the staff rows of a player on an occurrence */
    private function staffRows(int $player, ?int $occ = null): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'event_staff WHERE event_calendardetail_id = ? AND mundane_id = ? ORDER BY event_staff_id');
        $st->execute([$occ ?? $this->occ, $player]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> the danger-audit rows of one call on the published event, newest first */
    private function dangerRows(string $call, ?int $event = null): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Event' AND entity_id = ? AND method_call = ? ORDER BY danger_audit_id DESC");
        $st->execute([$event ?? $this->e, $call]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private function addStaff(?int $actor, array $body = [], ?int $occ = null, ?int $event = null, ?array $key = null): \Ork\Api\Kernel\Response
    {
        return $this->send('POST', $this->staffUrl($occ, $event), $actor, $body + ['player_id' => $this->s->target, 'role' => 'Gate Marshal'], $key);
    }

    public function testStaffBoundaryCases(): void
    {
        $this->assertBoundary('createEventOccurrenceStaff', ['event_id' => $this->e, 'occurrence_id' => $this->occ], ['player_id' => $this->s->target, 'role' => 'Boundary']);
        $this->assertSame([], $this->staffRows($this->s->target));
        $this->assertBoundary('deleteEventOccurrenceStaff', ['event_id' => $this->e, 'occurrence_id' => $this->occ, 'staff_id' => $this->s->schedStaff]);
        $this->assertCount(1, $this->staffRows($this->s->sched));
    }

    public function testAnOfficerAddsStaffWhoReadBackAndTheAddIsAudited(): void
    {
        $r = $this->addStaff($this->s->creator, ['can_schedule' => true, 'can_feast' => true, 'lead_categories' => ['Feast and Food']]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EventStaffMember');
        $d = $this->json($r)['data'];
        $this->assertSame($this->s->target, $d['player_id']);
        $this->assertSame('Gate Marshal', $d['role']);
        $this->assertSame(['Feast and Food'], $d['lead_categories']);
        $this->assertSame([false, false, true, true], [$d['can_manage'], $d['can_attendance'], $d['can_schedule'], $d['can_feast']]);
        $this->assertSame("/api/v2/events/{$this->e}/occurrences/{$this->occ}/staff/{$d['staff_id']}", $this->header($r, 'Location'));
        $list = $this->json($this->call('GET', $this->staffUrl(), ['key' => self::KEY, 'actor' => $this->s->creator]))['data'];
        $this->assertContains($d, $list, 'the add body equals the list entry');
        // the website's audit shape (P3-18), the actor named by the token
        $rows = $this->dangerRows('EventStaff::Add');
        $this->assertCount(1, $rows);
        $this->assertSame($this->s->creator, (int) $rows[0]['by_whom_id']);
        $params = json_decode((string) $rows[0]['parameters'], true);
        $this->assertSame(['EventId' => $this->e, 'DetailId' => $this->occ, 'MundaneId' => $this->s->target, 'RoleName' => 'Gate Marshal', 'CanManage' => 0, 'CanAttendance' => 0, 'CanSchedule' => 1, 'CanFeast' => 1], $params);
        $this->assertSame('null', $rows[0]['prior_state']);
        $post = json_decode((string) $rows[0]['post_state'], true);
        $this->assertSame($d['staff_id'], $post['event_staff_id']);
        $this->assertSame(['Feast and Food'], $post['lead_categories']);
    }

    public function testAddingAnExistingStaffMemberReplacesTheEntryAndAuditsAnUpdate(): void
    {
        $first = $this->json($this->addStaff($this->s->creator, ['can_attendance' => true]))['data'];
        $r = $this->addStaff($this->s->creator, ['role' => 'Head Gate', 'can_schedule' => true]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame($first['staff_id'], $d['staff_id'], 'the same entry, not a second one');
        $this->assertSame('Head Gate', $d['role']);
        $this->assertSame([false, true], [$d['can_attendance'], $d['can_schedule']]);
        $this->assertCount(1, $this->staffRows($this->s->target));
        $rows = $this->dangerRows('EventStaff::Update');
        $this->assertCount(1, $rows);
        $prior = json_decode((string) $rows[0]['prior_state'], true);
        $this->assertSame([$first['staff_id'], 'Gate Marshal', 1], [$prior['event_staff_id'], $prior['role_name'], $prior['can_attendance']]);
        // lead categories are kept when the body does not send them, replaced when it does
        $this->addStaff($this->s->creator, ['lead_categories' => ['Court']]);
        $kept = $this->json($this->addStaff($this->s->creator, ['role' => 'Third']))['data'];
        $this->assertSame(['Court'], $kept['lead_categories']);
        $cleared = $this->json($this->addStaff($this->s->creator, ['lead_categories' => []]))['data'];
        $this->assertSame([], $cleared['lead_categories']);
    }

    public function testAManageStaffMemberMayGrantManageButOtherStaffMayNot(): void
    {
        $r = $this->addStaff($this->s->manager, ['can_manage' => true, 'role' => 'Deputy']);
        $this->assertSame(201, $r->status, (string) $r->body);
        $row = $this->staffRows($this->s->target)[0];
        $this->assertSame(1, (int) $row['can_manage'], 'website parity: a manage staff member grants manage');
        $this->assertCount(1, $this->dangerRows('EventStaff::Add'));
        $this->assertSame($this->s->manager, (int) $this->dangerRows('EventStaff::Add')[0]['by_whom_id']);
        // schedule, feast and attendance staff may not add staff
        $other = $this->s->w->stranger;
        foreach ([$this->s->sched, $this->s->feast, $this->s->attend, $other, $this->s->w->farOfficer] as $actor) {
            $this->assertProblem($this->addStaff($actor, ['player_id' => $other, 'role' => 'Sneak', 'can_manage' => true]), 403, 'forbidden');
        }
        $this->assertSame([], $this->staffRows($other));
        // the fixture's event officer is itself a manage staff member of the occurrence, so it may too
        $this->assertSame(201, $this->addStaff($this->s->w->eventOfficer, ['player_id' => $other, 'role' => 'Deputy'])->status);
    }

    public function testAddStaffValidatesAndWritesNothing(): void
    {
        foreach ([
            [['player_id' => 2147480000], 'body.player_id'],
            [['lead_categories' => ['Nope']], 'body.lead_categories[0]'],
            [['role' => '   '], 'body.role'],
        ] as [$over, $field]) {
            $r = $this->addStaff($this->s->creator, $over);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains($field, array_column($this->json($r)['errors'] ?? [], 'field'), (string) $r->body);
        }
        $this->assertSame([], $this->staffRows($this->s->target));
        $this->assertSame([], $this->dangerRows('EventStaff::Add'));
    }

    public function testStaffWritesOnAHiddenDraftAre404ForARefusedCaller(): void
    {
        $e = $this->s->w->draft;
        $o = $this->s->w->draftOcc;
        foreach ([$this->s->w->stranger, $this->s->w->farOfficer] as $actor) {
            $this->assertProblem($this->addStaff($actor, [], $o, $e), 404, 'not_found');
            $this->assertProblem($this->send('DELETE', $this->staffUrl($o, $e) . '/' . $this->s->w->draftStaff, $actor), 404, 'not_found');
        }
        $this->assertSame([], $this->staffRows($this->s->target, $o));
        $this->assertCount(1, $this->staffRows($this->s->w->scheduleStaff, $o));
        // the draft's schedule staff can see it but may not add staff
        $this->assertProblem($this->addStaff($this->s->w->scheduleStaff, [], $o, $e), 403, 'forbidden');
        // its event officer may
        $this->assertSame(403, $this->addStaff($this->s->w->eventOfficer, [], $o, $e)->status, 'an edit grant is not create authority; the officer is staff of the other occurrence only');
    }

    public function testDeleteStaffRemovesAndAuditsOnceAndAnUnknownOrForeignIdIs404(): void
    {
        $added = $this->json($this->addStaff($this->s->creator, ['can_schedule' => true]))['data'];
        $id = $added['staff_id'];
        foreach ([$this->s->w->stranger, $this->s->w->farOfficer, $this->s->attend, $this->s->sched, $this->s->feast] as $actor) {
            $this->assertProblem($this->send('DELETE', $this->staffUrl() . "/$id", $actor), 403, 'forbidden');
        }
        $this->assertCount(1, $this->staffRows($this->s->target), 'a refused caller removes nothing');
        // a staff id of another occurrence (the draft's) or an unknown one is 404, even for the officer, and removes nothing
        $this->assertProblem($this->send('DELETE', $this->staffUrl() . '/' . $this->s->w->draftStaff, $this->s->creator), 404, 'not_found');
        $this->assertProblem($this->send('DELETE', $this->staffUrl() . '/4294967290', $this->s->creator), 404, 'not_found');
        $this->assertCount(1, $this->staffRows($this->s->w->scheduleStaff, $this->s->w->draftOcc));
        $this->assertSame([], $this->dangerRows('EventStaff::Remove'));
        $r = $this->send('DELETE', $this->staffUrl() . "/$id", $this->s->creator);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame([], $this->staffRows($this->s->target));
        $rows = $this->dangerRows('EventStaff::Remove');
        $this->assertCount(1, $rows);
        $this->assertSame($this->s->creator, (int) $rows[0]['by_whom_id']);
        $this->assertSame(['EventId' => $this->e, 'DetailId' => $this->occ, 'StaffId' => $id], json_decode((string) $rows[0]['parameters'], true));
        $this->assertSame($id, json_decode((string) $rows[0]['prior_state'], true)['event_staff_id']);
        $this->assertSame('null', $rows[0]['post_state']);
        // a second delete is 404 and writes no second audit row
        $this->assertProblem($this->send('DELETE', $this->staffUrl() . "/$id", $this->s->creator), 404, 'not_found');
        $this->assertCount(1, $this->dangerRows('EventStaff::Remove'));
    }

    public function testRemovingAStaffMemberDropsTheirAutomaticLeads(): void
    {
        $added = $this->json($this->addStaff($this->s->creator, ['lead_categories' => ['Court']]))['data'];
        $item = $this->s->item("{$this->s->w->tag} ledcourt", 'Court');
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'event_schedule_lead (event_schedule_id, mundane_id, is_auto) VALUES (?, ?, 1)')->execute([$item, $this->s->target]);
        $this->assertSame(204, $this->send('DELETE', $this->staffUrl() . '/' . $added['staff_id'], $this->s->creator)->status);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_schedule_lead WHERE event_schedule_id = ' . $item)->fetchColumn());
    }

    public function testAnActingKeyManagesStaffAsItsOwner(): void
    {
        $acting = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->s->creator];
        $r = $this->addStaff(null, [], null, null, $acting);
        $this->assertSame(201, $r->status, (string) $r->body);
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertSame($this->s->creator, (int) ($write[0]['actor_mundane_id'] ?? 0));
        $this->assertSame($this->s->creator, (int) $this->dangerRows('EventStaff::Add')[0]['by_whom_id'], 'the danger audit names the key owner');
        $d = $this->send('DELETE', $this->staffUrl() . '/' . $this->json($r)['data']['staff_id'], null, null, $acting);
        $this->assertSame(204, $d->status);
        $this->assertSame($this->s->creator, (int) $this->dangerRows('EventStaff::Remove')[0]['by_whom_id']);
        $actingNo = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->s->w->stranger];
        $this->assertProblem($this->addStaff(null, [], null, null, $actingNo), 403, 'forbidden');
        $this->assertSame([], $this->staffRows($this->s->target));
    }

    /**
     * W-11 concern, ruled in CL-P3B: managing staff (`can_manage`) hold event power, so the STRICT set of
     * ApiDataPlayerModeration::authority_covered (credentials and email) counts them like an event grant: after the player is
     * added as managing staff, an actor with no authority over the event no longer covers them. The lenient (moderation) set
     * never counts staff.
     */
    public function testManagingStaffCountInTheStrictCoverOnly(): void
    {
        $mod = new ApiDataPlayerModeration();
        $actor = $this->s->w->stranger; // no authority at all
        $this->assertTrue($mod->authority_covered($actor, $this->s->target, true));
        $this->assertTrue($mod->authority_covered($actor, $this->s->target, false));
        $this->assertSame(201, $this->addStaff($this->s->creator, ['can_manage' => true, 'can_schedule' => true, 'can_feast' => true, 'can_attendance' => true])->status);
        $this->assertFalse($mod->authority_covered($actor, $this->s->target, true), 'a managing staffer is protected in the strict set');
        $this->assertTrue($mod->authority_covered($this->s->creator, $this->s->target, true), 'the event\'s own creator covers them');
        $this->assertTrue($mod->authority_covered($actor, $this->s->target, false), 'the lenient set never counts staff');
    }
}
