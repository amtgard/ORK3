<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Characterization tests for EventAjax SetEventHeraldry lib path (T-LIB-09).
 */
final class HeraldryServiceTest extends TestCase
{
    private EventPlanningFixture $fixture;

    private Heraldry $heraldry;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }

        unset($_SESSION['is_authorized_mundane_id']);

        $this->fixture = EventPlanningFixture::create();
        $this->heraldry = new Heraldry();
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);

        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    public function testSetEventHeraldryRejectsUnauthorized(): void
    {
        $ctx = $this->fixture->createPublishedEvent('heraldry-unauth');

        $r = $this->heraldry->SetEventHeraldry([
            'Token' => '',
            'EventId' => $ctx['event_id'],
        ]);

        $this->assertSame(ServiceErrorIds::NoAuthorization, $r['Status']);
    }

    public function testSetEventHeraldryRejectsInvalidEvent(): void
    {
        $grantor = $this->fixture->createGrantorWithAuth(AUTH_ADMIN, 0, AUTH_ADMIN, 'heraldry-global');

        unset($_SESSION['is_authorized_mundane_id']);
        $r = $this->heraldry->SetEventHeraldry([
            'Token' => $grantor['token'],
            'EventId' => 999999999,
            'HeraldryUrl' => '',
        ]);

        $this->assertSame(ServiceErrorIds::InvalidParameter, $r['Status']);
    }

    public function testSetEventHeraldryAuthorizedWithoutImage(): void
    {
        $ctx = $this->fixture->createPublishedEvent('heraldry-auth');
        $grantor = $this->fixture->createGrantorWithAuth(
            AUTH_EVENT,
            $ctx['event_id'],
            AUTH_EDIT,
            'heraldry-editor',
        );

        unset($_SESSION['is_authorized_mundane_id']);
        $r = $this->heraldry->SetEventHeraldry([
            'Token' => $grantor['token'],
            'EventId' => $ctx['event_id'],
            'HeraldryUrl' => '',
        ]);

        $this->assertSame(0, $r['Status']);
    }

    /** A transparent PNG of exactly $bytes bytes (padding after IEND is ignored). */
    private function png(int $bytes = 0): string
    {
        $im = imagecreatetruecolor(20, 20);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 10, 20, 30, 60));
        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();

        return base64_encode(str_pad($png, max($bytes, strlen($png)), "\0"));
    }

    /** @return array{0:string,1:array<string,mixed>} the event's file base and a request for it */
    private function eventUpload(string $tag): array
    {
        $ctx = $this->fixture->createPublishedEvent($tag);
        $grantor = $this->fixture->createGrantorWithAuth(AUTH_EVENT, $ctx['event_id'], AUTH_EDIT, $tag);
        unset($_SESSION['is_authorized_mundane_id']);

        return [
            DIR_EVENT_HERALDRY . sprintf('%05d', $ctx['event_id']),
            ['Token' => $grantor['token'], 'EventId' => $ctx['event_id'], 'HeraldryMimeType' => 'image/png'],
        ];
    }

    private function hasHeraldry(int $eventId): int
    {
        global $DB;
        $DB->Clear();
        $row = $DB->DataSet('SELECT has_heraldry FROM ' . DB_PREFIX . 'event WHERE event_id = ' . $eventId);
        $this->assertTrue($row && $row->Next());

        return (int) $row->has_heraldry;
    }

    public function testAHeraldryOfOneAndAHalfMegabytesIsStored(): void
    {
        [$base, $request] = $this->eventUpload('heraldry-big');
        try {
            $r = $this->heraldry->SetEventHeraldry($request + ['Heraldry' => $this->png(1572864)]);
            $this->assertSame(ServiceErrorIds::Success, $r['Status'], (string) ($r['Detail'] ?? ''));
            $this->assertFileExists($base . '.png');
            $this->assertFileExists($base . '-s.png');
            $this->assertSame(1, $this->hasHeraldry((int) $request['EventId']));

            unset($_SESSION['is_authorized_mundane_id']);
            $this->assertSame(ServiceErrorIds::Success, $this->heraldry->RemoveEventHeraldry($request)['Status']);
            $this->assertSame([], glob($base . '*'));
        } finally {
            ImageUpload::removeStored($base);
        }
    }

    public function testARefusedHeraldryIsReportedAndChangesNothing(): void
    {
        [$base, $request] = $this->eventUpload('heraldry-refused');
        foreach ([$this->png(ImageUpload::MAX_BYTES + 1), base64_encode('not an image')] as $bad) {
            $r = $this->heraldry->SetEventHeraldry($request + ['Heraldry' => $bad]);
            $this->assertSame(ServiceErrorIds::InvalidParameter, $r['Status']);
            $this->assertNotEmpty($r['Detail']);
        }
        $r = $this->heraldry->SetEventHeraldry(['HeraldryMimeType' => 'application/pdf'] + $request + ['Heraldry' => $this->png()]);
        $this->assertSame(ServiceErrorIds::InvalidParameter, $r['Status']);
        $this->assertFileDoesNotExist($base . '.png');
        $this->assertFileDoesNotExist($base . '.jpg');
        $this->assertSame(0, $this->hasHeraldry((int) $request['EventId']));
    }

    public function testRemovingPlayerHeraldryRemovesThePngToo(): void
    {
        $player = $this->fixture->createGrantorWithoutAuth('heraldry-png');
        $request = ['Token' => $player['token'], 'MundaneId' => $player['mundane_id']];
        $base = DIR_PLAYER_HERALDRY . sprintf('%06d', $player['mundane_id']);
        unset($_SESSION['is_authorized_mundane_id']);
        try {
            $r = $this->heraldry->SetPlayerHeraldry($request + ['Heraldry' => $this->png()]);
            $this->assertSame(ServiceErrorIds::Success, $r['Status'], (string) ($r['Detail'] ?? ''));
            $this->assertFileExists($base . '.png');
            $this->assertFileExists($base . '-s.png');

            unset($_SESSION['is_authorized_mundane_id']);
            $r = $this->heraldry->RemovePlayerHeraldry($request);
            $this->assertSame(ServiceErrorIds::Success, $r['Status']);
            $this->assertFileDoesNotExist($base . '.png');
            $this->assertFileDoesNotExist($base . '-s.png');
        } finally {
            ImageUpload::removeStored($base);
        }
    }

    public function testARefusedPlayerImageIsReportedAndABigOneStored(): void
    {
        $player = $this->fixture->createGrantorWithoutAuth('image-self');
        $request = ['Token' => $player['token'], 'MundaneId' => $player['mundane_id']];
        $base = DIR_PLAYER_IMAGE . sprintf('%06d', $player['mundane_id']);
        unset($_SESSION['is_authorized_mundane_id']);
        try {
            $domain = new Player();
            $r = $domain->SetImage($request + ['Image' => base64_encode('not an image'), 'ImageMimeType' => 'image/png']);
            $this->assertSame(ServiceErrorIds::InvalidParameter, $r['Status']);
            $this->assertFileDoesNotExist($base . '.png');

            unset($_SESSION['is_authorized_mundane_id']);
            $r = $domain->SetImage($request + ['Image' => $this->png(1572864), 'ImageMimeType' => 'image/png']);
            $this->assertSame(ServiceErrorIds::Success, $r['Status'], (string) ($r['Detail'] ?? ''));
            $this->assertFileExists($base . '.png');
            $this->assertFileExists($base . '-s.png');

            unset($_SESSION['is_authorized_mundane_id']);
            $r = $domain->RemoveImage($request);
            $this->assertSame(ServiceErrorIds::Success, $r['Status']);
            $this->assertSame([], glob($base . '*'));
        } finally {
            ImageUpload::removeStored($base);
        }
    }
}
