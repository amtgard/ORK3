<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * IMP upload processing: orientation, downscale, the 5 MB ceiling, EXIF strip,
 * alpha flatten, renditions and delete. Files land under DIR_IMP, which the
 * test config points at a temp directory.
 */
final class ImpMediaTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/imp/exif-rotated.jpg';

    private ImpMedia $media;

    /** @var list<string> */
    private array $keys = [];

    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->media = new ImpMedia();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
    }

    protected function tearDown(): void
    {
        foreach ($this->keys as $key) {
            $this->media->delete($key);
        }
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
    }

    private function tmpFile(string $bytes = ''): string
    {
        $f = tempnam(sys_get_temp_dir(), 'impm');
        file_put_contents($f, $bytes);
        $this->tmp[] = $f;
        return $f;
    }

    private function gdToJpeg(\GdImage $gd, int $quality = 90): string
    {
        $f = $this->tmpFile();
        imagejpeg($gd, $f, $quality);
        return $f;
    }

    /** @return array<string, mixed> */
    private function ok(array $r): array
    {
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $r['FileKey']);
        $this->keys[] = $r['FileKey'];
        return $r;
    }

    public function test_rotated_jpeg_stored_upright(): void
    {
        $this->assertSame(6, exif_read_data(self::FIXTURE)['Orientation'] ?? null, 'fixture carries Orientation=6');
        $f = $this->tmpFile((string) file_get_contents(self::FIXTURE));

        $r = $this->ok($this->media->process($f, 'image/jpeg'));

        $this->assertSame(30, $r['Width']);
        $this->assertSame(60, $r['Height']);
        $size = getimagesize((string) $this->media->path($r['FileKey'], 'master'));
        $this->assertSame([30, 60], [$size[0], $size[1]]);
        // Orientation 6 = rotate 90 clockwise: the blue top-left marker ends up top-right.
        $gd = imagecreatefromjpeg((string) $this->media->path($r['FileKey'], 'master'));
        $tr = imagecolorsforindex($gd, imagecolorat($gd, 26, 3));
        $this->assertGreaterThan(150, $tr['blue']);
        $this->assertLessThan(100, $tr['red']);
    }

    /** A 60x30 red JPEG with a blue 10x10 marker at the stored top-left and the given EXIF Orientation. */
    private function orientedJpeg(int $orientation): string
    {
        $gd = imagecreatetruecolor(60, 30);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 220, 30, 30));
        imagefilledrectangle($gd, 0, 0, 9, 9, imagecolorallocate($gd, 0, 0, 255));
        ob_start();
        imagejpeg($gd, null, 90);
        $jpg = (string) ob_get_clean();
        // Big-endian TIFF with one IFD0 entry: Orientation (SHORT).
        $tiff = "MM\0*" . pack('N', 8) . pack('n', 1) . pack('nnN', 0x0112, 3, 1) . pack('nn', $orientation, 0) . pack('N', 0);
        $app1 = "Exif\0\0" . $tiff;
        return $this->tmpFile(substr($jpg, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpg, 2));
    }

    public function test_every_exif_orientation_applied(): void
    {
        // Where the stored top-left marker belongs once displayed upright.
        $expect = [
            1 => ['tl', 60, 30], 2 => ['tr', 60, 30], 3 => ['br', 60, 30], 4 => ['bl', 60, 30],
            5 => ['tl', 30, 60], 6 => ['tr', 30, 60], 7 => ['br', 30, 60], 8 => ['bl', 30, 60],
        ];
        foreach ($expect as $o => [$corner, $w, $h]) {
            $r = $this->ok($this->media->process($this->orientedJpeg($o), 'image/jpeg'));
            $this->assertSame([$w, $h], [$r['Width'], $r['Height']], "orientation $o size");
            $gd = imagecreatefromjpeg((string) $this->media->path($r['FileKey'], 'master'));
            $x = str_ends_with($corner, 'l') ? 3 : $w - 4;
            $y = str_starts_with($corner, 't') ? 3 : $h - 4;
            $c = imagecolorsforindex($gd, imagecolorat($gd, $x, $y));
            $this->assertGreaterThan(150, $c['blue'], "orientation $o marker at $corner");
            $this->assertLessThan(100, $c['red'], "orientation $o marker at $corner");
        }
    }

    public function test_large_image_downscaled(): void
    {
        $gd = imagecreatetruecolor(6000, 4000);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 40, 90, 160));
        $f = $this->gdToJpeg($gd, 70);
        imagedestroy($gd);

        $r = $this->ok($this->media->process($f, 'image/jpeg'));

        $this->assertSame(4000, $r['Width']);
        $this->assertSame(2667, $r['Height']);
    }

    public function test_master_never_exceeds_5mb(): void
    {
        // Random noise compresses badly (~22 MB as a quality-90 JPEG). Build the
        // pixels from random_bytes as a 24-bit BMP, which GD decodes directly.
        $w = 4000;
        $h = 3000;
        $rowBytes = $w * 3; // 12000, already a multiple of 4
        $size = $rowBytes * $h;
        // Stream to disk in chunks so the 36 MB of pixels never sit in memory twice.
        $bmpFile = $this->tmpFile('BM' . pack('VvvV', 54 + $size, 0, 0, 54)
            . pack('VVVvvVVVVVV', 40, $w, $h, 1, 24, 0, $size, 2835, 2835, 0, 0));
        $fh = fopen($bmpFile, 'ab');
        for ($y = 0; $y < $h; $y += 100) {
            fwrite($fh, random_bytes($rowBytes * 100));
        }
        fclose($fh);
        $gd = imagecreatefrombmp($bmpFile);
        $this->assertInstanceOf(\GdImage::class, $gd);
        // Quality 40 keeps the upload itself under the ceiling (~4.2 MB); the
        // server's re-encode is ~10.6 MB at 90 and still ~6.1 MB at 75, so it
        // walks the whole quality ladder and then has to shrink the pixels.
        $f = $this->gdToJpeg($gd, 40);
        imagedestroy($gd);
        unset($gd);
        $this->assertLessThanOrEqual(ImpMedia::MAX_BYTES, filesize($f), 'upload fixture must pass the size gate');

        $r = $this->ok($this->media->process($f, 'image/jpeg'));

        $master = (string) $this->media->path($r['FileKey'], 'master');
        clearstatcache();
        $this->assertLessThanOrEqual(5242880, filesize($master));
        $this->assertLessThan(4000, $r['Width'], 'the shrink step ran');
        $this->assertSame([$r['Width'], $r['Height']], array_slice(getimagesize($master), 0, 2));
        $this->assertEqualsWithDelta(4 / 3, $r['Width'] / $r['Height'], 0.01);
        foreach (['display', 'thumb'] as $size) {
            $this->assertLessThanOrEqual(5242880, filesize((string) $this->media->path($r['FileKey'], $size)));
        }
    }

    public function test_over_5mb_upload_rejected(): void
    {
        $f = $this->tmpFile(str_repeat("\0", (int) (5.1 * 1024 * 1024)));

        $r = $this->media->process($f, 'image/jpeg');

        $this->assertSame(1, $r['Status']);
        $this->assertSame('Photos must be 5 MB or smaller.', $r['Error']);
    }

    public function test_wrong_mime_rejected(): void
    {
        $f = $this->tmpFile((string) file_get_contents(self::FIXTURE));

        $r = $this->media->process($f, 'image/gif');

        $this->assertSame(1, $r['Status']);
        $this->assertSame('Upload a JPEG, PNG or WebP photo.', $r['Error']);
    }

    public function test_master_has_no_exif(): void
    {
        $this->assertArrayHasKey('GPSLatitude', exif_read_data(self::FIXTURE), 'fixture carries GPS');
        $f = $this->tmpFile((string) file_get_contents(self::FIXTURE));

        $r = $this->ok($this->media->process($f, 'image/jpeg'));

        $exif = @exif_read_data((string) $this->media->path($r['FileKey'], 'master'));
        $exif = is_array($exif) ? $exif : [];
        $this->assertArrayNotHasKey('Orientation', $exif);
        $this->assertArrayNotHasKey('GPSLatitude', $exif);
    }

    public function test_png_alpha_flattened(): void
    {
        $gd = imagecreatetruecolor(200, 100);
        imagealphablending($gd, false);
        imagesavealpha($gd, true);
        imagefill($gd, 0, 0, imagecolorallocatealpha($gd, 0, 0, 0, 127));
        imagefilledrectangle($gd, 50, 25, 150, 75, imagecolorallocatealpha($gd, 200, 0, 0, 0));
        $f = $this->tmpFile();
        imagepng($gd, $f);

        $r = $this->ok($this->media->process($f, 'image/png'));

        $master = (string) $this->media->path($r['FileKey'], 'master');
        $this->assertSame(IMAGETYPE_JPEG, getimagesize($master)[2]);
        $out = imagecreatefromjpeg($master);
        $c = imagecolorsforindex($out, imagecolorat($out, 0, 0));
        $this->assertGreaterThanOrEqual(250, $c['red']);
        $this->assertGreaterThanOrEqual(250, $c['green']);
        $this->assertGreaterThanOrEqual(250, $c['blue']);
    }

    public function test_garbage_rejected(): void
    {
        $f = $this->tmpFile(random_bytes(4096));

        $r = $this->media->process($f, 'image/jpeg');

        $this->assertSame(1, $r['Status']);
        $this->assertSame("That file couldn't be read as an image.", $r['Error']);
    }

    public function test_renditions_written(): void
    {
        $gd = imagecreatetruecolor(2000, 1000);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 10, 120, 60));
        $r = $this->ok($this->media->process($this->gdToJpeg($gd), 'image/jpeg'));

        $master = (string) $this->media->path($r['FileKey'], 'master');
        $this->assertMatchesRegularExpression('#/\d{6}/' . $r['FileKey'] . '\.jpg$#', $master);
        $ext = function_exists('imagewebp') ? 'webp' : 'jpg';
        $display = (string) $this->media->path($r['FileKey'], 'display');
        $thumb = (string) $this->media->path($r['FileKey'], 'thumb');
        $this->assertStringEndsWith('_display.' . $ext, $display);
        $this->assertStringEndsWith('_thumb.' . $ext, $thumb);
        $this->assertSame(1600, getimagesize($display)[0]);
        $this->assertSame(400, getimagesize($thumb)[0]);
        $this->assertNull($this->media->path($r['FileKey'], 'poster'));
        $this->assertNull($this->media->path(str_repeat('0', 32), 'master'));
        $this->assertNull($this->media->path('../../etc/passwd', 'master'));
    }

    public function test_root_resolves_to_dir_imp_when_defined(): void
    {
        $this->assertTrue(defined('DIR_IMP'));
        $root = new \ReflectionMethod(ImpMedia::class, 'root');
        $this->assertSame(DIR_IMP, $root->invoke(null));
    }

    public function test_memory_limit_restored_after_process(): void
    {
        $before = ini_get('memory_limit');
        ini_set('memory_limit', '256M');
        try {
            $this->ok($this->media->process($this->tmpFile((string) file_get_contents(self::FIXTURE)), 'image/jpeg'));
            $this->assertSame('256M', ini_get('memory_limit'));
            $this->media->process($this->tmpFile(random_bytes(64)), 'image/jpeg');
            $this->assertSame('256M', ini_get('memory_limit'), 'restored on a rejected upload too');
        } finally {
            ini_set('memory_limit', (string) $before);
        }
    }

    public function test_jpeg_mime_aliases_accepted(): void
    {
        foreach (['image/jpg', 'image/pjpeg', 'IMAGE/JPEG'] as $mime) {
            $r = $this->media->process($this->tmpFile((string) file_get_contents(self::FIXTURE)), $mime);
            $this->ok($r);
        }
        // The alias is only a label: GIF bytes labelled image/jpg are still refused by the sniff.
        $gd = imagecreatetruecolor(20, 20);
        $gif = $this->tmpFile();
        imagegif($gd, $gif);
        $r = $this->media->process($gif, 'image/jpg');
        $this->assertSame(1, $r['Status']);
        $this->assertSame('Upload a JPEG, PNG or WebP photo.', $r['Error']);
    }

    /** DR16: a delete that can't unlink says which files are left. */
    public function test_delete_reports_files_it_could_not_remove(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root can delete from a read-only folder; run as another user.');
        }
        $f = $this->tmpFile((string) file_get_contents(self::FIXTURE));
        $key = $this->ok($this->media->process($f, 'image/jpeg'))['FileKey'];
        $dir = dirname((string) $this->media->path($key, 'master'));
        chmod($dir, 0555);
        try {
            $left = $this->media->delete($key, 42);
        } finally {
            chmod($dir, 0775);
        }
        $this->assertCount(3, $left, 'master, display and thumb are all still there');
        foreach ($left as $p) {
            $this->assertFileExists($p);
        }
        $this->assertSame([], $this->media->delete($key));
        $this->assertNull($this->media->path($key, 'master'));
    }

    /** DR35: the decode guard is 30 MP, checked from the header before any decode. */
    public function test_pixel_cap_is_30_megapixels(): void
    {
        $this->assertSame(30000000, ImpMedia::MAX_PIXELS);
        $gd = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($gd);
        $png = (string) ob_get_clean();
        // IHDR width/height sit at bytes 16-23; claim 6000x5001 (just over 30 MP). The CRC isn't checked by the size probe.
        $big = substr($png, 0, 16) . pack('NN', 6000, 5001) . substr($png, 24);
        $r = $this->media->process($this->tmpFile($big), 'image/png');
        $this->assertSame([1, "That file couldn't be read as an image."], [$r['Status'], $r['Error']]);
        $this->assertSame('Photos must be 5 MB or smaller.', ImpMedia::sizeError());
    }

    public function test_delete_removes_all_variants(): void
    {
        $f = $this->tmpFile((string) file_get_contents(self::FIXTURE));
        $r = $this->ok($this->media->process($f, 'image/jpeg'));
        $key = $r['FileKey'];
        $paths = [];
        foreach (['master', 'display', 'thumb'] as $size) {
            $p = $this->media->path($key, $size);
            $this->assertNotNull($p);
            $this->assertFileExists($p);
            $paths[] = $p;
        }

        $this->media->delete($key);

        foreach ($paths as $p) {
            $this->assertFileDoesNotExist($p);
        }
        foreach (['master', 'display', 'thumb'] as $size) {
            $this->assertNull($this->media->path($key, $size));
        }
        $this->assertSame([], glob(DIR_IMP . '*/' . $key . '*') ?: []);
    }
}
