<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/EventSiteMapImages.php';

/**
 * Integration tests for the event site map's picture: upload, replace, remove, read.
 */
final class EventSiteMapTest extends TestCase
{
    private EventPlanningFixture $fixture;

    private PDO $pdo;

    private EventSiteMap $map;

    private array $event;

    private array $owner;

    /** @var list<int> */
    private array $detailIds = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);

        $this->fixture = EventPlanningFixture::create();
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->map = new EventSiteMap();
        $this->event = $this->fixture->createPublishedEvent('esm');
        $this->detailIds[] = $this->event['detail_id'];
        $this->owner = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $this->event['event_id'], AUTH_EDIT, 'esm-edit');
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (!isset($this->fixture)) {
            return;
        }
        $this->fixture->cleanup();
        foreach ($this->detailIds as $id) {
            foreach (glob(DIR_EVENT_SITEMAP . sprintf('%06d-*', $id)) ?: [] as $f) {
                @unlink($f);
            }
        }
    }

    private function req(array $actor, string $bytes, string $markers = 'keep', ?int $detail = null, ?int $event = null): array
    {
        unset($_SESSION['is_authorized_mundane_id']);

        return [
            'Token' => $actor['token'],
            'EventId' => $event ?? $this->event['event_id'],
            'EventCalendarDetailId' => $detail ?? $this->event['detail_id'],
            'Image' => base64_encode($bytes),
            'Markers' => $markers,
        ];
    }

    /** Success() nests its own Status array; errors carry an int. */
    private function code(array $r): int
    {
        return (int) (is_array($r['Status']) ? $r['Status']['Status'] : $r['Status']);
    }

    private function row(?int $detail = null): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'event_sitemap WHERE event_calendardetail_id = ?');
        $st->execute([$detail ?? $this->event['detail_id']]);

        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function files(?int $detail = null): array
    {
        return glob(DIR_EVENT_SITEMAP . sprintf('%06d-*', $detail ?? $this->event['detail_id'])) ?: [];
    }

    private function insertPois(int $n): void
    {
        for ($i = 1; $i <= $n; $i++) {
            $this->pdo->prepare(
                'INSERT INTO ' . DB_PREFIX . 'event_sitemap_poi (event_calendardetail_id, label, x_pct, y_pct) VALUES (?, ?, 10, 20)'
            )->execute([$this->event['detail_id'], 'Spot ' . $i]);
        }
    }

    private function countPois(): int
    {
        return (int) $this->pdo->query(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_sitemap_poi WHERE event_calendardetail_id = ' . (int) $this->event['detail_id']
        )->fetchColumn();
    }

    private function staffActor(string $suffix, bool $schedule, bool $feast, bool $attendance): array
    {
        $actor = $this->fixture->createGrantorWithoutAuth('esm-' . $suffix);
        $this->fixture->insertStaff($this->event['detail_id'], $actor['mundane_id'], ucfirst($suffix), false, $attendance, $schedule, $feast);

        return $actor;
    }

    public function testWriteMethodsRefuseWithoutTokenOrAuthority(): void
    {
        $bytes = EventSiteMapImages::jpeg(40, 30);
        $stranger = $this->fixture->createGrantorWithoutAuth('esm-stranger');
        $feastOnly = $this->staffActor('feast', false, true, false);
        $attOnly = $this->staffActor('att', false, false, true);

        $r = $this->map->SetImage($this->req(['token' => ''], $bytes));
        $this->assertSame(ServiceErrorIds::SecureTokenFailure, $r['Status']);
        $r = $this->map->RemoveMap($this->req(['token' => ''], ''));
        $this->assertSame(ServiceErrorIds::SecureTokenFailure, $r['Status']);

        foreach ([$stranger, $feastOnly, $attOnly] as $actor) {
            $this->assertSame(ServiceErrorIds::NoAuthorization, $this->map->SetImage($this->req($actor, $bytes))['Status']);
            $this->assertSame(ServiceErrorIds::NoAuthorization, $this->map->RemoveMap($this->req($actor, ''))['Status']);
        }

        $other = $this->fixture->createPublishedEvent('esm-other');
        $this->detailIds[] = $other['detail_id'];
        $mismatch = $this->req($this->owner, $bytes, 'keep', $other['detail_id']);
        $this->assertSame(ServiceErrorIds::InvalidParameter, $this->map->SetImage($mismatch)['Status']);
        $this->assertSame(ServiceErrorIds::InvalidParameter, $this->map->RemoveMap($mismatch)['Status']);
        $this->assertNull($this->row());
        $this->assertNull($this->row($other['detail_id']));
    }

    public function testStoresJpegAndPngWithRendition(): void
    {
        $r = $this->map->SetImage($this->req($this->owner, EventSiteMapImages::jpeg(3000, 1500)));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $m = $r['SiteMap']['Map'];
        $this->assertSame(2400, $m['Width']);
        $this->assertSame(1200, $m['Height']);
        $this->assertNotNull($m['SmallUrl']);
        $this->assertCount(2, $this->files());
        foreach ($this->files() as $f) {
            $this->assertFileExists($f);
        }

        $sched = $this->staffActor('sched', true, false, false);
        $r = $this->map->SetImage($this->req($sched, EventSiteMapImages::png(800, 600)));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $m = $r['SiteMap']['Map'];
        $this->assertSame(800, $m['Width']);
        $this->assertSame(600, $m['Height']);
        $this->assertNull($m['SmallUrl']);
        $this->assertSame('png', $this->row()['ext']);
        $this->assertCount(1, $this->files());
        $this->assertStringEndsWith('.png', $this->files()[0]);
    }

    public static function badInputProvider(): array
    {
        return [
            'too large' => [fn () => str_repeat('a', 2097153), 'That image is too large (max 2 MB).'],
            'gif' => [fn () => EventSiteMapImages::gif(), 'Only JPEG and PNG images are supported.'],
            'svg' => [fn () => EventSiteMapImages::svg(), 'Only JPEG and PNG images are supported.'],
            'pdf' => [fn () => EventSiteMapImages::pdf(), 'Only JPEG and PNG images are supported.'],
            'too many pixels' => [fn () => EventSiteMapImages::pngHeaderOnly(6000, 4001), 'That image has too many pixels (max 24 megapixels).'],
            'no bytes' => [fn () => '', 'No image was sent.'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badInputProvider')]
    public function testRefusesBadInput(callable $make, string $message): void
    {
        $r = $this->map->SetImage($this->req($this->owner, $make()));
        $this->assertSame(ServiceErrorIds::InvalidParameter, $r['Status']);
        $this->assertSame($message, $r['Error'] === ServiceErrorMessages::InvalidParameter ? $r['Detail'] : $r['Error']);
        $this->assertNull($this->row());
        $this->assertSame([], $this->files());
    }

    public function testJpegOrientationSixComesOutUprightWithoutExif(): void
    {
        $bytes = EventSiteMapImages::withOrientation(EventSiteMapImages::jpeg(40, 20), 6);
        $r = $this->map->SetImage($this->req($this->owner, $bytes));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertSame(20, $r['SiteMap']['Map']['Width']);
        $this->assertSame(40, $r['SiteMap']['Map']['Height']);
        $exif = @exif_read_data($this->files()[0]);
        $this->assertTrue($exif === false || !array_key_exists('Orientation', $exif));
    }

    public function testMemoryLimitParserAndDecodeGuard(): void
    {
        $this->assertSame(-1, EventSiteMap::memoryLimitBytes('-1'));
        $this->assertSame(-1, EventSiteMap::memoryLimitBytes(''));
        $this->assertSame(-1, EventSiteMap::memoryLimitBytes('lots'));
        $this->assertSame(268435456, EventSiteMap::memoryLimitBytes('256M'));
        $this->assertSame(268435456, EventSiteMap::memoryLimitBytes('256m'));
        $this->assertSame(1073741824, EventSiteMap::memoryLimitBytes('1G'));
        $this->assertSame(524288, EventSiteMap::memoryLimitBytes('512K'));
        $this->assertSame(134217728, EventSiteMap::memoryLimitBytes('134217728'));

        $this->assertTrue(EventSiteMap::decodeFitsInMemory(20000, 20000, -1, 0));
        // 24 MP needs about 288 MB + slack: it does not fit a 256M limit, and does fit 512M.
        $this->assertFalse(EventSiteMap::decodeFitsInMemory(6000, 4000, 268435456, 20000000));
        $this->assertTrue(EventSiteMap::decodeFitsInMemory(6000, 4000, 536870912, 20000000));
        $this->assertTrue(EventSiteMap::decodeFitsInMemory(1600, 800, 268435456, 20000000));
    }

    public function testRefusesWhenTheDecodeWouldNotFitTheMemoryLimit(): void
    {
        $old = ini_get('memory_limit');
        // Header says 4000 x 4000 = 16 MP (under the cap) = about 192 MB to decode; allow far less.
        ini_set('memory_limit', (string) (memory_get_usage() + 64 * 1048576));
        try {
            $r = $this->map->SetImage($this->req($this->owner, EventSiteMapImages::pngHeaderOnly(4000, 4000)));
        } finally {
            ini_set('memory_limit', (string) $old);
        }
        $this->assertSame(ServiceErrorIds::InvalidParameter, $r['Status']);
        $this->assertSame('That image has too many pixels (max 24 megapixels).', $r['Detail']);
        $this->assertSame([], $this->files());
    }

    public function testConcurrentReplacesLeaveNoOrphanFiles(): void
    {
        $a = $this->map->SetImage($this->req($this->owner, EventSiteMapImages::jpeg(1600, 800)));
        $this->assertSame(0, $this->code($a));
        $t0 = $this->row()['token'];
        $detailId = $this->event['detail_id'];

        // Another replace commits (and removes T0) after this one has read nothing yet but before its write.
        $racing = new class ($this->pdo, $detailId) extends EventSiteMap {
            public ?string $rivalToken = null;

            public function __construct(private PDO $pdo, private int $detailId)
            {
                parent::__construct();
            }

            protected function writeMapRow(int $detailId, string $ext, string $token, int $w, int $h, int $uid, bool $clearMarkers): bool
            {
                $old = (string) $this->pdo->query('SELECT token FROM ' . DB_PREFIX . 'event_sitemap WHERE event_calendardetail_id = ' . $detailId)->fetchColumn();
                $this->rivalToken = bin2hex(random_bytes(8));
                $dir = $this->imageDir();
                foreach (glob($dir . sprintf('%06d-%s*', $detailId, $old)) ?: [] as $f) {
                    rename($f, str_replace($old, $this->rivalToken, $f));
                }
                $this->pdo->exec('UPDATE ' . DB_PREFIX . "event_sitemap SET token = '" . $this->rivalToken . "' WHERE event_calendardetail_id = " . $detailId);

                return parent::writeMapRow($detailId, $ext, $token, $w, $h, $uid, $clearMarkers);
            }
        };
        $b = $racing->SetImage($this->req($this->owner, EventSiteMapImages::png(1600, 900)));
        $this->assertSame(0, $this->code($b), json_encode($b));
        $row = $this->row();
        $this->assertNotSame($t0, $row['token']);
        $this->assertNotSame($racing->rivalToken, $row['token']);
        foreach ($this->files() as $f) {
            $this->assertStringContainsString($row['token'], basename($f), 'orphan ' . $f);
        }
        $this->assertNotSame([], $this->files());
    }

    /** Two first uploads at once: the second waits, then replaces the first and removes its file. */
    public function testConcurrentFirstUploadsLeaveNoOrphanFiles(): void
    {
        $detail = (int) $this->event['detail_id'];
        $rival = 'aaaabbbbccccdddd';
        $rivalFile = DIR_EVENT_SITEMAP . sprintf('%06d-%s.jpg', $detail, $rival);
        file_put_contents($rivalFile, 'x');
        $other = $this->fixture->beginConcurrentWrite([
            'SELECT event_calendardetail_id FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = ' . $detail . ' FOR UPDATE',
            'INSERT INTO ' . DB_PREFIX . "event_sitemap (event_calendardetail_id, ext, token, width, height) VALUES ($detail, 'jpg', '$rival', 10, 10)",
        ], '%' . DB_PREFIX . 'event_calendardetail%FOR UPDATE%');
        $r = $this->map->SetImage($this->req($this->owner, EventSiteMapImages::jpeg(200, 100)));
        $this->assertNull($this->fixture->endConcurrentWrite($other));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertFileDoesNotExist($rivalFile);
        $this->assertCount(1, $this->files());
    }

    /** A replace that commits while the map is being removed: its picture goes too. */
    public function testRemoveUnlinksAPictureThatReplacedTheOneItRead(): void
    {
        $this->upload();
        $racing = new class ($this->pdo) extends EventSiteMap {
            public function __construct(private PDO $pdo)
            {
                parent::__construct();
            }

            protected function readRow(int $detailId): ?array
            {
                $row = parent::readRow($detailId);
                foreach (glob($this->imageDir() . sprintf('%06d-*', $detailId)) ?: [] as $f) {
                    rename($f, str_replace($row['token'], 'aaaabbbbccccdddd', $f));
                }
                $this->pdo->exec('UPDATE ' . DB_PREFIX . "event_sitemap SET token = 'aaaabbbbccccdddd' WHERE event_calendardetail_id = " . $detailId);

                return $row;
            }
        };
        $this->assertSame(0, $this->code($racing->RemoveMap($this->req($this->owner, ''))));
        $this->assertNull($this->row());
        $this->assertSame([], $this->files());
    }

    private function auditRows(string $call): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . "danger_audit WHERE method_call = ? AND entity = 'Event' AND entity_id = ?");
        $st->execute([$call, $this->event['event_id']]);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Who replaced a picture, which one it was, and how many markers went with it. */
    public function testReplacingAPictureIsAuditedAndAFirstUploadIsNot(): void
    {
        $this->upload();
        $old = $this->row()['token'];
        $this->assertSame([], $this->auditRows('EventSiteMap::SetImage'));
        $this->insertPois(3);
        $r = $this->map->SetImage($this->req($this->owner, EventSiteMapImages::png(500, 400), 'clear'));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $rows = $this->auditRows('EventSiteMap::SetImage');
        $this->assertCount(1, $rows);
        $this->assertSame((int) $this->owner['mundane_id'], (int) $rows[0]['by_whom_id']);
        $this->assertSame(['picture' => $old, 'markers' => 3], json_decode($rows[0]['prior_state'], true));
        $this->assertSame(['picture' => $this->row()['token'], 'markers' => 0], json_decode($rows[0]['post_state'], true));
    }

    /** Clearing markers the organiser never saw, or replacing a picture they never saw, is refused. */
    public function testStaleReplaceConflictsAndChangesNothing(): void
    {
        $this->upload();
        $this->insertPois(2);
        $seen = $this->map->forOccurrence($this->event['detail_id']);
        $guard = ['Seen' => $seen['Map']['Version'], 'SeenMarkers' => array_column($seen['Pois'], 'Id')];
        $this->insertPois(1);
        $before = [$this->row(), $this->files()];

        $req = $this->req($this->owner, EventSiteMapImages::png(500, 400), 'clear');
        $r = $this->map->SetImage($req + $guard);
        $this->assertTrue($r['Conflict'] ?? false, json_encode($r));
        $this->assertCount(3, $r['SiteMap']['Pois']);
        $this->assertSame(3, $this->countPois());
        $this->assertSame($before, [$this->row(), $this->files()]);
        $this->assertSame([], $this->auditRows('EventSiteMap::SetImage'));

        $r = $this->map->SetImage($this->req($this->owner, EventSiteMapImages::png(500, 400)) + ['Seen' => '2001-01-01 00:00:00']);
        $this->assertTrue($r['Conflict'] ?? false);
        $this->assertSame($before, [$this->row(), $this->files()]);

        // Unseen markers do not matter when they are kept.
        $r = $this->map->SetImage($this->req($this->owner, EventSiteMapImages::png(500, 400)) + $guard);
        $this->assertSame(0, $this->code($r));
        $this->assertArrayNotHasKey('Conflict', $r);
        $this->assertSame(3, $this->countPois());
    }

    /** A schedule save in flight wins over a marker rename that read the item's old place. */
    public function testRenameDoesNotOverwriteAConcurrentScheduleEdit(): void
    {
        $this->upload();
        $poi = $this->addPoi('Main Hall', str_repeat('h', 20));
        $moved = $this->scheduleAt('Main Hall');
        $stays = $this->scheduleAt('Main Hall');
        $other = $this->fixture->beginConcurrentWrite([
            'UPDATE ' . DB_PREFIX . "event_schedule SET location = 'Field 3' WHERE event_schedule_id = " . $moved,
        ]);
        $r = $this->map->SavePoi($this->poiReq($this->owner, ['Id' => $poi['Id'], 'Label' => 'Great Hall']));
        $this->assertNull($this->fixture->endConcurrentWrite($other));
        $this->assertSame(1, $r['Relabeled'] ?? null, json_encode($r));
        $this->assertSame('Field 3', $this->location($moved));
        $this->assertSame('Great Hall', $this->location($stays));
    }

    public function testFailedReplaceKeepsOldMapAndNoStrayFiles(): void
    {
        $a = $this->map->SetImage($this->req($this->owner, EventSiteMapImages::jpeg(3000, 1500)));
        $this->assertSame(0, $this->code($a));
        $tokenA = $this->row()['token'];
        $filesA = $this->files();

        $failing = new class () extends EventSiteMap {
            protected function writeMapRow(int $detailId, string $ext, string $token, int $w, int $h, int $uid, bool $clearMarkers): bool
            {
                return false;
            }
        };
        $b = $failing->SetImage($this->req($this->owner, EventSiteMapImages::png(3000, 2000)));
        $this->assertSame(ServiceErrorIds::ProcessingError, $b['Status']);
        $this->assertSame($tokenA, $this->row()['token']);
        $this->assertSame($filesA, $this->files());
    }

    public function testDiskWriteFailureIsAServerFaultNotABadImage(): void
    {
        $a = $this->map->SetImage($this->req($this->owner, EventSiteMapImages::jpeg(3000, 1500)));
        $this->assertSame(0, $this->code($a));
        $tokenA = $this->row()['token'];
        $filesA = $this->files();

        $failing = new class () extends EventSiteMap {
            protected function saveImage(GdImage $im, string $path, bool $png, int $jpegQuality): bool
            {
                file_put_contents($path, 'partial'); // a half-written file that must not survive

                return false;
            }
        };
        $b = $failing->SetImage($this->req($this->owner, EventSiteMapImages::png(3000, 2000)));
        $this->assertSame(ServiceErrorIds::ProcessingError, $b['Status']);
        $this->assertStringContainsString('could not be saved', (string) ($b['Detail'] ?? json_encode($b)));
        $this->assertSame($tokenA, $this->row()['token']);
        $this->assertSame($filesA, $this->files());
    }

    public function testUnusableImageDirectoryIsAServerFault(): void
    {
        $blocker = tempnam(sys_get_temp_dir(), 'esmdir');
        $broken = new class ($blocker) extends EventSiteMap {
            public function __construct(private string $blocker)
            {
                parent::__construct();
            }

            protected function imageDir(): string
            {
                return $this->blocker . '/sub/'; // a path under a regular file can never be created
            }
        };
        try {
            $r = $broken->SetImage($this->req($this->owner, EventSiteMapImages::jpeg(200, 100)));
            $this->assertSame(ServiceErrorIds::ProcessingError, $r['Status']);
            $this->assertNull($this->row());
            $this->assertSame([], $this->files());
        } finally {
            @unlink($blocker);
        }
    }

    public function testFailedReadIsNotMistakenForNoMap(): void
    {
        $this->upload();
        $oldFiles = $this->files();
        $oldRow = $this->row();
        $failing = new class () extends EventSiteMap {
            protected function readRow(int $detailId): ?array
            {
                throw new RuntimeException('read failed');
            }
        };
        $r = $failing->RemoveMap($this->req($this->owner, ''));
        $this->assertSame(ServiceErrorIds::ProcessingError, $r['Status']);
        $this->assertSame($oldRow, $this->row());
        $this->assertSame($oldFiles, $this->files());

        // SetImage reads the current token inside its write transaction (writeMapRow), not through readRow.
        [$src] = $this->sourceWithMap();
        $this->assertFalse($failing->copyToOccurrence($src['detail_id'], 999999999, $this->owner['mundane_id']));
    }

    public function testRenameFailsWhenTheOtherLabelsCannotBeRead(): void
    {
        $this->upload();
        $poi = $this->addPoi('Main Field', str_repeat('a', 20));
        $sid = $this->scheduleAt('Main Field');
        $failing = new class () extends EventSiteMap {
            protected function labelsOfOthers(int $detailId, int $exceptId): ?array
            {
                return null;
            }
        };
        $r = $failing->SavePoi($this->poiReq($this->owner, ['Id' => $poi['Id'], 'Label' => 'Renamed']));
        $this->assertSame(ServiceErrorIds::ProcessingError, $r['Status']);
        $this->assertSame('Main Field', $this->poiRow($poi['Id'])['label']);
        $this->assertSame('Main Field', $this->location($sid));
    }

    public function testReplaceKeepAndClear(): void
    {
        $this->map->SetImage($this->req($this->owner, EventSiteMapImages::jpeg(3000, 1500)));
        $oldFiles = $this->files();
        $this->insertPois(2);

        $r = $this->map->SetImage($this->req($this->owner, EventSiteMapImages::png(500, 400), 'keep'));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertSame(2, $this->countPois());
        $this->assertCount(2, $r['SiteMap']['Pois']);
        foreach ($oldFiles as $f) {
            $this->assertFileDoesNotExist($f);
        }
        $this->assertCount(1, $this->files());

        $r = $this->map->SetImage($this->req($this->owner, EventSiteMapImages::png(500, 400), 'clear'));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertSame(0, $this->countPois());
        $this->assertSame([], $r['SiteMap']['Pois']);
    }

    public function testRemoveMapRemovesRowMarkersAndFiles(): void
    {
        $this->map->SetImage($this->req($this->owner, EventSiteMapImages::jpeg(3000, 1500)));
        $this->insertPois(3);
        $sid = $this->fixture->insertSchedule($this->event['detail_id'], 'Archery');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event_schedule SET location = ? WHERE event_schedule_id = ?')->execute(['Main Field', $sid]);

        $r = $this->map->RemoveMap($this->req($this->owner, ''));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $f = $this->map->forOccurrence($this->event['detail_id']);
        $this->assertNull($f['Map']);
        $this->assertSame([], $f['Pois']);
        $this->assertSame([], $this->files());
        $this->assertSame(0, $this->countPois());
        $loc = $this->pdo->query('SELECT location FROM ' . DB_PREFIX . 'event_schedule WHERE event_schedule_id = ' . (int) $sid)->fetchColumn();
        $this->assertSame('Main Field', $loc);

        $this->assertSame(0, $this->code($this->map->RemoveMap($this->req($this->owner, ''))));
    }

    public function testForOccurrenceShapes(): void
    {
        $this->assertSame(
            ['Map' => null, 'Pois' => [], 'Places' => [], 'PlaceKeys' => []],
            $this->map->forOccurrence($this->event['detail_id'])
        );
        $this->assertSame(EventSiteMap::emptySiteMap(), $this->map->forOccurrence($this->event['detail_id']));
        $this->map->SetImage($this->req($this->owner, EventSiteMapImages::jpeg(3000, 1500)));
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event_sitemap_poi (event_calendardetail_id, label, aliases, x_pct, y_pct) VALUES (?, ?, ?, 12.5, 40)'
        )->execute([$this->event['detail_id'], 'Main Field', 'Big Field||Lists']);
        $f = $this->map->forOccurrence($this->event['detail_id']);
        $this->assertSame(['Big Field', 'Lists'], $f['Pois'][0]['Aliases']);
        $this->assertSame(12.5, $f['Pois'][0]['X']);
        $this->assertIsInt($f['Pois'][0]['Id']);
        $this->assertCount(1, $f['Places']);
        $this->assertSame('Main Field', $f['PlaceKeys'][EventSiteMap::placeKey('Main Field')]);
        $this->assertStringContainsString($this->row()['token'], $f['Map']['Url']);
    }

    public function testUnlinkFilesForDetailsGlobsByPrefix(): void
    {
        $a = DIR_EVENT_SITEMAP . '000123-aaaa.jpg';
        $b = DIR_EVENT_SITEMAP . '1000123-bbbb.jpg';
        file_put_contents($a, 'x');
        file_put_contents($b, 'x');
        try {
            $this->map->unlinkFilesForDetails([123]);
            $this->assertFileDoesNotExist($a);
            $this->assertFileExists($b);
        } finally {
            @unlink($a);
            @unlink($b);
        }
    }

    // ---- Markers ------------------------------------------------------------------------

    private function upload(?array $event = null): void
    {
        $e = $event ?? $this->event;
        $r = $this->map->SetImage($this->req($this->owner, EventSiteMapImages::jpeg(200, 100), 'keep', $e['detail_id'], $e['event_id']));
        $this->assertSame(0, $this->code($r), json_encode($r));
    }

    private function poiReq(array $actor, array $fields, ?array $event = null): array
    {
        unset($_SESSION['is_authorized_mundane_id']);
        $e = $event ?? $this->event;

        return ['Token' => $actor['token'], 'EventId' => $e['event_id'], 'EventCalendarDetailId' => $e['detail_id']] + $fields;
    }

    private function addPoi(string $label, string $key, array $extra = [], ?EventSiteMap $svc = null): array
    {
        $r = ($svc ?? $this->map)->SavePoi($this->poiReq($this->owner, ['ClientKey' => $key, 'Label' => $label, 'X' => 20, 'Y' => 10, ...$extra]));
        $this->assertSame(0, $this->code($r), json_encode($r));

        return $r['Poi'];
    }

    private function scheduleAt(string $location, ?int $detail = null): int
    {
        $sid = $this->fixture->insertSchedule($detail ?? $this->event['detail_id'], 'Item ' . $location);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event_schedule SET location = ? WHERE event_schedule_id = ?')->execute([$location, $sid]);

        return $sid;
    }

    private function location(int $sid): string
    {
        return (string) $this->pdo->query('SELECT location FROM ' . DB_PREFIX . 'event_schedule WHERE event_schedule_id = ' . $sid)->fetchColumn();
    }

    private function poiRow(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'event_sitemap_poi WHERE event_sitemap_poi_id = ?');
        $st->execute([$id]);

        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function testPoiMethodsRefuseWithoutAuthority(): void
    {
        $this->upload();
        $stranger = $this->fixture->createGrantorWithoutAuth('esm-stranger2');
        $feastOnly = $this->staffActor('feast2', false, true, false);
        $fields = ['ClientKey' => str_repeat('a', 20), 'Label' => 'Main Field', 'X' => 1, 'Y' => 2];

        $this->assertSame(ServiceErrorIds::SecureTokenFailure, $this->map->SavePoi($this->poiReq(['token' => ''], $fields))['Status']);
        $this->assertSame(ServiceErrorIds::SecureTokenFailure, $this->map->RemovePoi($this->poiReq(['token' => ''], ['Id' => 1]))['Status']);
        foreach ([$stranger, $feastOnly] as $actor) {
            $this->assertSame(ServiceErrorIds::NoAuthorization, $this->map->SavePoi($this->poiReq($actor, $fields))['Status']);
            $this->assertSame(ServiceErrorIds::NoAuthorization, $this->map->RemovePoi($this->poiReq($actor, ['Id' => 1]))['Status']);
        }
        $this->assertSame(0, $this->countPois());
    }

    public function testAddUpdateRemove(): void
    {
        $this->upload();
        $poi = $this->addPoi('Main Field', str_repeat('a', 20), ['X' => 20.4567, 'Y' => 10]);
        $this->assertSame(20.457, $poi['X']);
        $this->assertSame('shape-pin', $poi['Icon']);

        $r = $this->map->SavePoi($this->poiReq($this->owner, ['Id' => $poi['Id'], 'Icon' => 'site-gate', 'Seen' => $poi['Version']]));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertSame('site-gate', $r['Poi']['Icon']);
        $this->assertSame('Main Field', $r['Poi']['Label']);
        $this->assertSame(0, $r['Relabeled']);

        $r = $this->map->RemovePoi($this->poiReq($this->owner, ['Id' => $poi['Id']]));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertCount(0, $this->map->forOccurrence($this->event['detail_id'])['Pois']);
    }

    public function testAddWithoutMapRefused(): void
    {
        $r = $this->map->SavePoi($this->poiReq($this->owner, ['ClientKey' => str_repeat('b', 20), 'Label' => 'Main Field', 'X' => 1, 'Y' => 2]));
        $this->assertSame(ServiceErrorIds::InvalidParameter, $r['Status']);
        $this->assertSame('Upload a site map first.', $r['Detail']);
    }

    public function testBadClientKeyAndValidationRefused(): void
    {
        $this->upload();
        $r = $this->map->SavePoi($this->poiReq($this->owner, ['ClientKey' => 'short', 'Label' => 'A', 'X' => 1, 'Y' => 2]));
        $this->assertSame('ClientKey: invalid.', $r['Detail']);
        $r = $this->map->SavePoi($this->poiReq($this->owner, ['ClientKey' => str_repeat('c', 20), 'Label' => '', 'X' => 1, 'Y' => 2]));
        $this->assertSame(ServiceErrorIds::InvalidParameter, $r['Status']);
        $this->assertSame(0, $this->countPois());
    }

    public function testSavePoiRefusesAliasesThatAreNotAListOfStrings(): void
    {
        $this->upload();
        foreach ([[['x']], [5], 'abc', ['a' => 'x'], null] as $bad) {
            $r = $this->map->SavePoi($this->poiReq($this->owner, ['ClientKey' => str_repeat('b', 20), 'Label' => 'Gate', 'X' => 1, 'Y' => 1, 'Aliases' => $bad]));
            $this->assertSame(ServiceErrorIds::InvalidParameter, $r['Status'], json_encode($bad));
            $this->assertSame('Also called: invalid.', $r['Detail'], json_encode($bad));
        }
        $this->assertSame(0, $this->countPois());
        $poi = $this->addPoi('Gate', str_repeat('c', 20), ['Aliases' => ['Portcullis']]);
        $this->assertSame(['Portcullis'], $poi['Aliases']);
    }

    public function testUpdateValidatesAliasAgainstStoredLabel(): void
    {
        $this->upload();
        $poi = $this->addPoi('Main Field', str_repeat('d', 20));
        $r = $this->map->SavePoi($this->poiReq($this->owner, ['Id' => $poi['Id'], 'Aliases' => ['the main field']]));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertSame([], $r['Poi']['Aliases']);
        $r = $this->map->SavePoi($this->poiReq($this->owner, ['Id' => $poi['Id'], 'Aliases' => ['Big Field', 'Lists']]));
        $this->assertSame(['Big Field', 'Lists'], $r['Poi']['Aliases']);
    }

    public function testRepeatedClientKeyReturnsSameRow(): void
    {
        $this->upload();
        $a = $this->addPoi('Main Field', str_repeat('a', 20));
        $b = $this->addPoi('Other Name', str_repeat('a', 20));
        $this->assertSame($a['Id'], $b['Id']);
        $this->assertSame('Main Field', $b['Label']);
        $this->assertSame(1, $this->countPois());
    }

    public function testCapAt150(): void
    {
        $this->upload();
        $this->insertPois(150);
        $r = $this->map->SavePoi($this->poiReq($this->owner, ['ClientKey' => str_repeat('e', 20), 'Label' => 'One More', 'X' => 1, 'Y' => 2]));
        $this->assertSame(ServiceErrorIds::InvalidParameter, $r['Status']);
        $this->assertSame('A site map can hold at most 150 markers.', $r['Detail']);
        $this->assertSame(150, $this->countPois());
    }

    public function testStaleSeenConflictsAndWritesNothing(): void
    {
        $this->upload();
        $poi = $this->addPoi('Main Field', str_repeat('a', 20));
        $before = $this->poiRow($poi['Id']);
        $r = $this->map->SavePoi($this->poiReq($this->owner, ['Id' => $poi['Id'], 'Label' => 'Changed', 'Seen' => '2000-01-01 00:00:00']));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertTrue($r['Conflict']);
        $this->assertSame('Main Field', $r['Poi']['Label']);
        $this->assertSame($before, $this->poiRow($poi['Id']));
    }

    public function testForeignIdIsGone(): void
    {
        $this->upload();
        $other = $this->fixture->createPublishedEvent('esm-other2');
        $this->detailIds[] = $other['detail_id'];
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "event_sitemap (event_calendardetail_id, ext, token, width, height) VALUES (?, 'jpg', 'aaaaaaaaaaaaaaaa', 10, 10)")
            ->execute([$other['detail_id']]);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'event_sitemap_poi (event_calendardetail_id, label, x_pct, y_pct) VALUES (?, ?, 1, 1)')
            ->execute([$other['detail_id'], 'Elsewhere']);
        $foreign = ['Id' => (int) $this->pdo->lastInsertId()];
        $before = $this->poiRow($foreign['Id']);

        $r = $this->map->SavePoi($this->poiReq($this->owner, ['Id' => $foreign['Id'], 'Label' => 'Hijack']));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertTrue($r['Gone']);
        $this->assertSame($before, $this->poiRow($foreign['Id']));
        $r = $this->map->RemovePoi($this->poiReq($this->owner, ['Id' => $foreign['Id']]));
        $this->assertSame(0, $r['InUse']);
        $this->assertSame($before, $this->poiRow($foreign['Id']));
    }

    public function testRenameRewritesMatchingScheduleRows(): void
    {
        $this->upload();
        $poi = $this->addPoi('Main Field', str_repeat('a', 20));
        $a = $this->scheduleAt('main field');
        $b = $this->scheduleAt('The Main Field.');
        $c = $this->scheduleAt('Feast Hall');
        $modA = $this->fixture->fetchScheduleModified($a);
        $modC = $this->fixture->fetchScheduleModified($c);

        $r = $this->map->SavePoi($this->poiReq($this->owner, ['Id' => $poi['Id'], 'Label' => 'Main Fighting Field', 'Seen' => $poi['Version']]));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertSame(2, $r['Relabeled']);
        $this->assertSame('Main Fighting Field', $this->location($a));
        $this->assertSame('Main Fighting Field', $this->location($b));
        $this->assertSame('Feast Hall', $this->location($c));
        $this->assertGreaterThan($modA, $this->fixture->fetchScheduleModified($a));
        $this->assertSame($modC, $this->fixture->fetchScheduleModified($c));
    }

    public function testRenameLeavesAliasTextOtherOccurrencesAndSharedNamesAlone(): void
    {
        $this->upload();
        $poi = $this->addPoi('Main Field', str_repeat('a', 20), ['Aliases' => ['Battlefield']]);
        $alias = $this->scheduleAt('Battlefield');
        $other = $this->fixture->createPublishedEvent('esm-other3');
        $this->detailIds[] = $other['detail_id'];
        $foreign = $this->scheduleAt('Main Field', $other['detail_id']);

        $r = $this->map->SavePoi($this->poiReq($this->owner, ['Id' => $poi['Id'], 'Label' => 'Fighting Field']));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertSame(0, $r['Relabeled']);
        $this->assertSame('Battlefield', $this->location($alias));
        $this->assertSame('Main Field', $this->location($foreign));

        // Two markers with the same label: renaming one leaves the schedule alone.
        $one = $this->addPoi('Pavilion', str_repeat('p', 20));
        $this->addPoi('pavilion', str_repeat('q', 20));
        $row = $this->scheduleAt('Pavilion');
        $r = $this->map->SavePoi($this->poiReq($this->owner, ['Id' => $one['Id'], 'Label' => 'Big Pavilion']));
        $this->assertSame(0, $r['Relabeled']);
        $this->assertSame('Pavilion', $this->location($row));
    }

    public function testRenameFailureRollsBackMarker(): void
    {
        $this->upload();
        $poi = $this->addPoi('Main Field', str_repeat('a', 20));
        $failing = new class () extends EventSiteMap {
            protected function relabel(int $detailId, string $fromLabel, string $toLabel): ?int
            {
                return null;
            }
        };
        $r = $failing->SavePoi($this->poiReq($this->owner, ['Id' => $poi['Id'], 'Label' => 'Renamed']));
        $this->assertSame(ServiceErrorIds::ProcessingError, $r['Status']);
        $this->assertSame('Main Field', $this->poiRow($poi['Id'])['label']);
    }

    public function testRemovePoiReportsInUse(): void
    {
        $this->upload();
        $poi = $this->addPoi('Main Field', str_repeat('a', 20));
        $a = $this->scheduleAt('main field');
        $b = $this->scheduleAt('Main Field');
        $this->scheduleAt('Feast Hall');

        $r = $this->map->RemovePoi($this->poiReq($this->owner, ['Id' => $poi['Id']]));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertSame(2, $r['InUse']);
        $this->assertSame('main field', $this->location($a));
        $this->assertSame('Main Field', $this->location($b));

        $r = $this->map->RemovePoi($this->poiReq($this->owner, ['Id' => $poi['Id']]));
        $this->assertSame(0, $this->code($r));
        $this->assertSame(0, $r['InUse']);
    }

    public function testRelabelIsNotExposed(): void
    {
        $this->assertFalse(JsonServer::IsExposed('EventPlanning', 'relabelScheduleLocation'));
    }

    public function testSpellingOnlyRenameRewritesScheduleSpelling(): void
    {
        $this->upload();
        $poi = $this->addPoi('main field', str_repeat('a', 20));
        $a = $this->scheduleAt('main field');
        $b = $this->scheduleAt('The Main Field.');
        $r = $this->map->SavePoi($this->poiReq($this->owner, ['Id' => $poi['Id'], 'Label' => 'Main Field']));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertSame(2, $r['Relabeled']);
        $this->assertSame('Main Field', $this->location($a));
        $this->assertSame('Main Field', $this->location($b));
    }

    public function testRenameDropsStoredAliasWithTheNewLabelKey(): void
    {
        $this->upload();
        $poi = $this->addPoi('Main Field', str_repeat('a', 20), ['Aliases' => ['Battlefield', 'Lists']]);
        $r = $this->map->SavePoi($this->poiReq($this->owner, ['Id' => $poi['Id'], 'Label' => 'Battlefield']));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertSame('Battlefield', $r['Poi']['Label']);
        $this->assertSame(['Lists'], $r['Poi']['Aliases']);
    }

    public function testBorrowedLabelDoesNotRevertAConcurrentRename(): void
    {
        $this->upload();
        $poi = $this->addPoi('Main Field', str_repeat('a', 20));
        $sid = $this->scheduleAt('Main Field');
        $pdo = $this->pdo;
        $racing = new class ($pdo, $poi['Id'], $this->event['detail_id']) extends EventSiteMap {
            public function __construct(private PDO $pdo, private int $id, private int $detail)
            {
                parent::__construct();
            }

            protected function afterLabelBorrowed(int $poiId): void
            {
                // Another organiser renames the place and the schedule after we read the old label.
                $this->pdo->prepare('UPDATE ' . DB_PREFIX . "event_sitemap_poi SET label = 'Fighting Field' WHERE event_sitemap_poi_id = ?")->execute([$this->id]);
                $this->pdo->prepare('UPDATE ' . DB_PREFIX . "event_schedule SET location = 'Fighting Field' WHERE event_calendardetail_id = ?")->execute([$this->detail]);
            }
        };
        $r = $racing->SavePoi($this->poiReq($this->owner, ['Id' => $poi['Id'], 'Aliases' => ['Lists']]));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertSame(0, $r['Relabeled']);
        $this->assertSame('Fighting Field', $this->poiRow($poi['Id'])['label']);
        $this->assertSame('Lists', $this->poiRow($poi['Id'])['aliases']);
        $this->assertSame('Fighting Field', $this->location($sid));
    }

    public function testPageDataCarriesSiteMapAndDraftGateWithholdsIt(): void
    {
        $this->upload();
        $planning = new EventPlanning();
        unset($_SESSION['is_authorized_mundane_id']);
        $r = $planning->GetOccurrencePageData([
            'Token' => '',
            'EventId' => $this->event['event_id'],
            'EventCalendarDetailId' => $this->event['detail_id'],
        ]);
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertNotNull($r['SiteMap']['Map']);

        $draft = $this->fixture->createPublishedEvent('esm-draft', 'draft');
        $this->detailIds[] = $draft['detail_id'];
        $stranger = $this->fixture->createGrantorWithoutAuth('esm-stranger');
        unset($_SESSION['is_authorized_mundane_id']);
        $r = $planning->GetOccurrencePageData([
            'Token' => $stranger['token'],
            'EventId' => $draft['event_id'],
            'EventCalendarDetailId' => $draft['detail_id'],
        ]);
        $this->assertSame(ServiceErrorIds::NoAuthorization, $this->code($r));
        $this->assertArrayNotHasKey('SiteMap', $r);
    }

    // ---- Copy and delete ----------------------------------------------------------------

    /** A past event at a park with a map and two markers; returns [source, copier token]. */
    private function sourceWithMap(): array
    {
        $parkId = $this->fixture->firstParkId();
        $kingdomId = $this->fixture->firstKingdomId();
        $src = $this->fixture->createPastPublishedEventAtPark($parkId, $kingdomId, 'esm-src');
        $this->detailIds[] = $src['detail_id'];
        $editor = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $src['event_id'], AUTH_EDIT, 'esm-src-edit');
        $r = $this->map->SetImage($this->req($editor, EventSiteMapImages::jpeg(1600, 800), 'keep', $src['detail_id'], $src['event_id']));
        $this->assertSame(0, $this->code($r), json_encode($r));
        foreach ([['Lists', str_repeat('k', 20), 'Field'], ['Gate', str_repeat('m', 20), '']] as [$label, $key, $alias]) {
            $pr = $this->map->SavePoi([
                'Token' => $editor['token'], 'EventId' => $src['event_id'], 'EventCalendarDetailId' => $src['detail_id'],
                'ClientKey' => $key, 'Label' => $label, 'Aliases' => $alias === '' ? [] : [$alias], 'X' => 12.5, 'Y' => 33.25,
            ]);
            $this->assertSame(0, $this->code($pr), json_encode($pr));
        }

        return [$src, $parkId, $kingdomId];
    }

    private function copyEvent(array $src, int $parkId, int $kingdomId, array $modules): array
    {
        $creator = $this->fixture->createGrantorWithAuth(AUTH_PARK, $parkId, AUTH_CREATE, 'esm-copy-' . bin2hex(random_bytes(3)));
        unset($_SESSION['is_authorized_mundane_id']);
        $r = (new EventPlanning())->CreateEventWithCopy([
            'Token' => $creator['token'],
            'Name' => 'T04EVPL Sitemap Copy',
            'KingdomId' => $kingdomId,
            'ParkId' => $parkId,
            'SourceEventId' => $src['event_id'],
            'NewStart' => date('Y-m-d H:i:s', strtotime('+14 days')),
            'NewEnd' => date('Y-m-d H:i:s', strtotime('+14 days +6 hours')),
            'Modules' => $modules,
            'Status' => 'published',
        ]);
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->fixture->trackEvent((int) $r['EventId']);
        $st = $this->pdo->prepare('SELECT event_calendardetail_id FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ?');
        $st->execute([(int) $r['EventId']]);
        $newDetail = (int) $st->fetchColumn();
        $this->detailIds[] = $newDetail;

        return [$r, $newDetail];
    }

    public function testCreateEventWithCopyBringsSiteMapOnlyWhenTicked(): void
    {
        [$src, $parkId, $kingdomId] = $this->sourceWithMap();
        $srcRow = $this->row($src['detail_id']);

        [$r, $newDetail] = $this->copyEvent($src, $parkId, $kingdomId, ['details' => true, 'sitemap' => true]);
        $this->assertSame([], $r['Warnings'] ?? []);
        $newRow = $this->row($newDetail);
        $this->assertNotNull($newRow);
        $this->assertNotSame($srcRow['token'], $newRow['token']);
        $this->assertSame($srcRow['width'], $newRow['width']);
        $this->assertCount(2, $this->files($newDetail));
        $this->assertFileExists(DIR_EVENT_SITEMAP . sprintf('%06d-%s.jpg', $newDetail, $newRow['token']));
        $this->assertCount(2, $this->files($src['detail_id']));
        $pois = $this->pdo->query(
            'SELECT label, aliases, x_pct, y_pct, client_key, created_by FROM ' . DB_PREFIX . 'event_sitemap_poi
             WHERE event_calendardetail_id = ' . $newDetail . ' ORDER BY label'
        )->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(2, $pois);
        $this->assertSame('Gate', $pois[0]['label']);
        $this->assertSame('Field', $pois[1]['aliases']);
        $this->assertEquals(12.5, $pois[0]['x_pct']);
        $this->assertEquals(33.25, $pois[0]['y_pct']);
        $this->assertNull($pois[0]['client_key']);
        $this->assertNull($pois[1]['client_key']);

        [, $plainDetail] = $this->copyEvent($src, $parkId, $kingdomId, ['details' => true]);
        $this->assertNull($this->row($plainDetail));
        $this->assertSame([], $this->files($plainDetail));
    }

    public function testCopyToOccurrenceRefusesWhenDestinationHasMap(): void
    {
        [$src] = $this->sourceWithMap();
        $this->upload();
        $before = $this->row();
        $beforeFiles = $this->files();

        $this->assertFalse($this->map->copyToOccurrence($src['detail_id'], $this->event['detail_id'], $this->owner['mundane_id']));
        $this->assertSame($before, $this->row());
        $this->assertSame($beforeFiles, $this->files());
        $this->assertSame(0, $this->countPois());
    }

    public function testCopyToOccurrenceWithNoSourceMapIsTrueAndCopiesNothing(): void
    {
        $this->assertTrue($this->map->copyToOccurrence($this->event['detail_id'], 999999999, $this->owner['mundane_id']));
        $this->assertNull($this->row(999999999));
    }

    public function testDeleteEventDetailUnlinksFiles(): void
    {
        $this->upload();
        $this->addPoi('Lists', str_repeat('q', 20));
        $this->assertNotEmpty($this->files());
        $creator = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $this->event['event_id'], AUTH_CREATE, 'esm-del');
        unset($_SESSION['is_authorized_mundane_id']);

        $r = (new Event())->DeleteEventDetail(['Token' => $creator['token'], 'EventCalendarDetailId' => $this->event['detail_id']]);
        $this->assertSame(0, $this->code($r), json_encode($r));
        $this->assertNull($this->row());
        $this->assertSame(0, $this->countPois());
        $this->assertSame([], $this->files());
    }

    // ---- Start from a past event's map ---------------------------------------------------

    /** A past event at the destination's park with a map, markers and one schedule item. */
    private function listedSourceWithMap(): array
    {
        [$src] = $this->sourceWithMap();
        $this->fixture->insertSchedule($src['detail_id'], 'Opening Court');

        return $src;
    }

    private function copyReq(array $actor, ?int $sourceDetail, ?array $event = null): array
    {
        unset($_SESSION['is_authorized_mundane_id']);
        $e = $event ?? $this->event;

        return ['Token' => $actor['token'], 'EventId' => $e['event_id'], 'EventCalendarDetailId' => $e['detail_id'], 'SourceDetailId' => $sourceDetail];
    }

    public function testCopyMapMethodsRefuseWithoutTokenOrAuthority(): void
    {
        $src = $this->listedSourceWithMap();
        $stranger = $this->fixture->createGrantorWithoutAuth('esm-cp-stranger');
        $attOnly = $this->staffActor('cpatt', false, false, true);

        foreach ([['token' => ''], $stranger, $attOnly] as $actor) {
            $expected = $actor['token'] === '' ? ServiceErrorIds::SecureTokenFailure : ServiceErrorIds::NoAuthorization;
            $this->assertSame($expected, $this->map->ListMapCopySources($this->copyReq($actor, null))['Status']);
            $this->assertSame($expected, $this->map->CopyMapFrom($this->copyReq($actor, $src['detail_id']))['Status']);
        }
        $this->assertNull($this->row());
        $this->assertSame([], $this->files());
    }

    public function testListMapCopySourcesKeepsOnlyOccurrencesWithAMap(): void
    {
        $src = $this->listedSourceWithMap();
        $parkId = $this->fixture->firstParkId();
        $noMap = $this->fixture->createPastPublishedEventAtPark($parkId, $this->fixture->firstKingdomId(), 'esm-nomap');
        $this->detailIds[] = $noMap['detail_id'];
        $this->fixture->insertSchedule($noMap['detail_id'], 'Plain');

        $r = $this->map->ListMapCopySources($this->copyReq($this->owner, null));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $ids = array_column($r['Sources'], 'EventCalendarDetailId');
        $this->assertContains($src['detail_id'], $ids);
        $this->assertNotContains($noMap['detail_id'], $ids);
        $this->assertNotContains($this->event['detail_id'], $ids);
    }

    public function testCopyMapFromFillsAnEmptyDestination(): void
    {
        $src = $this->listedSourceWithMap();
        $srcRow = $this->row($src['detail_id']);

        $r = $this->map->CopyMapFrom($this->copyReq($this->owner, $src['detail_id']));
        $this->assertSame(0, $this->code($r), json_encode($r));
        $newRow = $this->row();
        $this->assertNotNull($newRow);
        $this->assertNotSame($srcRow['token'], $newRow['token']);
        $this->assertCount(2, $this->files());
        $this->assertFileExists(DIR_EVENT_SITEMAP . sprintf('%06d-%s.jpg', $this->event['detail_id'], $newRow['token']));
        $this->assertSame(2, $this->countPois());
        $this->assertNotNull($r['SiteMap']['Map']);
        $this->assertCount(2, $r['SiteMap']['Pois']);
        $this->assertCount(2, $this->files($src['detail_id']));
    }

    public function testCopyMapFromRefusesASourceNotInTheList(): void
    {
        $src = $this->listedSourceWithMap();
        $parkId = $this->fixture->firstParkId();
        $kingdomId = $this->fixture->firstKingdomId();

        // Has a map and a schedule, but at a park and kingdom the caller's event is not in.
        $otherPark = (int) $this->pdo->query(
            'SELECT park_id FROM ' . DB_PREFIX . 'park WHERE park_id != ' . $parkId . ' AND kingdom_id != ' . $kingdomId . ' ORDER BY park_id LIMIT 1'
        )->fetchColumn();
        if ($otherPark <= 0) {
            $this->markTestSkipped('The test database has no park outside the first kingdom.');
        }
        $otherKingdom = (int) $this->pdo->query('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $otherPark)->fetchColumn();
        $foreign = $this->fixture->createPastPublishedEventAtPark($otherPark, $otherKingdom, 'esm-foreign');
        $this->detailIds[] = $foreign['detail_id'];
        $this->fixture->insertSchedule($foreign['detail_id'], 'Foreign');
        $foreignEditor = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $foreign['event_id'], AUTH_EDIT, 'esm-foreign-edit');
        $this->assertSame(0, $this->code($this->map->SetImage($this->req($foreignEditor, EventSiteMapImages::jpeg(300, 200), 'keep', $foreign['detail_id'], $foreign['event_id']))));

        foreach ([$foreign['detail_id'], 999999999, $this->event['detail_id'], 0] as $bad) {
            $r = $this->map->CopyMapFrom($this->copyReq($this->owner, $bad));
            $this->assertContains($r['Status'], [ServiceErrorIds::NoAuthorization, ServiceErrorIds::InvalidParameter], 'detail ' . $bad);
        }
        $this->assertNull($this->row());
        $this->assertSame([], $this->files());
        $this->assertSame(0, $this->countPois());
        $this->assertNotNull($this->row($src['detail_id']));
    }

    public function testCopyMapFromRefusesWhenTheDestinationHasAMap(): void
    {
        $src = $this->listedSourceWithMap();
        $this->upload();
        $before = $this->row();
        $beforeFiles = $this->files();

        $r = $this->map->CopyMapFrom($this->copyReq($this->owner, $src['detail_id']));
        $this->assertSame(ServiceErrorIds::InvalidParameter, $r['Status']);
        $this->assertSame('This event already has a site map.', $r['Detail']);
        $this->assertSame($before, $this->row());
        $this->assertSame($beforeFiles, $this->files());
        $this->assertSame(0, $this->countPois());
    }

    // ---- Scope of "Use a past event's map" (map-bearing events, schedule or not) ---------

    /** A park in the first kingdom other than the first park; null when the test database has none. */
    private function siblingPark(): ?int
    {
        $id = (int) $this->pdo->query(
            'SELECT park_id FROM ' . DB_PREFIX . 'park WHERE kingdom_id = ' . $this->fixture->firstKingdomId()
            . ' AND park_id != ' . $this->fixture->firstParkId() . ' ORDER BY park_id LIMIT 1'
        )->fetchColumn();

        return $id > 0 ? $id : null;
    }

    /** A park in another kingdom; null when the test database has none. */
    private function foreignPark(): ?array
    {
        $row = $this->pdo->query(
            'SELECT park_id, kingdom_id FROM ' . DB_PREFIX . 'park WHERE kingdom_id != ' . $this->fixture->firstKingdomId() . ' ORDER BY park_id LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);

        return $row ? ['park' => (int) $row['park_id'], 'kingdom' => (int) $row['kingdom_id']] : null;
    }

    /**
     * An event with a map row (no files; the list never reads them) placed at $parkId (0 = kingdom-level) in $kingdomId.
     *
     * @return array{event_id: int, detail_id: int}
     */
    private function mappedEventIn(int $kingdomId, int $parkId, string $suffix, int $daysAgo = 60, string $status = 'published'): array
    {
        $e = $this->fixture->createPastPublishedEventAtPark($this->fixture->firstParkId(), $this->fixture->firstKingdomId(), $suffix);
        $this->detailIds[] = $e['detail_id'];
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'event SET kingdom_id = ' . $kingdomId . ', park_id = ' . $parkId
            . ", status = '" . $status . "' WHERE event_id = " . $e['event_id']);
        $start = date('Y-m-d H:i:s', strtotime('-' . $daysAgo . ' days'));
        $end = date('Y-m-d H:i:s', strtotime('-' . $daysAgo . ' days +6 hours'));
        if ($daysAgo < 0) {
            $start = date('Y-m-d H:i:s', strtotime('+' . -$daysAgo . ' days'));
            $end = date('Y-m-d H:i:s', strtotime('+' . -$daysAgo . ' days +6 hours'));
        }
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "event_calendardetail SET event_start = '" . $start . "', event_end = '" . $end
            . "' WHERE event_calendardetail_id = " . $e['detail_id']);
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "event_sitemap (event_calendardetail_id, ext, token, width, height, uploaded_by)
            VALUES (" . $e['detail_id'] . ", 'jpg', '" . bin2hex(random_bytes(8)) . "', 100, 100, 1)");

        return $e;
    }

    private function sourceIds(): array
    {
        $r = $this->map->ListMapCopySources($this->copyReq($this->owner, null));
        $this->assertSame(0, $this->code($r), json_encode($r));

        return array_column($r['Sources'], 'EventCalendarDetailId');
    }

    private function retargetEventTo(int $parkId): void
    {
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'event SET park_id = ' . $parkId . ' WHERE event_id = ' . $this->event['event_id']);
    }

    public function testMapWithNoScheduleItemsIsListed(): void
    {
        [$bare] = $this->sourceWithMap();   // a real map and markers, and no schedule item
        $this->assertContains($bare['detail_id'], $this->sourceIds());
        $r = $this->map->CopyMapFrom($this->copyReq($this->owner, $bare['detail_id']));
        $this->assertSame(0, $this->code($r), json_encode($r));
    }

    public function testParkTargetSeesItsParkAndKingdomLevelButNotOtherParks(): void
    {
        $k = $this->fixture->firstKingdomId();
        $p = $this->fixture->firstParkId();
        $mine = $this->mappedEventIn($k, $p, 'esm-sc-mine');
        $kingdomLevel = $this->mappedEventIn($k, 0, 'esm-sc-kl');
        $ids = $this->sourceIds();
        $this->assertContains($mine['detail_id'], $ids);
        $this->assertContains($kingdomLevel['detail_id'], $ids);

        $sib = $this->siblingPark();
        if ($sib !== null) {
            $other = $this->mappedEventIn($k, $sib, 'esm-sc-sib');
            $this->assertNotContains($other['detail_id'], $this->sourceIds());
            $this->assertNotSame(0, $this->code($this->map->CopyMapFrom($this->copyReq($this->owner, $other['detail_id']))));
            $this->assertNull($this->row());
        }
        $fp = $this->foreignPark();
        if ($fp !== null) {
            $foreign = $this->mappedEventIn($fp['kingdom'], $fp['park'], 'esm-sc-for');
            $foreignKl = $this->mappedEventIn($fp['kingdom'], 0, 'esm-sc-forkl');
            $ids = $this->sourceIds();
            $this->assertNotContains($foreign['detail_id'], $ids);
            $this->assertNotContains($foreignKl['detail_id'], $ids);
            $this->assertNotSame(0, $this->code($this->map->CopyMapFrom($this->copyReq($this->owner, $foreign['detail_id']))));
            $this->assertNull($this->row());
        }
    }

    public function testKingdomTargetSeesEveryParkOfItsKingdomButNoOtherKingdom(): void
    {
        $k = $this->fixture->firstKingdomId();
        $this->retargetEventTo(0);
        $atPark = $this->mappedEventIn($k, $this->fixture->firstParkId(), 'esm-kt-park');
        $kingdomLevel = $this->mappedEventIn($k, 0, 'esm-kt-kl');
        $ids = $this->sourceIds();
        $this->assertContains($atPark['detail_id'], $ids);
        $this->assertContains($kingdomLevel['detail_id'], $ids);
        $sib = $this->siblingPark();
        if ($sib !== null) {
            $this->assertContains($this->mappedEventIn($k, $sib, 'esm-kt-sib')['detail_id'], $this->sourceIds());
        }
        $fp = $this->foreignPark();
        if ($fp !== null) {
            $foreign = $this->mappedEventIn($fp['kingdom'], $fp['park'], 'esm-kt-for');
            $this->assertNotContains($foreign['detail_id'], $this->sourceIds());
            $this->assertNotSame(0, $this->code($this->map->CopyMapFrom($this->copyReq($this->owner, $foreign['detail_id']))));
        }
        // In scope, so the only refusal is the missing file of this fake map, never the scope check.
        $r = $this->map->CopyMapFrom($this->copyReq($this->owner, $atPark['detail_id']));
        $this->assertNotSame(ServiceErrorIds::NoAuthorization, $r['Status']);
    }

    public function testTargetFutureDraftAndNoMapAreNotListedAndSiblingOccurrencesAre(): void
    {
        $k = $this->fixture->firstKingdomId();
        $p = $this->fixture->firstParkId();
        $future = $this->mappedEventIn($k, $p, 'esm-f', -10);
        $draft = $this->mappedEventIn($k, $p, 'esm-d', 60, 'draft');
        $ids = $this->sourceIds();
        $this->assertNotContains($future['detail_id'], $ids);
        $this->assertNotContains($draft['detail_id'], $ids);
        $this->assertNotContains($this->event['detail_id'], $ids);
        $this->assertNotSame(0, $this->code($this->map->CopyMapFrom($this->copyReq($this->owner, $draft['detail_id']))));

        // The target's own map never lists itself; another past occurrence of the same event does.
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "event_sitemap (event_calendardetail_id, ext, token, width, height, uploaded_by)
            VALUES (" . $this->event['detail_id'] . ", 'jpg', '" . bin2hex(random_bytes(8)) . "', 100, 100, 1)");
        $sibling = $this->fixture->createDetailOnEvent($this->event['event_id'], date('Y-m-d H:i:s', strtotime('-30 days')), date('Y-m-d H:i:s', strtotime('-30 days +6 hours')));
        $this->detailIds[] = $sibling;
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "event_sitemap (event_calendardetail_id, ext, token, width, height, uploaded_by)
            VALUES (" . $sibling . ", 'jpg', '" . bin2hex(random_bytes(8)) . "', 100, 100, 1)");
        $ids = $this->sourceIds();
        $this->assertNotContains($this->event['detail_id'], $ids);
        $this->assertContains($sibling, $ids);
    }

    public function testSourcesAreNewestFirstAndCappedAfterTheMapFilter(): void
    {
        $k = $this->fixture->firstKingdomId();
        $p = $this->fixture->firstParkId();
        $old = $this->mappedEventIn($k, $p, 'esm-o1', 300);
        $mid = $this->mappedEventIn($k, $p, 'esm-o2', 200);
        $new = $this->mappedEventIn($k, $p, 'esm-o3', 100);
        // Newer events without a map must not use up the cap.
        for ($i = 0; $i < 3; $i++) {
            $n = $this->fixture->createPastPublishedEventAtPark($p, $k, 'esm-nm' . $i);
            $this->detailIds[] = $n['detail_id'];
        }
        $mine = array_values(array_intersect($this->sourceIds(), [$old['detail_id'], $mid['detail_id'], $new['detail_id']]));
        $this->assertSame([$new['detail_id'], $mid['detail_id'], $old['detail_id']], $mine);

        $capped = new class () extends EventSiteMap {
            protected const COPY_SOURCES_LIMIT = 1;
        };
        $r = $capped->ListMapCopySources($this->copyReq($this->owner, null));
        $this->assertCount(1, $r['Sources']);
    }
}
