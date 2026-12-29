<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** ImageUpload: what is accepted, and what ends up stored. No database. */
final class ImageUploadTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ork3img' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') as $f) {
            is_dir($f) ? rmdir($f) : unlink($f);
        }
        rmdir($this->dir);
    }

    private function encode(\GdImage $im, string $type = 'png'): string
    {
        ob_start();
        match ($type) {
            'png'  => imagepng($im),
            'jpg'  => imagejpeg($im, null, 90),
            'gif'  => imagegif($im),
        };

        return (string) ob_get_clean();
    }

    private function solid(int $w, int $h, int $alpha = 0): \GdImage
    {
        $im = imagecreatetruecolor($w, $h);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 200, 40, 40, $alpha));

        return $im;
    }

    /** Random pixels: a PNG of these barely compresses. */
    private function noise(int $w, int $h, bool $alpha = false): \GdImage
    {
        $im = imagecreatetruecolor($w, $h);
        imagealphablending($im, false);
        imagesavealpha($im, $alpha);
        mt_srand(7);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                imagesetpixel($im, $x, $y, mt_rand(0, 0xFFFFFF) | ($alpha ? mt_rand(1, 126) << 24 : 0));
            }
        }

        return $im;
    }

    private function read(string $bytes, array $opts = []): array
    {
        return ImageUpload::fromBase64(base64_encode($bytes), $opts);
    }

    private function accepted(string $bytes, array $opts = []): array
    {
        $r = $this->read($bytes, $opts);
        $this->assertArrayNotHasKey('Error', $r, $r['Error'] ?? '');

        return $r;
    }

    private function alphaAt(\GdImage $im, int $x, int $y): int
    {
        return (imagecolorat($im, $x, $y) >> 24) & 0x7F;
    }

    public function testSizeLimitOnBytesAndFile(): void
    {
        $png   = $this->encode($this->solid(10, 10));
        $under = str_pad($png, ImageUpload::MAX_BYTES, "\0");
        $this->assertSame('png', $this->accepted($under)['Ext']);
        $this->assertSame(ImageUpload::TOO_LARGE, $this->read($under . "\0")['Error']);
        $this->assertSame(ImageUpload::TOO_LARGE, $this->read(str_repeat('x', 5 * ImageUpload::MAX_BYTES))['Error']);

        file_put_contents($this->dir . '/big.png', $under . "\0");
        $this->assertSame(ImageUpload::TOO_LARGE, ImageUpload::fromFile($this->dir . '/big.png')['Error']);
        $this->assertArrayHasKey('Error', ImageUpload::fromFile($this->dir . '/missing'));
        $this->assertArrayHasKey('Error', ImageUpload::fromFile(''));
    }

    public function testOnlyTheBytesDecideTheType(): void
    {
        foreach (['', 'just some text', '<?php echo 1;', '%PDF-1.4'] as $bytes) {
            $this->assertArrayHasKey('Error', $this->read($bytes, ['gif' => true]), $bytes);
        }
        $gif = $this->encode($this->solid(10, 10), 'gif');
        $this->assertSame('Only JPEG and PNG images are supported.', $this->read($gif)['Error']);
        $this->accepted($gif, ['gif' => true]);
        $this->assertSame('That image could not be read.', $this->read("\x89PNG\r\n\x1a\nnonsense")['Error']);
    }

    /** A header-only PNG claiming $w x $h: nothing behind it to decode. */
    private function header(int $w, int $h): string
    {
        $ihdr = pack('N', $w) . pack('N', $h) . "\x08\x02\x00\x00\x00";

        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . $ihdr . pack('N', crc32('IHDR' . $ihdr));
    }

    public function testMoreThan16MegapixelsIsRefusedFromTheHeader(): void
    {
        $this->assertStringContainsString('too many pixels', $this->read($this->header(4001, 4000))['Error']);
        // At the limit it gets as far as decoding, where there is nothing to read.
        $this->assertSame('That image could not be read.', $this->read($this->header(4000, 4000))['Error']);
    }

    public function testJpegsAreStoredProgressiveAndPngBytesAsEncoded(): void
    {
        $this->assertSame(ServiceErrorIds::Success, ImageUpload::store(
            base64_encode($this->encode($this->solid(40, 30), 'jpg')), $this->dir . '/j')['Status']);
        $this->assertStringContainsString("\xFF\xC2", file_get_contents($this->dir . '/j.jpg'), 'SOF2 marker');

        foreach ([0, 60] as $alpha) {
            $source = $this->solid(40, 30, $alpha);
            imageinterlace($source, true);
            $r = $this->accepted($this->encode($source));
            $this->assertTrue(ImageUpload::replace($r['Image'], $this->dir . '/p', 'png', $r['Bytes']));
            $stored = file_get_contents($this->dir . '/p.png');
            $this->assertSame($r['Bytes'], $stored);
            $this->assertSame(0, ord($stored[28]), 'IHDR interlace method');
        }
        $this->assertArrayNotHasKey('Bytes', $this->accepted($this->encode($this->solid(40, 30), 'jpg')));
    }

    public function testStoreKeepsASmallCopyAndSwapsBothExtensions(): void
    {
        $base = $this->dir . '/h';
        $put  = fn (string $type, int $w, int $h) => $this->assertSame(ServiceErrorIds::Success, ImageUpload::store(
            base64_encode($this->encode($this->solid($w, $h), $type)), $base, ['small' => true])['Status']);
        $size = fn (string $file) => array_slice(getimagesize($this->dir . '/' . $file), 0, 2);

        $put('png', 1000, 500);
        $this->assertSame([1000, 500], $size('h.png'));
        $this->assertSame([320, 160], $size('h-s.png'));

        $put('jpg', 40, 30); // small already: still written, not enlarged
        $this->assertSame([40, 30], $size('h-s.jpg'));
        $this->assertEqualsCanonicalizing([$base . '.jpg', $base . '-s.jpg'], glob($this->dir . '/*'));

        ImageUpload::removeStored($base);
        $this->assertSame([], glob($this->dir . '/*'));
        ImageUpload::removeStored($base); // nothing there is fine
    }

    public function testAFailedSmallCopyLeavesTheUploadAndNoOldCopy(): void
    {
        $base = $this->dir . '/h';
        mkdir($base . '-s.png'); // nothing can be renamed over a folder
        file_put_contents($base . '-s.jpg', 'old');
        $r = ImageUpload::store(base64_encode($this->encode($this->solid(10, 10))), $base, ['small' => true]);
        $this->assertSame(ServiceErrorIds::Success, $r['Status']);
        $this->assertFileExists($base . '.png');
        $this->assertFileDoesNotExist($base . '-s.jpg');
    }

    public function testResolveSmallImageFallsBackToTheMaster(): void
    {
        $dir = $this->dir . '/';
        $this->assertSame('h.jpg', Common::resolve_small_image($dir, 'h'), 'nothing stored');
        touch($dir . 'h.png', 1000);
        $this->assertSame('h.png', Common::resolve_small_image($dir, 'h'), 'no small copy');
        touch($dir . 'h-s.png', 1000);
        $this->assertSame('h-s.png', Common::resolve_small_image($dir, 'h'));
        touch($dir . 'h.png', 2000);
        clearstatcache();
        $this->assertSame('h.png', Common::resolve_small_image($dir, 'h'), 'replaced since');
    }

    /** A JPEG with EXIF Orientation and a GPS block. */
    private function jpegWithExif(int $w, int $h, int $orientation): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, intdiv($w, 4), $h - 1, 0xFF0000); // red left quarter
        $tiff = "II*\0" . pack('V', 8)
            . pack('v', 2)
            . pack('vvVV', 0x0112, 3, 1, $orientation)
            . pack('vvVV', 0x8825, 4, 1, 38)   // GPS IFD, right after this one
            . pack('V', 0)
            . pack('v', 1)
            . pack('vvV', 0x0001, 2, 2) . "N\0\0\0"
            . pack('V', 0);
        $app1 = "Exif\0\0" . $tiff;
        $jpg  = $this->encode($im, 'jpg');

        return "\xFF\xD8\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpg, 2);
    }

    public function testExifOrientationIsAppliedAndGpsDropped(): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('exif extension is not available.');
        }
        $source = $this->jpegWithExif(200, 100, 6);
        $before = exif_read_data('data://image/jpeg;base64,' . base64_encode($source));
        $this->assertArrayHasKey('GPSLatitudeRef', $before);

        $r = $this->accepted($source);
        $this->assertSame('jpg', $r['Ext']);
        $this->assertSame([100, 200], [imagesx($r['Image']), imagesy($r['Image'])]);
        // Orientation 6 turns 90 degrees clockwise: the left quarter is now on top.
        $this->assertGreaterThan(200, (imagecolorat($r['Image'], 50, 10) >> 16) & 0xFF);
        $this->assertLessThan(60, (imagecolorat($r['Image'], 50, 180) >> 16) & 0xFF);

        $this->assertTrue(ImageUpload::replace($r['Image'], $this->dir . '/a', $r['Ext']));
        $stored = file_get_contents($this->dir . '/a.jpg');
        $this->assertStringNotContainsString('Exif', $stored);
    }

    public static function orientations(): array
    {
        return [[1, [0, '']], [2, [0, 'h']], [3, [180, '']], [4, [0, 'v']], [5, [90, 'v']],
            [6, [90, '']], [7, [90, 'h']], [8, [270, '']], [0, [0, '']], [9, [0, '']]];
    }

    #[DataProvider('orientations')]
    public function testOrientationTransform(int $exif, array $expected): void
    {
        $this->assertSame($expected, ImageUpload::orientationTransform($exif));
    }

    public function testDownscalesToTheEdgeAndNeverUpscales(): void
    {
        $big = $this->encode($this->solid(3200, 1600));
        $this->assertSame(1600, imagesx($this->accepted($big)['Image']));
        $this->assertSame(2400, imagesx($this->accepted($big, ['edge' => ImageUpload::BANNER_EDGE])['Image']));

        $small = $this->accepted($this->encode($this->solid(40, 30)), ['edge' => ImageUpload::BANNER_EDGE]);
        $this->assertSame([40, 30], [imagesx($small['Image']), imagesy($small['Image'])]);
    }

    public function testDownscalingDoesNotAliasFineDetail(): void
    {
        // Two black columns in every five.
        $im = imagecreatetruecolor(4000, 100);
        imagefill($im, 0, 0, 0xFFFFFF);
        for ($x = 0; $x < 4000; $x += 5) {
            imagefilledrectangle($im, $x, 0, $x + 1, 99, 0);
        }
        $out = ImageUpload::resample($im, 733, 100);
        $values = [];
        for ($x = 2; $x < 731; $x++) {
            $values[] = imagecolorat($out, $x, 50) & 0xFF;
        }
        $this->assertLessThan(60, max($values) - min($values), 'imagescale() gives 0 to 255 here');
    }

    public function testTransparencyIsKeptInPngAndGif(): void
    {
        $im = $this->solid(2000, 1000);
        imagefilledrectangle($im, 0, 0, 999, 999, imagecolorallocatealpha($im, 0, 0, 0, 127));
        $r = $this->accepted($this->encode($im));
        $this->assertSame('png', $r['Ext']);
        $this->assertSame(127, $this->alphaAt($r['Image'], 10, 10));
        $this->assertSame(0, $this->alphaAt($r['Image'], 1500, 400));

        foreach (['gif', 'png'] as $type) {
            $pal = imagecreate(20, 20);
            $clear = imagecolorallocate($pal, 0, 255, 0);
            $ink   = imagecolorallocate($pal, 10, 10, 10);
            imagecolortransparent($pal, $clear);
            imagefilledrectangle($pal, 10, 0, 19, 19, $ink);
            $r = $this->accepted($this->encode($pal, $type), ['gif' => true]);
            $this->assertSame('png', $r['Ext'], $type);
            $this->assertSame(127, $this->alphaAt($r['Image'], 2, 2), $type);
            $this->assertSame(0, $this->alphaAt($r['Image'], 15, 2), $type);
        }
    }

    public function testASingleTransparentPixelIsEnoughToStayPng(): void
    {
        // Large enough to pass PNG_KEEP_BYTES, so only the alpha keeps it PNG.
        $im = $this->noise(700, 700);
        imagesavealpha($im, true);
        imagesetpixel($im, 333, 517, 127 << 24);
        $bytes = $this->encode($im);
        $this->assertGreaterThan(ImageUpload::PNG_KEEP_BYTES, strlen($bytes));

        $r = $this->accepted($bytes);
        $this->assertSame('png', $r['Ext']);
        $this->assertSame(127, $this->alphaAt($r['Image'], 333, 517));
    }

    public function testOpaqueSmallPngAndGifStayLosslessPng(): void
    {
        foreach (['png', 'gif'] as $type) {
            $bytes = $this->encode($this->solid(400, 300), $type);
            $source = imagecreatefromstring($bytes);
            $r = $this->accepted($bytes, ['gif' => true]);
            $this->assertSame('png', $r['Ext'], $type);
            $this->assertTrue(ImageUpload::replace($r['Image'], $this->dir . '/' . $type, $r['Ext']));
            $this->assertSame(
                imagecolorsforindex($source, imagecolorat($source, 5, 5)),
                imagecolorsforindex($r['Image'], imagecolorat(imagecreatefrompng($this->dir . "/$type.png"), 5, 5))
            );
        }
    }

    public function testOpaqueNoisyPngBecomesJpeg(): void
    {
        $bytes = $this->encode($this->noise(700, 700));
        $this->assertGreaterThan(ImageUpload::PNG_KEEP_BYTES, strlen($bytes));
        $this->assertSame('jpg', $this->accepted($bytes)['Ext']);
    }

    public function testBigTransparentPngIsShrunkToFit(): void
    {
        // Hard 2x2 blocks compress well; resampling them does not, so the clamped
        // image is far over MAX_BYTES although the upload is under it.
        $im = imagecreatetruecolor(1700, 1700);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        mt_srand(11);
        for ($y = 0; $y < 1700; $y += 2) {
            for ($x = 0; $x < 1700; $x += 2) {
                imagefilledrectangle($im, $x, $y, $x + 1, $y + 1, (mt_rand(1, 6) * 20 << 24) | (mt_rand(0, 3) * 0x404040));
            }
        }
        $bytes = $this->encode($im);
        $this->assertLessThan(ImageUpload::MAX_BYTES, strlen($bytes), 'fixture must be acceptable');

        $r = $this->accepted($bytes);
        $this->assertSame('png', $r['Ext']);
        $this->assertLessThan(1600, imagesx($r['Image']), 'did not need shrinking past the edge');
        $this->assertTrue(ImageUpload::replace($r['Image'], $this->dir . '/t', 'png'));
        $this->assertLessThanOrEqual(ImageUpload::MAX_BYTES, filesize($this->dir . '/t.png'));
    }

    public function testTrimCropsTheClearBorderBeforeShrinking(): void
    {
        $im = $this->solid(4000, 2000, 127);
        imagefilledrectangle($im, 1000, 500, 2999, 1499, imagecolorallocatealpha($im, 0, 0, 200, 0));
        $r = $this->accepted($this->encode($im), ['trim' => true]);
        $this->assertSame([1600, 800], [imagesx($r['Image']), imagesy($r['Image'])]);
    }

    public function testReplaceSwapsExtensions(): void
    {
        file_put_contents($this->dir . '/h.jpg', 'old');
        $this->assertTrue(ImageUpload::replace($this->solid(5, 5), $this->dir . '/h', 'png'));
        $this->assertFileExists($this->dir . '/h.png');
        $this->assertFileDoesNotExist($this->dir . '/h.jpg');
        $this->assertSame([$this->dir . '/h.png'], glob($this->dir . '/*'));
    }

    public function testAFailedWriteKeepsTheOldImage(): void
    {
        file_put_contents($this->dir . '/h.jpg', 'old');
        mkdir($this->dir . '/h.png'); // nothing can be renamed over a folder
        $this->assertFalse(ImageUpload::replace($this->solid(5, 5), $this->dir . '/h', 'png'));
        $this->assertSame('old', file_get_contents($this->dir . '/h.jpg'));
        $this->assertSame([], glob($this->dir . '/*.tmp'));
    }
}
