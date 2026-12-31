<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.EventMode.php';
require_once __DIR__ . '/../Support/EventSiteMapImages.php';

/** In-memory stand-in for the Memcached client (the host bootstrap stub stores nothing). */
class EventModeArrayMemcache
{
    /** @var array<string, mixed> */
    public array $store = [];

    public function get(string $key): mixed
    {
        return array_key_exists($key, $this->store) ? $this->store[$key] : false;
    }

    public function set(string $key, mixed $value, int $expiration = 0): bool
    {
        $this->store[$key] = $value;
        return true;
    }

    public function add(string $key, mixed $value, int $expiration = 0): bool
    {
        if (array_key_exists($key, $this->store)) {
            return false;
        }
        $this->store[$key] = $value;
        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->store[$key]);
        return true;
    }
}

/** Shared-cache stampede lock / stale copy and the per-viewer memo (review #23). */
final class EventModeCacheTest extends TestCase
{
    private EventPlanningFixture $fixture;
    private Model_EventMode $model;
    private $savedMemcache;
    private EventModeArrayMemcache $mem;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = EventPlanningFixture::create();
        $this->model = new Model_EventMode();
        $this->savedMemcache = Ork3::$Lib->ghettocache->memcache;
        $this->mem = new EventModeArrayMemcache();
        Ork3::$Lib->ghettocache->memcache = $this->mem;
    }

    protected function tearDown(): void
    {
        if (isset($this->savedMemcache)) {
            Ork3::$Lib->ghettocache->memcache = $this->savedMemcache;
        }
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function keyOf(array $ctx): string
    {
        return Ork3::$Lib->ghettocache->key([$ctx['event_id'], $ctx['detail_id']]);
    }

    public function testCacheHitKeepsRevAndHidesManagers(): void
    {
        $ctx = $this->fixture->createPublishedEventOn('evm-c1', date('Y-m-d'));
        $mgr = $this->fixture->createGrantorWithoutAuth('evm-c1-mgr');
        $this->fixture->insertStaff($ctx['detail_id'], $mgr['mundane_id'], 'Autocrat', true);
        $a = $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], '');
        $this->fixture->insertRsvp($ctx['detail_id'], $mgr['mundane_id'], 'going');
        $b = $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], '');
        $this->assertSame($a['Rev'], $b['Rev'], 'served from the 30s cache');
        $this->assertArrayNotHasKey('Managers', $b);
        $snap = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $mgr['mundane_id'], $mgr['token'], $a['Rev']);
        $this->assertFalse($snap['Full']);
        $this->assertTrue($snap['Me']['CanManage']);
    }

    public function testDraftFlipDropsTheCachedCopy(): void
    {
        $ctx = $this->fixture->createPublishedEventOn('evm-c2', date('Y-m-d'));
        $this->assertSame('ok', $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], '')['Result']);
        (new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD
        ))->exec('UPDATE ' . DB_PREFIX . 'event SET status = \'draft\' WHERE event_id = ' . (int) $ctx['event_id']);
        Ork3::$Lib->ghettocache->bust_event_search($ctx['event_id']);
        $this->assertSame('refused', $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], '')['Result']);
    }

    /** The event search copy is shared for five minutes, so a save must be able to drop it. */
    public function testBustingAnEventDropsItsCachedSearchRow(): void
    {
        $ctx = $this->fixture->createPublishedEventOn('evm-srch', date('Y-m-d'));
        $search = static fn (): array => (new SearchService())->Event(null, null, null, null, null, null, $ctx['event_id'], null, null, 1, 0, false);
        $this->assertCount(1, $search());
        (new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD
        ))->exec('UPDATE ' . DB_PREFIX . 'event SET status = \'draft\' WHERE event_id = ' . (int) $ctx['event_id']);
        $this->assertCount(1, $search(), 'served from the cache');
        Ork3::$Lib->ghettocache->bust_event_search($ctx['event_id']);
        $this->assertSame([], $search());
    }

    public function testMissWhileLockedServesTheStaleCopy(): void
    {
        $ctx = $this->fixture->createPublishedEventOn('evm-c3', date('Y-m-d'));
        $cache = Ork3::$Lib->ghettocache;
        $first = $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], '');
        // Fresh copy expires; another request holds the rebuild lock.
        $cache->bust('EventMode.shared', $this->keyOf($ctx));
        $lock = $cache->prefix . '.EventMode.shared.lock.' . $this->keyOf($ctx);
        $this->mem->add($lock, 1);
        $this->fixture->insertScheduleAt($ctx['detail_id'], 'Late add', 'Class', date('Y-m-d') . ' 10:00:00', date('Y-m-d') . ' 11:00:00');
        $stale = $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], '');
        $this->assertSame($first['Rev'], $stale['Rev'], 'stale copy served while locked');
        // Lock released: the next miss rebuilds and picks up the change.
        $this->mem->delete($lock);
        $fresh = $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], '');
        $this->assertNotSame($first['Rev'], $fresh['Rev']);
        $this->assertArrayNotHasKey($lock, $this->mem->store, 'the rebuild releases its lock');
    }

    public function testPersonalMemoServesPollsUntilBusted(): void
    {
        $ctx = $this->fixture->createPublishedEventOn('evm-c4', date('Y-m-d'));
        $v = $this->fixture->createGrantorWithoutAuth('evm-c4-v');
        $uid = $v['mundane_id'];
        $first = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $uid, $v['token'], '');
        $rev = $first['Rev'];
        $this->assertSame('', $first['Payload']['Me']['Rsvp']);
        $this->fixture->insertRsvp($ctx['detail_id'], $uid, 'going');
        $this->fixture->insertDietary($uid, ['diet_vegan' => 1]);
        // A delta inside the memo window reuses Me ...
        $delta = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $uid, $v['token'], $rev);
        $this->assertFalse($delta['Full']);
        $this->assertSame('', $delta['Me']['Rsvp']);
        // ... and once the memo is older than PERSONAL_TTL a delta rebuilds Me but keeps
        // the last Dietary (no dietary lookup on deltas) ...
        $memoKey = Ork3::$Lib->ghettocache->prefix . '.EventMode.personal.' . Ork3::$Lib->ghettocache->key([$uid]);
        $this->mem->store[$memoKey]['At'] = time() - EventMode::PERSONAL_TTL - 1;
        $delta = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $uid, $v['token'], $rev);
        $this->assertSame('going', $delta['Me']['Rsvp']);
        $this->assertSame([], $delta['Me']['Dietary']['Labels']);
        // ... and the RSVP/sign-in hook (bust_personal) drops the memo outright.
        (new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD
        ))->exec('UPDATE ' . DB_PREFIX . "event_rsvp SET status = 'interested' WHERE event_calendardetail_id = " . (int) $ctx['detail_id'] . ' AND mundane_id = ' . (int) $uid);
        $this->model->bust_personal($uid);
        $this->assertArrayNotHasKey($memoKey, $this->mem->store);
        $delta = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $uid, $v['token'], $rev);
        $this->assertSame('interested', $delta['Me']['Rsvp']);
        // A page render (rev '') always rebuilds, dietary included.
        $fresh = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $uid, $v['token'], '');
        $this->assertSame(['Vegan'], $fresh['Payload']['Me']['Dietary']['Labels']);
    }

    /** A dietary save reaches an open Event Mode tab on its next poll, however often it polls. */
    public function testDietarySaveDropsThePersonalMemo(): void
    {
        $ctx = $this->fixture->createPublishedEventOn('evm-c7', date('Y-m-d'));
        $v = $this->fixture->createGrantorWithoutAuth('evm-c7-v');
        $this->fixture->insertDietary($v['mundane_id'], []);
        $rev = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $v['mundane_id'], $v['token'], '')['Rev'];
        (new Player())->SaveDietaryPreferences($v['mundane_id'], ['AllergenPeanuts' => 2]);
        $delta = $this->model->get_snapshot($ctx['event_id'], $ctx['detail_id'], $v['mundane_id'], $v['token'], $rev);
        $this->assertFalse($delta['Full']);
        $this->assertSame(['Peanuts (severe)'], $delta['Me']['Dietary']['Labels']);
    }

    /** Every site map write drops both shared copies, so nobody is sent a deleted picture's URL. */
    public function testSiteMapWritesDropTheSharedCopies(): void
    {
        $ctx = $this->fixture->createPublishedEventOn('evm-c8', date('Y-m-d'));
        $src = $this->fixture->createPublishedEventOn('evm-c8-src', date('Y-m-d', strtotime('-40 days')));
        $owner = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $ctx['event_id'], AUTH_EDIT, 'evm-c8-o');
        $srcOwner = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $src['event_id'], AUTH_EDIT, 'evm-c8-so');
        $map = new EventSiteMap();
        $write = function (string $method, array $extra = [], bool $ok = true) use ($map, $ctx, $owner): array {
            $keys = [];
            foreach (['shared', 'sharedStale'] as $k) {
                $keys[] = $key = Ork3::$Lib->ghettocache->prefix . '.EventMode.' . $k . '.' . $this->keyOf($ctx);
                $this->mem->store[$key] = ['seeded' => true];
            }
            $r = $map->$method(['Token' => $owner['token'], 'EventId' => $ctx['event_id'], 'EventCalendarDetailId' => $ctx['detail_id']] + $extra);
            foreach ($keys as $key) {
                $ok ? $this->assertArrayNotHasKey($key, $this->mem->store, $method) : $this->assertArrayHasKey($key, $this->mem->store, $method);
            }
            return $r;
        };
        $image = ['Image' => base64_encode(EventSiteMapImages::jpeg(200, 100)), 'Markers' => 'keep'];
        try {
            $write('SetImage', ['Image' => 'x'], false);
            $write('SetImage', $image);
            $poi = $write('SavePoi', ['ClientKey' => str_repeat('k', 20), 'Label' => 'Gate', 'X' => 1, 'Y' => 1])['Poi'];
            $write('SavePoi', ['Id' => $poi['Id'], 'Seen' => 'stale', 'X' => 2], false);
            $write('SavePoi', ['Id' => $poi['Id'], 'X' => 2]);
            $write('RemovePoi', ['Id' => $poi['Id']]);
            $write('RemoveMap');
            $map->SetImage(['Token' => $srcOwner['token'], 'EventId' => $src['event_id'], 'EventCalendarDetailId' => $src['detail_id']] + $image);
            $this->assertArrayHasKey('SiteMap', $write('CopyMapFrom', ['SourceDetailId' => $src['detail_id']]));
        } finally {
            $map->unlinkFilesForDetails([$ctx['detail_id'], $src['detail_id']]);
        }
    }

    /** A refused memcached set is logged, not silently ignored (review #24). */
    public function testFailedSetIsLogged(): void
    {
        $ctx = $this->fixture->createPublishedEventOn('evm-c6', date('Y-m-d'));
        $refusing = new class () extends EventModeArrayMemcache {
            public function set(string $key, mixed $value, int $expiration = 0): bool
            {
                return false;
            }
        };
        Ork3::$Lib->ghettocache->memcache = $refusing;
        $log = tempnam(sys_get_temp_dir(), 'evmlog');
        $old = ini_set('error_log', $log);
        try {
            $this->assertSame('ok', $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], '')['Result']);
        } finally {
            ini_set('error_log', (string) $old);
        }
        $text = (string) file_get_contents($log);
        @unlink($log);
        $this->assertStringContainsString('EventMode.shared', $text);
        $this->assertStringContainsString('memcached set failed', $text);
    }

    public function testCachedEntryHoldsTheRosterOutsideTheSharedPart(): void
    {
        $ctx = $this->fixture->createPublishedEventOn('evm-c7', date('Y-m-d'));
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $this->fixture->createPlayer('evm-c7-p'), date('Y-m-d'), 0, 0);
        $this->model->get_shared($ctx['event_id'], $ctx['detail_id'], '');
        $entry = $this->mem->store[Ork3::$Lib->ghettocache->prefix . '.EventMode.shared.' . $this->keyOf($ctx)];
        $this->assertCount(1, $entry['Roster']);
        $this->assertSame(16, strlen($entry['RosterRev']));
        $this->assertArrayNotHasKey('Roster', $entry['Shared']);
    }

    public function testMemoIsPerOccurrence(): void
    {
        $a = $this->fixture->createPublishedEventOn('evm-c5a', date('Y-m-d'));
        $b = $this->fixture->createPublishedEventOn('evm-c5b', date('Y-m-d'));
        $v = $this->fixture->createGrantorWithoutAuth('evm-c5-v');
        $this->fixture->insertRsvp($b['detail_id'], $v['mundane_id'], 'going');
        $this->model->get_snapshot($a['event_id'], $a['detail_id'], $v['mundane_id'], $v['token'], '');
        $sb = $this->model->get_snapshot($b['event_id'], $b['detail_id'], $v['mundane_id'], $v['token'], 'x');
        $this->assertSame('going', $sb['Payload']['Me']['Rsvp'], "another occurrence's memo is not reused");
    }
}
