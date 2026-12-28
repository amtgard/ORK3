<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * IMP Brand marks: ImpBrandMedia::process (alpha, JPEG, WebP, SVG and text
 * refused, the 5 MB ceiling, EXIF stripped, three files under brand/), the
 * attestation, the six-mark limit, version replace, the linked ORK heraldry
 * row, blazon rules, the internal-primary rule and whole-mark removal.
 *
 * Org tree: kingdom K (IMP on) with park Y. yOfficer manages Y; memberY
 * holds a member grant at (K,Y).
 */
final class ImpBrandMarkTest extends TestCase
{
    use ImpBrandFixture;

    private int $K = 0;

    private int $Y = 0;

    private int $yOfficer = 0;

    private int $memberY = 0;

    /** Heraldry files this test wrote. @var list<string> */
    private array $heraldryFiles = [];

    /** true when this test created DIR_PARK_HERALDRY (tearDown removes it). */
    private bool $madeHeraldryDir = false;

    /** Keys process() stored outside any mark row. @var list<string> */
    private array $looseKeys = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('brMkK');
        $this->Y = $this->park($this->K, 'brMkY');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('brMkYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('brMkM', $this->Y, $this->K);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())")
            ->execute([$this->K, $this->Y, $this->memberY]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $media = new ImpBrandMedia();
            foreach ($this->fileKeysOfScope() as $key) {
                $media->delete($key);
            }
            foreach ($this->looseKeys as $key) {
                $media->delete($key);
            }
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::brand%' AND by_whom_id = " . (int) $this->yOfficer);
        }
        foreach ($this->heraldryFiles as $f) {
            @unlink($f);
        }
        if ($this->madeHeraldryDir) {
            @rmdir(DIR_PARK_HERALDRY);
        }
        $this->impBrandCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function y(): ImpBrand
    {
        $b = new ImpBrand();
        $b->setActor($this->yOfficer);
        return $b;
    }

    /** @return list<string> */
    private function fileKeysOfScope(): array
    {
        $px = DB_PREFIX;
        $st = $this->pdo->prepare(
            "SELECT f.file_key FROM {$px}imp_brand_mark_file f
               JOIN {$px}imp_brand_mark m ON m.imp_brand_mark_id = f.imp_brand_mark_id
              WHERE m.kingdom_id = ? OR m.park_id = ?"
        );
        $st->execute([$this->K, $this->Y]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    private function brandRoot(): string
    {
        return (defined('DIR_IMP') ? DIR_IMP : DIR_ASSETS . 'imp/') . 'brand/';
    }

    /** Every stored brand file now on disk. @return list<string> */
    private function brandFiles(): array
    {
        return glob($this->brandRoot() . '*/*') ?: [];
    }

    private function processed(array $r): array
    {
        if (($r['FileKey'] ?? '') !== '') {
            $this->looseKeys[] = $r['FileKey'];
        }
        return $r;
    }

    private function svgFile(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'impbrandsvg');
        file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>');
        return $this->brandTempFiles[] = $path;
    }

    private function textFile(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'impbrandtxt');
        file_put_contents($path, "just some words\n");
        return $this->brandTempFiles[] = $path;
    }

    private function bigFile(int $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'impbrandbig');
        file_put_contents($path, str_repeat("\0", $bytes));
        return $this->brandTempFiles[] = $path;
    }

    private function webpFile(): string
    {
        $im = imagecreatetruecolor(20, 10);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 10, 120, 40, 0));
        $path = (string) tempnam(sys_get_temp_dir(), 'impbrandwebp');
        imagewebp($im, $path, 90);
        imagedestroy($im);
        return $this->brandTempFiles[] = $path;
    }

    /** A JPEG with an APP1 Exif segment carrying an Orientation tag and a marker string. */
    private function exifJpeg(string $marker, int $orientation = 1): string
    {
        $jpg = (string) file_get_contents($this->tinyJpeg());
        // TIFF (big endian): one IFD0 entry, Orientation (0x0112) SHORT = $orientation.
        $tiff = "MM\x00\x2A\x00\x00\x00\x08"
            . "\x00\x01"
            . "\x01\x12\x00\x03\x00\x00\x00\x01" . pack('n', $orientation) . "\x00\x00"
            . "\x00\x00\x00\x00"
            . $marker;
        $payload = "Exif\x00\x00" . $tiff;
        $app1 = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
        $path = (string) tempnam(sys_get_temp_dir(), 'impbrandexif');
        file_put_contents($path, substr($jpg, 0, 2) . $app1 . substr($jpg, 2));
        return $this->brandTempFiles[] = $path;
    }

    private function upload(int $markId = 0, string $version = 'full', array $in = [], ?string $file = null): array
    {
        $in += ['Name' => 'Logo', 'Kind' => 'logo', 'Internal' => false, 'Attest' => true];
        return $this->y()->markUpload($this->K, $this->Y, $markId, $version, $in, $file ?? $this->tinyPng(true), 'image/png');
    }

    private function newMark(array $in = []): int
    {
        $r = $this->upload(0, 'full', $in);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertGreaterThan(0, $r['MarkId']);
        $this->assertGreaterThan(0, $r['FileId']);
        return (int) $r['MarkId'];
    }

    private function scalarQ(string $sql, array $args = [])
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    }

    private function fileRow(int $markId, string $version): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_brand_mark_file WHERE imp_brand_mark_id = ? AND version = ?');
        $st->execute([$markId, $version]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }

    private function own(): array
    {
        $r = $this->y()->own($this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return $r['Own'];
    }

    private function withParkHeraldry(): bool
    {
        if (!is_dir(DIR_PARK_HERALDRY)) {
            if (!@mkdir(DIR_PARK_HERALDRY, 0775, true)) {
                return false;
            }
            $this->madeHeraldryDir = true;
        }
        $path = DIR_PARK_HERALDRY . sprintf('%05d', $this->Y) . '.png';
        copy($this->tinyPng(false), $path);
        $this->heraldryFiles[] = $path;
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET has_heraldry = 1 WHERE park_id = ?')->execute([$this->Y]);
        return true;
    }

    // -----------------------------------------------------------------------
    // ImpBrandMedia
    // -----------------------------------------------------------------------

    public function testProcessKeepsPngAlphaRefusesSvgAndOversize(): void
    {
        $m = new ImpBrandMedia();
        $ok = $this->processed($m->process($this->tinyPng(true), 'image/png'));
        $this->assertSame(0, $ok['Status'], (string) $ok['Error']);
        $this->assertTrue($ok['Transparent']);
        $this->assertSame('png', $ok['Ext']);
        $this->assertSame(32, $ok['Width']);
        $this->assertSame(24, $ok['Height']);
        $this->assertGreaterThan(0, $ok['Bytes']);
        foreach (['master', 'display', 'thumb'] as $s) {
            $this->assertFileExists($m->path($ok['FileKey'], $s));
            $this->assertStringContainsString('/brand/' . date('Ym') . '/', (string) $m->path($ok['FileKey'], $s));
        }
        // The stored master still carries its transparent pixel.
        $im = imagecreatefrompng((string) $m->path($ok['FileKey'], 'master'));
        $this->assertSame(127, (imagecolorat($im, 0, 0) >> 24) & 0x7F);
        imagedestroy($im);

        $opaque = $this->processed($m->process($this->tinyPng(false), 'image/png'));
        $this->assertSame(0, $opaque['Status']);
        $this->assertFalse($opaque['Transparent']);

        $this->assertSame('Upload a PNG, JPEG or WebP image. SVG files are not accepted.', $m->process($this->svgFile(), 'image/svg+xml')['Error']);
        $this->assertSame('Upload a PNG, JPEG or WebP image. SVG files are not accepted.', $m->process($this->svgFile(), 'image/png')['Error']);   // lying MIME
        $this->assertSame('Upload a PNG, JPEG or WebP image. SVG files are not accepted.', $m->process($this->textFile(), 'image/jpeg')['Error']);
        $this->assertSame(ImpBrandMedia::sizeError(), $m->process($this->bigFile(5242881), 'image/png')['Error']);
        $this->assertSame('Logos must be 5 MB or smaller.', ImpBrandMedia::sizeError());
        $this->assertSame("That file couldn't be read as an image.", $m->process('/nonexistent/brand.png', 'image/png')['Error']);
    }

    public function testJpegStaysJpegWebpIsAcceptedAndExifIsStripped(): void
    {
        $m = new ImpBrandMedia();
        $jpg = $this->processed($m->process($this->exifJpeg('SECRETCAMERA'), 'image/jpeg'));
        $this->assertSame(0, $jpg['Status'], (string) $jpg['Error']);
        $this->assertSame('jpg', $jpg['Ext']);
        $this->assertFalse($jpg['Transparent']);
        $master = (string) $m->path($jpg['FileKey'], 'master');
        $this->assertStringEndsWith('.jpg', $master);
        $bytes = (string) file_get_contents($master);
        $this->assertStringNotContainsString('SECRETCAMERA', $bytes);
        $this->assertStringNotContainsString('Exif', $bytes);

        // Orientation 6 (rotate 90 clockwise) is applied: 32x24 is stored 24x32.
        $rot = $this->processed($m->process($this->exifJpeg('X', 6), 'image/jpeg'));
        $this->assertSame(0, $rot['Status']);
        $this->assertSame(24, $rot['Width']);
        $this->assertSame(32, $rot['Height']);

        if (function_exists('imagewebp')) {
            $webp = $this->processed($m->process($this->webpFile(), 'image/webp'));
            $this->assertSame(0, $webp['Status'], (string) $webp['Error']);
            $this->assertSame('png', $webp['Ext']);
            $this->assertStringEndsWith('.png', (string) $m->path($webp['FileKey'], 'master'));
        }

        // delete() removes all three files.
        $m->delete($jpg['FileKey']);
        foreach (['master', 'display', 'thumb'] as $s) {
            $this->assertNull($m->path($jpg['FileKey'], $s));
        }
        $this->assertNull($m->path('../../etc/passwd', 'master'));
    }

    // -----------------------------------------------------------------------
    // Uploads
    // -----------------------------------------------------------------------

    public function testAnUploadWithoutTheAttestationIsRefusedAndStoresNoFile(): void
    {
        $this->assertSame('This is not a photograph of people.', ImpBrand::MARK_ATTEST);
        $before = $this->brandFiles();
        foreach ([['Attest' => false], ['Attest' => 'true'], ['Attest' => 1]] as $in) {
            $r = $this->upload(0, 'full', $in);
            $this->assertSame(1, $r['Status']);
            $this->assertSame('Confirm this is not a photograph of people.', $r['Error']);
        }
        $r = $this->y()->markUpload($this->K, $this->Y, 0, 'full', ['Name' => 'Logo', 'Kind' => 'logo'], $this->tinyPng(true), 'image/png');
        $this->assertSame('Confirm this is not a photograph of people.', $r['Error']);
        $this->assertSame(0, (int) $this->scalarQ('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_brand_mark WHERE park_id = ?', [$this->Y]));
        $this->assertSame($before, $this->brandFiles());
    }

    public function testUploadStoresMarkAndFileAndLogsTheAttestation(): void
    {
        $r = $this->upload(0, 'full', ['Name' => '  Dragon   logo ', 'Kind' => 'wordmark']);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $markId = (int) $r['MarkId'];
        $file = $this->fileRow($markId, 'full');
        $this->assertNotNull($file);
        $this->assertSame((int) $r['FileId'], (int) $file['imp_brand_mark_file_id']);
        $this->assertSame('png', $file['ext']);
        $this->assertSame(1, (int) $file['transparent']);
        $this->assertFileExists((new ImpBrandMedia())->path($file['file_key'], 'master'));

        $marks = $this->own()['marks'];
        $this->assertCount(1, $marks);
        $this->assertSame('Dragon logo', $marks[0]['name']);
        $this->assertSame('wordmark', $marks[0]['kind']);
        $this->assertFalse($marks[0]['internal']);
        $this->assertNotNull($marks[0]['versions']['full']);

        $log = $this->y()->log($this->K, $this->Y)['Entries'];
        $this->assertSame('mark', $log[0]['element']);
        $after = json_decode($log[0]['after'], true);
        $this->assertTrue($after['attested']);
        $this->assertSame(ImpBrand::MARK_ATTEST, $after['attestation']);
        $this->assertSame(1, (int) $this->scalarQ('SELECT rev FROM ' . DB_PREFIX . 'imp_brand WHERE kingdom_id = ? AND park_id = ?', [$this->K, $this->Y]));

        // Name and kind rules for new marks.
        $this->assertSame('Give the logo a name (40 characters or fewer).', $this->upload(0, 'full', ['Name' => ''])['Error']);
        $this->assertSame('Give the logo a name (40 characters or fewer).', $this->upload(0, 'full', ['Name' => str_repeat('n', 41)])['Error']);
        $this->assertSame('Choose a kind: logo, name only, icon or heraldry.', $this->upload(0, 'full', ['Kind' => 'banner'])['Error']);
        // A new mark starts with its full-colour version.
        $this->assertSame(1, $this->upload(0, 'dark')['Status']);
        // A refused file surfaces process()'s message and stores nothing.
        $this->assertSame(
            'Upload a PNG, JPEG or WebP image. SVG files are not accepted.',
            $this->upload(0, 'full', [], $this->svgFile())['Error']
        );
        $this->assertCount(1, $this->own()['marks']);
    }

    public function testMembersAreDeniedEveryMarkWrite(): void
    {
        $markId = $this->newMark();
        $m = new ImpBrand();
        $m->setActor($this->memberY);
        $this->assertSame(3, $m->markUpload($this->K, $this->Y, 0, 'full', ['Name' => 'X', 'Kind' => 'logo', 'Attest' => true], $this->tinyPng(true), 'image/png')['Status']);
        $this->assertSame(3, $m->markSave($this->K, $this->Y, $markId, ['Name' => 'X'])['Status']);
        $this->assertSame(3, $m->markRemove($this->K, $this->Y, $markId)['Status']);
        $this->assertSame(3, $m->setPublic($this->K, $this->Y, true, true)['Status']);
        // Another scope's mark is not this scope's to touch.
        $other = $this->brandMark($this->K, 0, ['name' => 'Kingdom logo'], [['version' => 'full']]);
        $this->assertSame('That logo could not be found.', $this->y()->markSave($this->K, $this->Y, $other, ['Name' => 'Mine'])['Error']);
        $this->assertSame('That logo could not be found.', $this->y()->markRemove($this->K, $this->Y, $other)['Error']);
    }

    public function testSeventhMarkIsRefused(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->newMark(['Name' => 'Mark ' . $i]);
        }
        $r = $this->upload(0, 'full', ['Name' => 'Mark 7']);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('A group can have up to 6 logos.', $r['Error']);
        // A removed mark frees its place.
        $first = (int) $this->scalarQ('SELECT MIN(imp_brand_mark_id) FROM ' . DB_PREFIX . 'imp_brand_mark WHERE park_id = ?', [$this->Y]);
        $this->assertSame(0, $this->y()->markRemove($this->K, $this->Y, $first)['Status']);
        $this->newMark(['Name' => 'Mark 7']);
    }

    public function testReplacingAVersionRemovesTheOldFiles(): void
    {
        $media = new ImpBrandMedia();
        $markId = $this->newMark();
        $dark = $this->upload($markId, 'dark');
        $this->assertSame(0, $dark['Status'], (string) $dark['Error']);
        $old = $this->fileRow($markId, 'dark');
        $this->assertFileExists($media->path($old['file_key'], 'master'));

        $again = $this->upload($markId, 'dark', [], $this->tinyJpeg());
        $this->assertSame(0, $again['Status'], (string) $again['Error']);
        $this->assertNotSame($dark['FileId'], $again['FileId']);
        $new = $this->fileRow($markId, 'dark');
        $this->assertSame('jpg', $new['ext']);
        $this->assertNull($media->path($old['file_key'], 'master'));
        $this->assertNull($media->path($old['file_key'], 'thumb'));
        $this->assertFileExists($media->path($new['file_key'], 'master'));

        // The full version can be replaced too; mono added; 'nope' refused.
        $oldFull = $this->fileRow($markId, 'full');
        $this->assertSame(0, $this->upload($markId, 'full')['Status']);
        $this->assertNull($media->path($oldFull['file_key'], 'master'));
        $this->assertSame(0, $this->upload($markId, 'mono')['Status']);
        $this->assertSame(1, $this->upload($markId, 'nope')['Status']);
        $this->assertSame(3, (int) $this->scalarQ('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_brand_mark_file WHERE imp_brand_mark_id = ?', [$markId]));

        // Removing one version: dark goes, full alone cannot.
        $darkKey = $this->fileRow($markId, 'dark')['file_key'];
        $this->assertSame(0, $this->y()->markRemove($this->K, $this->Y, $markId, 'dark')['Status']);
        $this->assertNull($this->fileRow($markId, 'dark'));
        $this->assertNull($media->path($darkKey, 'master'));
        $this->assertSame(1, $this->y()->markRemove($this->K, $this->Y, $markId, 'dark')['Status']);
        $full = $this->y()->markRemove($this->K, $this->Y, $markId, 'full');
        $this->assertSame(1, $full['Status']);
        $this->assertNotNull($this->fileRow($markId, 'full'));
    }

    public function testOrkHeraldryRowIsCreatedOnFirstSaveAndRefusesAFullColourUpload(): void
    {
        $this->assertSame('There is no heraldry on the ORK profile yet.', $this->y()->markSave($this->K, $this->Y, -1, ['Blazon' => 'Azure'])['Error']);
        if (!$this->withParkHeraldry()) {
            $this->markTestSkipped('DIR_PARK_HERALDRY is missing.');
        }
        $this->assertSame(0, (int) $this->scalarQ('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_brand_mark WHERE park_id = ? AND source = 'ork'", [$this->Y]));
        $r = $this->y()->markSave($this->K, $this->Y, -1, ['Blazon' => 'Azure, a dragon Or', 'ClearSpace' => 'large', 'MinPx' => 96, 'MinIn' => 1.5]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $row = $this->pdo->query('SELECT * FROM ' . DB_PREFIX . "imp_brand_mark WHERE park_id = {$this->Y} AND source = 'ork'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('heraldry', $row['kind']);
        $park = (string) $this->scalarQ('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ?', [$this->Y]);
        $this->assertSame(mb_substr($park, 0, 31) . ' heraldry', $row['name']);
        $this->assertSame('Azure, a dragon Or', $row['blazon']);
        $this->assertSame('large', $row['clear_space']);
        $this->assertSame(96, (int) $row['min_px']);
        $this->assertEqualsWithDelta(1.5, (float) $row['min_in'], 0.001);
        $this->assertSame((int) $row['imp_brand_mark_id'], (int) $r['MarkId']);

        // A second save reuses the row.
        $this->assertSame(0, $this->y()->markSave($this->K, $this->Y, -1, ['MinPx' => 128])['Status']);
        $this->assertSame(1, (int) $this->scalarQ('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_brand_mark WHERE park_id = ? AND source = 'ork'", [$this->Y]));

        // Full-colour comes from the ORK; dark and one-colour upload.
        $full = $this->upload(-1, 'full');
        $this->assertSame(1, $full['Status']);
        $this->assertSame("The ORK heraldry's full-color image comes from the ORK profile.", $full['Error']);
        $dark = $this->upload(-1, 'dark');
        $this->assertSame(0, $dark['Status'], (string) $dark['Error']);
        $this->assertSame((int) $row['imp_brand_mark_id'], (int) $dark['MarkId']);
        $this->assertSame('heraldry', $this->own()['marks'][0]['kind']);
        $brand = $this->y()->resolve($this->K, $this->Y)['Brand'];
        $this->assertSame('orkh-p' . $this->Y, $brand['marks'][0]['id']);
        $this->assertNotNull($brand['marks'][0]['versions']['dark']);
        $this->assertSame('Azure, a dragon Or', $brand['marks'][0]['blazon']);

        // The linked heraldry is never internal and never anything but heraldry.
        $this->assertSame(1, $this->y()->markSave($this->K, $this->Y, -1, ['Internal' => true])['Status']);
        $this->assertSame(1, $this->y()->markSave($this->K, $this->Y, -1, ['Kind' => 'logo'])['Status']);
    }

    public function testBlazonOnlyOnHeraldryAndSettingLimits(): void
    {
        $markId = $this->newMark(['Kind' => 'logo']);
        $this->assertSame('Only heraldry has a blazon.', $this->y()->markSave($this->K, $this->Y, $markId, ['Blazon' => 'Gules'])['Error']);
        $this->assertSame(0, $this->y()->markSave($this->K, $this->Y, $markId, ['Kind' => 'heraldry', 'Blazon' => 'Gules, a lion Or'])['Status']);
        $this->assertSame('Gules, a lion Or', $this->own()['marks'][0]['blazon']);
        $this->assertSame('A blazon can be up to 500 characters.', $this->y()->markSave($this->K, $this->Y, $markId, ['Blazon' => str_repeat('b', 501)])['Error']);
        // Changing the kind away from heraldry drops the blazon.
        $this->assertSame(0, $this->y()->markSave($this->K, $this->Y, $markId, ['Kind' => 'icon'])['Status']);
        $this->assertSame('', $this->own()['marks'][0]['blazon']);

        $this->assertSame(1, $this->y()->markSave($this->K, $this->Y, $markId, ['ClearSpace' => 'huge'])['Status']);
        $this->assertSame(1, $this->y()->markSave($this->K, $this->Y, $markId, ['MinPx' => 50])['Status']);
        $this->assertSame(1, $this->y()->markSave($this->K, $this->Y, $markId, ['MinIn' => 3])['Status']);
        $this->assertSame(1, $this->y()->markSave($this->K, $this->Y, $markId, ['Name' => ''])['Status']);
        $r = $this->y()->markSave($this->K, $this->Y, $markId, ['ClearSpace' => 'medium', 'MinPx' => '48', 'MinIn' => '0.5', 'Name' => 'Icon']);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $m = $this->own()['marks'][0];
        $this->assertSame(['medium', 48, 0.5, 'Icon'], [$m['clearSpace'], $m['minPx'], $m['minIn'], $m['name']]);

        // A save that changes nothing writes no log row.
        $n = (int) $this->scalarQ('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_brand_log WHERE park_id = ?', [$this->Y]);
        $this->assertSame(0, $this->y()->markSave($this->K, $this->Y, $markId, ['Name' => 'Icon'])['Status']);
        $this->assertSame($n, (int) $this->scalarQ('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_brand_log WHERE park_id = ?', [$this->Y]));
    }

    public function testInternalPrimaryIsRefusedAndRemovingThePrimaryFallsBackToAuto(): void
    {
        $media = new ImpBrandMedia();
        $logo = $this->newMark(['Name' => 'Primary logo']);
        $this->newMark(['Name' => 'Second']);
        $this->assertSame(0, $this->y()->save($this->K, $this->Y, 'primary_mark', ['kind' => 'mark', 'id' => $logo])['Status']);

        $r = $this->y()->markSave($this->K, $this->Y, $logo, ['Internal' => true]);
        $this->assertSame(1, $r['Status']);
        $this->assertSame("The main logo can't be internal. Make another logo the main one first.", $r['Error']);
        $this->assertFalse($this->own()['marks'][0]['internal']);

        $this->y()->markUpload($this->K, $this->Y, $logo, 'dark', ['Attest' => true], $this->tinyPng(true), 'image/png');
        $keys = $this->pdo->query('SELECT file_key FROM ' . DB_PREFIX . "imp_brand_mark_file WHERE imp_brand_mark_id = {$logo}")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(2, $keys);

        $rm = $this->y()->markRemove($this->K, $this->Y, $logo);
        $this->assertSame(0, $rm['Status'], (string) $rm['Error']);
        $this->assertSame('removed', $this->scalarQ('SELECT status FROM ' . DB_PREFIX . 'imp_brand_mark WHERE imp_brand_mark_id = ?', [$logo]));
        $this->assertSame(0, (int) $this->scalarQ('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_brand_mark_file WHERE imp_brand_mark_id = ?', [$logo]));
        foreach ($keys as $key) {
            $this->assertNull($media->path($key, 'master'));
            $this->assertNull($media->path($key, 'display'));
        }
        $this->assertSame(['kind' => 'auto', 'id' => 0], $this->own()['primary']);
        $this->assertSame('mark', $this->y()->log($this->K, $this->Y)['Entries'][0]['element']);
        $this->assertSame(1, (int) $this->scalarQ(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Imp::brandMarkRemove' AND entity_id = ?",
            [$logo]
        ));
        // Gone means gone.
        $this->assertSame(1, $this->y()->markRemove($this->K, $this->Y, $logo)['Status']);
        $this->assertSame(1, $this->upload($logo, 'dark')['Status']);

        // A non-primary mark may be internal.
        $second = $this->own()['marks'][0]['id'];
        $this->assertSame(0, $this->y()->markSave($this->K, $this->Y, $second, ['Internal' => true])['Status']);
        $this->assertTrue($this->own()['marks'][0]['internal']);
    }

    public function testACommitThatFailsIsReportedAndKeepsTheFiles(): void
    {
        $r = $this->upload();
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $keys = $this->fileKeysOfScope();
        $paths = array_map(static fn (string $key): ?string => (new ImpBrandMedia())->path($key, 'master'), $keys);
        $b = $this->y();
        ImpFailingCommitDb::on($b);
        $in = ['Name' => 'Logo', 'Kind' => 'logo', 'Internal' => false, 'Attest' => true];
        foreach ([
            'replace' => $b->markUpload($this->K, $this->Y, $r['MarkId'], 'full', $in, $this->tinyPng(true), 'image/png'),
            'settings' => $b->markSave($this->K, $this->Y, $r['MarkId'], ['Name' => 'Renamed']),
            'remove' => $b->markRemove($this->K, $this->Y, $r['MarkId']),
            'public' => $b->setPublic($this->K, $this->Y, true, false),
            'about' => $b->save($this->K, $this->Y, 'about', ['one' => 'We fight in the park.', 'short' => '', 'long' => '']),
        ] as $what => $res) {
            $this->assertSame(1, $res['Status'], $what);
            $this->assertStringContainsString("couldn't be saved", $res['Error'], $what);
        }
        $this->assertSame($keys, $this->fileKeysOfScope());
        foreach ($paths as $path) {
            $this->assertFileExists((string) $path);
        }
    }
}
