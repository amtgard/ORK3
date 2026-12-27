<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner attachment storage (ImpPlanFile), the shared
 * ImpPlanBase helpers, and the ImpPlanFixture fill helpers. Files land under
 * DIR_IMP . 'plan/', which the test config points at a temp directory.
 */
final class ImpPlanFileTest extends TestCase
{
    use ImpPlanFixture;

    private ImpPlanFile $files;

    /** @var list<string> */
    private array $keys = [];

    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->files = new ImpPlanFile();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
    }

    protected function tearDown(): void
    {
        foreach ($this->keys as $key) {
            $this->files->delete($key);
        }
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        if (isset($this->pdo)) {
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    // -----------------------------------------------------------------------
    // ImpPlanFile
    // -----------------------------------------------------------------------

    public function testStoreImageReencodesToJpegMakesAThumbAndFlattensAlpha(): void
    {
        $r = $this->files->storeImage($this->pngWithAlpha(), 'image/png');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->keys[] = $r['FileKey'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $r['FileKey']);

        $full = $this->files->path($r['FileKey'], 'full');
        $thumb = $this->files->path($r['FileKey'], 'thumb');
        $this->assertNotNull($full);
        $this->assertNotNull($thumb);
        $this->assertSame(IMAGETYPE_JPEG, getimagesize($full)[2]);
        $this->assertSame(IMAGETYPE_JPEG, getimagesize($thumb)[2]);
        $this->assertLessThanOrEqual(ImpPlanFile::THUMB_EDGE, max(getimagesize($thumb)[0], getimagesize($thumb)[1]));
        $this->assertStringContainsString('/plan/' . date('Ym') . '/', $full);
        $this->assertSame([900, 600], [$r['Width'], $r['Height']]);
        $this->assertSame(filesize($full), $r['Bytes']);

        // The transparent half became white, not black.
        $gd = imagecreatefromjpeg($full);
        $c = imagecolorsforindex($gd, imagecolorat($gd, 800, 300));
        $this->assertGreaterThan(240, $c['red']);
        $this->assertGreaterThan(240, $c['green']);
        $this->assertGreaterThan(240, $c['blue']);
        $c = imagecolorsforindex($gd, imagecolorat($gd, 100, 300));
        $this->assertLessThan(60, $c['red']);
    }

    public function testStoreImageStripsExifAndKeepsAJpegUnderTheCeiling(): void
    {
        $src = $this->jpegFile(1080, 1350);
        $r = $this->files->storeImage($src, 'image/jpeg');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->keys[] = $r['FileKey'];
        $this->assertSame([1080, 1350], [$r['Width'], $r['Height']]);
        $this->assertLessThanOrEqual(ImpPlanFile::MAX_BYTES, $r['Bytes']);
        $this->assertStringNotContainsString('Exif', (string) file_get_contents($this->files->path($r['FileKey'], 'full')));
    }

    public function testRefusesNonImagesOversizeAndFakePdfs(): void
    {
        $f = $this->files;
        $r = $f->storeImage($this->textFile(), 'image/jpeg');
        $this->assertSame(1, $r['Status']);
        $this->assertSame("That file couldn't be read as an image.", $r['Error']);
        $this->assertSame(ImpPlanFile::sizeError(), $f->storeImage($this->bigFile(5242881), 'image/jpeg')['Error']);
        $this->assertSame('Files must be 5 MB or smaller.', ImpPlanFile::sizeError());
        $this->assertSame('Upload a JPEG, PNG or WebP image.', $f->storeImage($this->jpegFile(20, 20), 'image/gif')['Error']);
        $this->assertSame('Upload a JPEG, PNG or WebP image.', $f->storeImage($this->gifFile(), 'image/png')['Error']);
        $this->assertSame(1, $f->storeImage('/no/such/file', 'image/jpeg')['Status']);

        $r = $f->storePdf($this->textFile());
        $this->assertSame(1, $r['Status']);
        $this->assertSame('That file is not a PDF.', $r['Error']);
        $this->assertSame(ImpPlanFile::sizeError(), $f->storePdf($this->bigFile(5242881, "%PDF-1.4\n"))['Error']);
        $this->assertSame([], $this->stored(), 'A refused file leaves nothing behind.');
    }

    public function testStorePdfKeepsTheBytes(): void
    {
        $bytes = "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n";
        $r = $this->files->storePdf($this->tmpFile($bytes));
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->keys[] = $r['FileKey'];
        $this->assertSame(strlen($bytes), $r['Bytes']);
        $full = $this->files->path($r['FileKey'], 'full');
        $this->assertStringEndsWith($r['FileKey'] . '.pdf', (string) $full);
        $this->assertSame($bytes, file_get_contents($full));
        $this->assertNull($this->files->path($r['FileKey'], 'thumb'));
    }

    public function testCopyAndDelete(): void
    {
        $r = $this->files->storeImage($this->jpegFile(640, 480), 'image/jpeg');
        $this->assertSame(0, $r['Status']);
        $this->keys[] = $r['FileKey'];

        $copy = $this->files->copy($r['FileKey']);
        $this->assertNotNull($copy);
        $this->keys[] = $copy;
        $this->assertNotSame($r['FileKey'], $copy);
        foreach (['full', 'thumb'] as $v) {
            $this->assertNotNull($this->files->path($copy, $v), $v);
            $this->assertSame(file_get_contents($this->files->path($r['FileKey'], $v)), file_get_contents($this->files->path($copy, $v)));
        }

        $pdf = $this->files->storePdf($this->tmpFile("%PDF-1.7\n%%EOF\n"));
        $this->keys[] = $pdf['FileKey'];
        $pdfCopy = $this->files->copy($pdf['FileKey']);
        $this->assertNotNull($pdfCopy);
        $this->keys[] = $pdfCopy;
        $this->assertStringEndsWith('.pdf', (string) $this->files->path($pdfCopy, 'full'));

        $this->assertSame([], $this->files->delete($r['FileKey']));
        $this->assertNull($this->files->path($r['FileKey'], 'full'));
        $this->assertNull($this->files->path($r['FileKey'], 'thumb'));
        $this->assertNotNull($this->files->path($copy, 'full'), 'Deleting the original leaves the copy.');

        $this->assertNull($this->files->copy(str_repeat('0', 32)), 'Nothing to copy.');
        $this->assertNull($this->files->copy('../../etc/passwd'));
        $this->assertNull($this->files->path('../x', 'full'));
        $this->assertNull($this->files->path($copy, 'display'));
        $this->assertSame([], $this->files->delete('not-a-key'));
    }

    public function testStoredFilesGroupsByKey(): void
    {
        $r = $this->files->storeImage($this->jpegFile(300, 200), 'image/jpeg');
        $this->keys[] = $r['FileKey'];
        $stored = $this->stored();
        $this->assertArrayHasKey($r['FileKey'], $stored);
        $this->assertCount(2, $stored[$r['FileKey']]);
        $this->assertGreaterThan(0, $stored[$r['FileKey']][0]['mtime']);
    }

    // -----------------------------------------------------------------------
    // ImpPlanBase
    // -----------------------------------------------------------------------

    public function testBaseValidators(): void
    {
        $b = $this->base();
        $this->assertTrue($b->call('validDate', '2028-02-29'));
        $this->assertFalse($b->call('validDate', '2027-02-29'));
        $this->assertFalse($b->call('validDate', '1999-12-31'));
        $this->assertFalse($b->call('validDate', '2101-01-01'));
        $this->assertFalse($b->call('validDate', '2026-1-05'));
        $this->assertFalse($b->call('validDate', '2026-12-07 '));
        $this->assertTrue($b->call('validTime', '00:00'));
        $this->assertTrue($b->call('validTime', '23:59'));
        $this->assertFalse($b->call('validTime', '24:00'));
        $this->assertFalse($b->call('validTime', '7:00'));
        $this->assertFalse($b->call('validTime', '07:00:00'));
        $this->assertSame('Héllo', $b->call('clip', '  Héllo world ', 5));
        $this->assertSame('https://example.com/a?b=1', $b->call('httpUrl', ' https://example.com/a?b=1 ', 255));
        $this->assertSame('', $b->call('httpUrl', 'javascript:alert(1)', 255));
        $this->assertSame('', $b->call('httpUrl', 'ftp://example.com', 255));
        $this->assertSame('', $b->call('httpUrl', 'https://', 255));
        $this->assertSame('', $b->call('httpUrl', 'https://example.com/' . str_repeat('a', 30), 20));
        $this->assertSame('2026-12-07 10:00:00', $b->call('nowUtc', '2026-12-07 10:00:00'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $b->call('nowUtc'));
    }

    public function testBaseTeamLogPersonaAndScope(): void
    {
        $this->setUpFixture();
        $k = $this->kingdom('planK');
        $y = $this->park($k, 'planY');
        $this->impEnable($k);
        $kOfficer = $this->player('planKOff', $y, $k);
        $this->officer($kOfficer, AUTH_KINGDOM, $k);
        $yOfficer = $this->player('planYOff', $y, $k);
        $this->officer($yOfficer, AUTH_PARK, $y);
        $yMember = $this->player('planYMem', $y, $k);
        $this->impMember($k, $y, $yMember);
        $outsider = $this->player('planOut', $y, $k);

        $b = $this->base();
        $this->assertTrue($b->call('isExactTeam', $yOfficer, $k, $y));
        $this->assertTrue($b->call('isExactTeam', $yMember, $k, $y));
        $this->assertFalse($b->call('isExactTeam', $kOfficer, $k, $y), 'Climbed authority does not open the exact team.');
        // An Amtgard lead isn't an ORK admin.
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (0, 0, ?, 'lead', 0, NOW())")->execute([$kOfficer]);
        ImpAccess::forget();
        $this->assertFalse($b->call('isExactTeam', $kOfficer, $k, $y), 'Nor does being an Amtgard lead.');
        $this->assertTrue($b->call('isExactTeam', $kOfficer, $k, 0));
        $this->assertFalse($b->call('isExactTeam', $yOfficer, $k, 0));
        $this->assertFalse($b->call('isExactTeam', $outsider, $k, $y));

        $b->setActor($kOfficer);
        $this->assertTrue($b->call('isManagerHere', $k, $y));
        $this->assertSame(0, $b->call('need', $k, $y, ImpAccess::NEED_MANAGE)['Status']);
        $b->setActor($yMember);
        $this->assertFalse($b->call('isManagerHere', $k, $y));
        $this->assertSame(0, $b->call('need', $k, $y)['Status']);
        $this->assertSame(3, $b->call('need', $k, $y, ImpAccess::NEED_MANAGE)['Status']);
        $b->setActor($outsider);
        $this->assertSame(3, $b->call('need', $k, $y)['Status']);

        $this->assertSame('T11SHARE planYMem', $b->call('personaOf', $yMember));
        $this->assertSame('', $b->call('personaOf', 0));
        $this->assertStringStartsWith('T11SHARE planY ', $b->call('scopeName', $k, $y));
        $this->assertSame('Amtgard', $b->call('scopeName', 0, 0));

        $b->setActor($yOfficer);
        $b->call('planLog', 'item', 4242, 'status', ['from' => 'draft', 'to' => 'ready', 'title' => 'Fête'], $k, $y);
        $row = $this->pdo->query('SELECT * FROM ' . DB_PREFIX . "imp_plan_log WHERE park_id = {$y} AND entity_id = 4242")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertSame('item', $row['entity']);
        $this->assertSame('status', $row['action']);
        $this->assertSame($yOfficer, (int) $row['actor_id']);
        $this->assertSame(['from' => 'draft', 'to' => 'ready', 'title' => 'Fête'], json_decode($row['detail'], true));
        $this->assertLessThan(120, abs(strtotime($row['logged_at'] . ' UTC') - time()), 'logged_at is UTC.');
    }

    // -----------------------------------------------------------------------
    // ImpPlanFixture
    // -----------------------------------------------------------------------

    public function testFixtureHelpersInsertAndCleanUp(): void
    {
        $this->setUpFixture();
        $k = $this->kingdom('planFxK');
        $y = $this->park($k, 'planFxY');
        $this->impEnable($k);
        $u = $this->player('planFxU', $y, $k);
        $this->officer($u, AUTH_PARK, $y);
        $p = DB_PREFIX;

        [$eventId, $detailId] = $this->planEvent($k, $y, 'Spring War', '2027-04-10', '2027-04-12', 'draft', 'Coronation');
        $ev = $this->pdo->query("SELECT e.kingdom_id, e.park_id, e.name, e.status, d.event_start, d.event_end, d.event_type
                                   FROM {$p}event e JOIN {$p}event_calendardetail d ON d.event_id = e.event_id
                                  WHERE d.event_calendardetail_id = {$detailId}")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame([$k, $y, 'Spring War', 'draft', '2027-04-10 00:00:00', '2027-04-12 00:00:00', 'Coronation'], [
            (int) $ev['kingdom_id'], (int) $ev['park_id'], $ev['name'], $ev['status'], $ev['event_start'], $ev['event_end'], $ev['event_type'],
        ]);

        $channel = $this->planChannel($k, $y, 'instagram', 'Park Instagram');
        $this->assertSame('instagram', $this->pdo->query("SELECT platform FROM {$p}imp_plan_channel WHERE imp_plan_channel_id = {$channel}")->fetchColumn());

        $item = $this->planItem($k, $y, $u, ['title' => 'Save the date', 'plan_date' => '2027-03-01', 'status' => 'ready']);
        $it = $this->pdo->query("SELECT * FROM {$p}imp_plan_item WHERE imp_plan_item_id = {$item}")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['Save the date', '2027-03-01', 'ready', $u, $k, $y], [
            $it['title'], $it['plan_date'], $it['status'], (int) $it['created_by'], (int) $it['kingdom_id'], (int) $it['park_id'],
        ]);

        $jpeg = $this->planJpeg(200, 250);
        $this->assertSame([200, 250, IMAGETYPE_JPEG], array_slice(getimagesize($jpeg), 0, 3));

        $photo = $this->planPhoto($k, $y, $u, true);
        $this->assertSame(1, (int) $this->pdo->query("SELECT credit_required FROM {$p}imp_photo WHERE imp_photo_id = {$photo}")->fetchColumn());
        $photoKey = (string) $this->pdo->query("SELECT file_key FROM {$p}imp_photo WHERE imp_photo_id = {$photo}")->fetchColumn();

        // An attachment with a stored file, and a planner notification.
        $stored = $this->files->storeImage($this->planJpeg(), 'image/jpeg');
        $this->assertSame(0, $stored['Status']);
        $this->pdo->exec("INSERT INTO {$p}imp_plan_asset (imp_plan_item_id, kind, origin, file_key, created_by, created_at)
                          VALUES ({$item}, 'image', 'upload', '{$stored['FileKey']}', {$u}, NOW())");
        $this->pdo->exec("INSERT INTO {$p}notification (mundane_id, type, message) VALUES ({$u}, 'imp_plan', 'Did this go out?')");

        $this->planCleanup();

        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$p}event WHERE event_id = {$eventId}")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$p}event_calendardetail WHERE event_calendardetail_id = {$detailId}")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$p}imp_plan_channel WHERE imp_plan_channel_id = {$channel}")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$p}imp_plan_item WHERE imp_plan_item_id = {$item}")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$p}imp_plan_asset WHERE imp_plan_item_id = {$item}")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$p}imp_photo WHERE imp_photo_id = {$photo}")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$p}notification WHERE mundane_id = {$u} AND type = 'imp_plan'")->fetchColumn());
        $this->assertNull($this->files->path($stored['FileKey'], 'full'), 'Stored attachment files are unlinked.');
        $this->assertNull((new ImpMedia())->path($photoKey, 'master'), 'Library files of planPhoto() are unlinked.');
        $this->assertFileDoesNotExist($jpeg);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** An object that uses ImpPlanBase and exposes its private helpers. */
    private function base(): object
    {
        return new class () {
            use ImpPlanBase;

            public function __construct()
            {
                global $DB;
                $this->db = $DB;
            }

            public function call(string $method, ...$args)
            {
                return $this->{$method}(...$args);
            }
        };
    }

    /** @return array<string, list<array{path:string, mtime:int}>> only this test's keys */
    private function stored(): array
    {
        return array_intersect_key($this->files->storedFiles(), array_flip($this->keys));
    }

    private function tmpFile(string $bytes = ''): string
    {
        $f = tempnam(sys_get_temp_dir(), 'impplan');
        file_put_contents($f, $bytes);
        $this->tmp[] = $f;
        return $f;
    }

    private function textFile(): string
    {
        return $this->tmpFile("Just some text, not an image.\n");
    }

    private function bigFile(int $bytes, string $head = ''): string
    {
        return $this->tmpFile($head . str_repeat('A', $bytes - strlen($head)));
    }

    private function jpegFile(int $w, int $h): string
    {
        $gd = imagecreatetruecolor($w, $h);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 30, 120, 200));
        $f = $this->tmpFile();
        imagejpeg($gd, $f, 90);
        imagedestroy($gd);
        return $f;
    }

    private function gifFile(): string
    {
        $gd = imagecreatetruecolor(10, 10);
        $f = $this->tmpFile();
        imagegif($gd, $f);
        imagedestroy($gd);
        return $f;
    }

    /** 900x600 PNG: the left half opaque near-black, the right half fully transparent. */
    private function pngWithAlpha(): string
    {
        $gd = imagecreatetruecolor(900, 600);
        imagealphablending($gd, false);
        imagesavealpha($gd, true);
        imagefill($gd, 0, 0, imagecolorallocatealpha($gd, 0, 0, 0, 127));
        imagefilledrectangle($gd, 0, 0, 449, 599, imagecolorallocatealpha($gd, 20, 20, 20, 0));
        $f = $this->tmpFile();
        imagepng($gd, $f);
        imagedestroy($gd);
        return $f;
    }
}
