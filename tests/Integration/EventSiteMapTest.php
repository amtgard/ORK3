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
            'too many pixels' => [fn () => EventSiteMapImages::pngHeaderOnly(8000, 6000), 'That image has too many pixels (max 40 megapixels).'],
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
}
