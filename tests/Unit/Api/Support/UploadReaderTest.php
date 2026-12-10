<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Support;

use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\V2\Support\UploadReader;
use PHPUnit\Framework\TestCase;

/** W-00.1 (P3-02, P3-03): one file part, declared fields, sniffed type, GD re-encode, caps on input and output. */
final class UploadReaderTest extends TestCase
{
    private const B = 'UpB0undary';

    /** @var string[] temp files this test created (simulated PHP uploads) */
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        $this->tmp = [];
    }

    // -- fixtures --------------------------------------------------------------------------------------

    private static function encode(\GdImage $im, string $fmt): string
    {
        ob_start();
        match ($fmt) {
            'png' => imagepng($im),
            'jpeg' => imagejpeg($im, null, 90),
            'gif' => imagegif($im),
            'webp' => imagewebp($im, null, 80),
        };
        return (string) ob_get_clean();
    }

    private static function image(string $fmt, int $w = 40, int $h = 30, bool $transparent = false): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 30, 30));
        imagefilledrectangle($im, 0, 0, (int) ($w / 2), (int) ($h / 2), imagecolorallocate($im, 10, 120, 240));
        if ($transparent) {
            if ($fmt === 'gif') {
                imagetruecolortopalette($im, false, 16);
                imagecolortransparent($im, imagecolorat($im, 0, 0));
            } else {
                imagealphablending($im, false);
                imagesavealpha($im, true);
                imagefilledrectangle($im, 0, 0, 5, 5, imagecolorallocatealpha($im, 0, 0, 0, 127));
            }
        }
        return self::encode($im, $fmt);
    }

    /** A JPEG with an APP1 Exif segment (orientation, plus a marker string standing in for GPS data). */
    private static function jpegWithExif(int $orientation, int $w = 40, int $h = 20): string
    {
        $jpeg = self::image('jpeg', $w, $h);
        $tiff = "MM\x00\x2a\x00\x00\x00\x08" . "\x00\x02"
            . "\x01\x0e\x00\x02\x00\x00\x00\x11\x00\x00\x00\x26" // ImageDescription, ASCII, 17 bytes at offset 38
            . "\x01\x12\x00\x03\x00\x00\x00\x01" . pack('n', $orientation) . "\x00\x00" // Orientation, SHORT
            . "\x00\x00\x00\x00"
            . "GPSSECRET-48.85N\x00";
        $app1 = "Exif\x00\x00" . $tiff;
        return "\xFF\xD8\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpeg, 2);
    }

    /** A PNG that declares huge dimensions; only the IHDR is real. */
    private static function pngBomb(int $w, int $h): string
    {
        $ihdr = 'IHDR' . pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0);
        $chunk = pack('N', 13) . $ihdr . pack('N', crc32($ihdr));
        $idat = 'IDAT' . gzcompress(str_repeat("\0", 1000));
        return "\x89PNG\r\n\x1a\n" . $chunk . pack('N', strlen($idat) - 4) . $idat . pack('N', crc32($idat)) . "\0\0\0\0IEND\xAE\x42\x60\x82";
    }

    private static function part(string $name, string $body, ?string $filename = null, ?string $type = null): string
    {
        $h = 'Content-Disposition: form-data; name="' . $name . '"' . ($filename !== null ? '; filename="' . $filename . '"' : '');
        if ($type !== null) {
            $h .= "\r\nContent-Type: " . $type;
        }
        return '--' . self::B . "\r\n" . $h . "\r\n\r\n" . $body . "\r\n";
    }

    private static function put(string $raw, string $method = 'PUT', ?string $ct = null): Request
    {
        return new Request(
            $method,
            '/v2/players/1/heraldry',
            [],
            ['content-type' => $ct ?? 'multipart/form-data; boundary=' . self::B],
            $raw,
            [],
            '127.0.0.1',
            '01HZZZZZZZZZZZZZZZZZZZZZZZ'
        );
    }

    private static function putFile(string $bytes, array $extra = [], string $filename = 'x.png', ?string $type = 'image/png'): Request
    {
        $raw = '';
        foreach ($extra as $n => $v) {
            $raw .= self::part($n, $v);
        }
        return self::put($raw . self::part('file', $bytes, $filename, $type) . '--' . self::B . "--\r\n");
    }

    private function phpFile(string $bytes, int $error = UPLOAD_ERR_OK): array
    {
        $path = tempnam(sys_get_temp_dir(), 'w00up');
        file_put_contents($path, $bytes);
        $this->tmp[] = $path;
        return ['name' => '../../evil.php', 'type' => 'image/png', 'tmp_name' => $path, 'error' => $error, 'size' => 1];
    }

    private static function post(array $files, array $form = []): Request
    {
        return new Request('POST', '/v2/surveys/1/images', [], ['content-type' => 'multipart/form-data; boundary=x'], '', $files, '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ', $form);
    }

    private function problem(int $status, callable $fn): Problem
    {
        try {
            $fn();
        } catch (Problem $p) {
            $this->assertSame($status, $p->status, (string) $p->detail);
            return $p;
        }
        $this->fail('expected a ' . $status . ' Problem');
    }

    private static function sniff(string $bytes): string
    {
        return (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    }

    // -- caps ------------------------------------------------------------------------------------------

    public function testCapsAndMaxBody(): void
    {
        $this->assertSame(348000, UploadReader::cap(UploadReader::HERALDRY));
        $this->assertSame(348000, UploadReader::cap(UploadReader::WAIVER));
        $this->assertSame(1000000, UploadReader::cap(UploadReader::PLAYER_IMAGE));
        $this->assertSame(1048576, UploadReader::cap(UploadReader::BANNER));
        $this->assertSame(2000000, UploadReader::cap(UploadReader::SURVEY_IMAGE));
        $this->assertSame(348000 + 16384, UploadReader::maxBody(UploadReader::HERALDRY));
        foreach (UploadReader::CAPS as $kind => $cap) {
            $this->assertSame($cap + 16384, UploadReader::MAX_BODY[$kind], $kind);
            $this->assertSame(UploadReader::MAX_BODY[$kind], UploadReader::maxBody($kind));
            $this->assertArrayHasKey($kind, UploadReader::TYPES);
            $this->assertArrayHasKey($kind, UploadReader::MAX_PIXELS);
        }
        $this->assertSame(['image/jpeg', 'image/png'], UploadReader::TYPES[UploadReader::SURVEY_IMAGE]);
        $this->expectException(\InvalidArgumentException::class);
        UploadReader::cap('nope');
    }

    // -- PUT: the multipart parser path ----------------------------------------------------------------

    public function testPngStaysPngWithAlphaAndFieldsAreReturned(): void
    {
        $r = UploadReader::read(self::putFile(self::image('png', 40, 30, true), ['waivered' => '1']), UploadReader::HERALDRY, ['waivered']);
        $this->assertSame('image/png', $r['mime']);
        $this->assertSame('image/png', self::sniff($r['bytes']));
        $this->assertSame(base64_encode($r['bytes']), $r['base64']);
        $this->assertSame(['waivered' => '1'], $r['fields']);
        $im = imagecreatefromstring($r['bytes']);
        $this->assertSame(127, (imagecolorat($im, 1, 1) >> 24) & 0x7F, 'alpha survives');
    }

    public function testJpegGifWebpBecomeJpeg(): void
    {
        foreach (['jpeg', 'gif', 'webp'] as $fmt) {
            $r = UploadReader::read(self::putFile(self::image($fmt), [], 'a', null), UploadReader::PLAYER_IMAGE);
            $this->assertSame('image/jpeg', $r['mime'], $fmt);
            $this->assertSame('image/jpeg', self::sniff($r['bytes']), $fmt);
            $this->assertSame([40, 30], array_slice(getimagesizefromstring($r['bytes']), 0, 2), $fmt);
            $this->assertSame([], $r['fields']);
        }
    }

    public function testTransparentGifAndAlphaWebpBecomePng(): void
    {
        foreach (['gif', 'webp'] as $fmt) {
            $r = UploadReader::read(self::putFile(self::image($fmt, 40, 30, true)), UploadReader::HERALDRY);
            $this->assertSame('image/png', $r['mime'], $fmt);
        }
    }

    public function testBannerOutputIsJpegOrPng(): void
    {
        foreach (['png', 'jpeg', 'gif', 'webp'] as $fmt) {
            $r = UploadReader::read(self::putFile(self::image($fmt)), UploadReader::BANNER);
            $this->assertContains($r['mime'], ['image/jpeg', 'image/png'], $fmt);
        }
    }

    public function testExifAndGpsAreStrippedAndOrientationApplied(): void
    {
        $in = self::jpegWithExif(6, 40, 20);
        $this->assertStringContainsString('GPSSECRET', $in);
        $r = UploadReader::read(self::putFile($in), UploadReader::PLAYER_IMAGE);
        $this->assertStringNotContainsString('GPSSECRET', $r['bytes']);
        $this->assertStringNotContainsString('Exif', $r['bytes']);
        $this->assertSame([20, 40], array_slice(getimagesizefromstring($r['bytes']), 0, 2), 'orientation 6 rotates');
    }

    public function testPolyglotPayloadsDoNotSurviveReEncoding(): void
    {
        $payloads = ['<?php system($_GET["c"]); ?>', '<script>alert(1)</script>', "PK\x03\x04zipzipzip"];
        foreach (['png', 'jpeg', 'gif'] as $fmt) {
            foreach ($payloads as $payload) {
                $r = UploadReader::read(self::putFile(self::image($fmt) . $payload), UploadReader::HERALDRY);
                $this->assertStringNotContainsString($payload, $r['bytes'], $fmt);
            }
        }
        // a payload in a PNG text chunk
        $png = self::image('png');
        $text = 'tEXt' . "Comment\0" . $payloads[0];
        $chunk = pack('N', strlen($text) - 4) . $text . pack('N', crc32($text));
        $withChunk = substr($png, 0, 33) . $chunk . substr($png, 33);
        $r = UploadReader::read(self::putFile($withChunk), UploadReader::HERALDRY);
        $this->assertStringNotContainsString($payloads[0], $r['bytes']);
    }

    public function testTypeIsSniffedNeverTakenFromTheClient(): void
    {
        // bytes win over the part's Content-Type and filename, both ways
        $r = UploadReader::read(self::putFile(self::image('png'), [], 'evil.php', 'text/html'), UploadReader::HERALDRY);
        $this->assertSame('image/png', $r['mime']);
        $p = $this->problem(415, fn () => UploadReader::read(self::putFile('<html><body>hi</body></html>', [], 'a.png', 'image/png'), UploadReader::HERALDRY));
        $this->assertStringNotContainsString('a.png', (string) $p->detail);
    }

    public function testSvgAndOtherTypesAre415(): void
    {
        $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><script>alert(1)</script></svg>';
        $bmp = "BM" . pack('V', 58) . "\0\0\0\0" . pack('V', 54) . pack('VVVvvVVVVVV', 40, 1, 1, 1, 24, 0, 4, 0, 0, 0, 0) . "\0\0\0\0";
        foreach (['svg' => $svg, 'bmp' => $bmp, 'text' => 'plain text', 'pdf' => "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n"] as $what => $bytes) {
            $this->problem(415, fn () => UploadReader::read(self::putFile($bytes), UploadReader::HERALDRY));
        }
    }

    public function testWaiverAdmitsPdfUnchanged(): void
    {
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
        $r = UploadReader::read(self::putFile($pdf, [], 'w.pdf', 'application/pdf'), UploadReader::WAIVER);
        $this->assertSame('application/pdf', $r['mime']);
        $this->assertSame($pdf, $r['bytes']);
        // a PDF with leading junk is not admitted even where finfo might still call it a PDF
        $this->problem(415, fn () => UploadReader::read(self::putFile("\n" . $pdf), UploadReader::WAIVER));
        // nor one without %%EOF in its last KiB (truncated, or carrying a trailing payload)
        $this->problem(415, fn () => UploadReader::read(self::putFile(substr($pdf, 0, -6)), UploadReader::WAIVER));
        $this->problem(415, fn () => UploadReader::read(self::putFile($pdf . str_repeat('x', 1025)), UploadReader::WAIVER));
        $this->assertSame('application/pdf', UploadReader::read(self::putFile($pdf . str_repeat("\n", 1000)), UploadReader::WAIVER)['mime']);
        // images on the waiver route are re-encoded like any other
        $this->assertSame('image/jpeg', UploadReader::read(self::putFile(self::image('jpeg')), UploadReader::WAIVER)['mime']);
    }

    public function testCorruptImageIs415(): void
    {
        $png = self::image('png');
        $this->problem(415, fn () => UploadReader::read(self::putFile(substr($png, 0, 40)), UploadReader::HERALDRY));
        $this->problem(415, fn () => UploadReader::read(self::putFile("\xFF\xD8\xFF\xE0" . str_repeat("\0", 64)), UploadReader::HERALDRY));
    }

    public function testInputOverCapIs413(): void
    {
        $big = self::image('png') . str_repeat("\0", 348001);
        $p = $this->problem(413, fn () => UploadReader::read(self::putFile($big), UploadReader::HERALDRY));
        $this->assertSame('payload_too_large', $p->errorCode);
    }

    public function testOutputOverCapIs413TooLargeAfterReEncoding(): void
    {
        // four-colour noise: about 100 kB as a GIF, over half a megabyte as a quality-90 JPEG
        mt_srand(11);
        $im = imagecreate(600, 600);
        $pal = [];
        for ($i = 0; $i < 4; $i++) {
            $pal[] = imagecolorallocate($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
        }
        for ($y = 0; $y < 600; $y++) {
            for ($x = 0; $x < 600; $x++) {
                imagesetpixel($im, $x, $y, $pal[mt_rand(0, 3)]);
            }
        }
        $gif = self::encode($im, 'gif');
        $this->assertLessThan(348000, strlen($gif));
        $p = $this->problem(413, fn () => UploadReader::read(self::putFile($gif), UploadReader::HERALDRY));
        $this->assertSame('too large after re-encoding', $p->detail);
    }

    public function testDimensionBombIsRefusedBeforeDecoding(): void
    {
        // only the IHDR is real, so a 413 (not a 415 from a failed decode) proves the refusal came from the header
        $bomb = self::pngBomb(30000, 30000);
        $this->assertLessThan(2000, strlen($bomb));
        $p = $this->problem(413, fn () => UploadReader::read(self::putFile($bomb), UploadReader::SURVEY_IMAGE));
        $this->assertStringContainsString('pixels', (string) $p->detail);
        $this->problem(413, fn () => UploadReader::read(self::putFile(self::pngBomb(UploadReader::MAX_SIDE + 1, 1)), UploadReader::PLAYER_IMAGE));
    }

    public function testPixelCapIsPerKind(): void
    {
        $nineMp = self::pngBomb(3000, 3000);
        foreach ([UploadReader::HERALDRY, UploadReader::WAIVER] as $kind) {
            $this->assertSame(8000000, UploadReader::MAX_PIXELS[$kind]);
            $p = $this->problem(413, fn () => UploadReader::read(self::putFile($nineMp), $kind));
            $this->assertStringContainsString('8000000 pixels', (string) $p->detail);
        }
        // under the 20 MP photo cap the pixel check passes; what refuses the fake image next is the memory guard
        // (413 under a small memory_limit) or the decode (415), never the per-kind pixel cap
        foreach ([UploadReader::PLAYER_IMAGE, UploadReader::BANNER] as $kind) {
            try {
                UploadReader::read(self::putFile($nineMp), $kind);
                $this->fail('a header-only PNG cannot decode');
            } catch (Problem $p) {
                $this->assertContains($p->status, [413, 415]);
                $this->assertStringNotContainsString('pixels in all', (string) $p->detail, $kind);
            }
        }
    }

    public function testEmptyAndMissingFileAre422(): void
    {
        $p = $this->problem(422, fn () => UploadReader::read(self::putFile(''), UploadReader::HERALDRY));
        $this->assertSame('body.file', $p->errors[0]['field']);
        $raw = self::part('waivered', '1') . '--' . self::B . "--\r\n";
        $p = $this->problem(422, fn () => UploadReader::read(self::put($raw), UploadReader::WAIVER, ['waivered']));
        $this->assertSame(['field' => 'body.file', 'code' => 'required', 'message' => 'A file part named `file` is required.'], $p->errors[0]);
    }

    public function testUndeclaredFieldAndFilePartsAre422(): void
    {
        $png = self::image('png');
        $p = $this->problem(422, fn () => UploadReader::read(self::putFile($png, ['extra' => 'x']), UploadReader::HERALDRY));
        $this->assertSame(['field' => 'body.extra', 'code' => 'unknown_property', 'message' => 'Unknown property.'], $p->errors[0]);
        // a second file under another name
        $raw = self::part('file', $png, 'a.png') . self::part('file2', $png, 'b.png') . '--' . self::B . "--\r\n";
        $p = $this->problem(422, fn () => UploadReader::read(self::put($raw), UploadReader::HERALDRY));
        $this->assertSame('body.file2', $p->errors[0]['field']);
        // `file` sent as a plain field, and a declared field sent as a file
        $raw = self::part('file', $png) . '--' . self::B . "--\r\n";
        $this->assertSame('body.file', $this->problem(422, fn () => UploadReader::read(self::put($raw), UploadReader::HERALDRY))->errors[0]['field']);
        $raw = self::part('file', $png, 'a.png') . self::part('waivered', '1', 'w.txt') . '--' . self::B . "--\r\n";
        $this->assertSame('body.waivered', $this->problem(422, fn () => UploadReader::read(self::put($raw), UploadReader::WAIVER, ['waivered']))->errors[0]['field']);
    }

    public function testFieldValuesAreBoundedTextOnly(): void
    {
        $png = self::image('png');
        foreach (["\xC3\x28", "a\0b", str_repeat('a', UploadReader::FIELD_MAX_BYTES + 1)] as $bad) {
            $p = $this->problem(422, fn () => UploadReader::read(self::putFile($png, ['note' => $bad]), UploadReader::HERALDRY, ['note']));
            $this->assertSame('body.note', $p->errors[0]['field']);
        }
        $raw = self::part('note', 'x', null, 'application/json') . self::part('file', $png, 'a') . '--' . self::B . "--\r\n";
        $this->problem(422, fn () => UploadReader::read(self::put($raw), UploadReader::HERALDRY, ['note']));
        $raw = self::part('note', 'ok', null, 'text/plain; charset=utf-8') . self::part('file', $png, 'a') . '--' . self::B . "--\r\n";
        $this->assertSame(['note' => 'ok'], UploadReader::read(self::put($raw), UploadReader::HERALDRY, ['note'])['fields']);
    }

    public function testNotMultipartIs415AndMalformedIs400(): void
    {
        $this->problem(415, fn () => UploadReader::read(self::put('{}', 'PUT', 'application/json'), UploadReader::HERALDRY));
        $this->problem(415, fn () => UploadReader::read(self::put('', 'PUT', ''), UploadReader::HERALDRY));
        $this->problem(400, fn () => UploadReader::read(self::put('--' . self::B . "\r\nbroken"), UploadReader::HERALDRY));
        $this->assertTrue(UploadReader::isMultipart(self::put('')));
        $this->assertFalse(UploadReader::isMultipart(self::put('', 'PUT', 'application/json')));
    }

    public function testPatchUsesTheParserToo(): void
    {
        $raw = self::part('file', self::image('png'), 'a') . '--' . self::B . "--\r\n";
        $this->assertSame('image/png', UploadReader::read(self::put($raw, 'PATCH'), UploadReader::BANNER)['mime']);
    }

    public function testFuzzedImagesOnlyEverSucceedCleanlyOrRaise4xx(): void
    {
        $seeds = [self::image('png', 24, 24, true), self::image('jpeg', 24, 24), self::image('gif', 24, 24), self::image('webp', 24, 24)];
        mt_srand(4242);
        $ok = 0;
        for ($i = 0; $i < 400; $i++) {
            $m = $seeds[$i % 4];
            for ($j = 0, $n = mt_rand(1, 6); $j < $n; $j++) {
                $pos = mt_rand(0, strlen($m) - 1);
                $m = match (mt_rand(0, 3)) {
                    0 => substr_replace($m, chr(mt_rand(0, 255)), $pos, 1),
                    1 => substr($m, 0, max(8, $pos)),
                    2 => substr_replace($m, '<?php echo 1; ?>', $pos, 0),
                    default => substr_replace($m, str_repeat("\xFF", mt_rand(1, 8)), $pos, 0),
                };
            }
            try {
                $r = UploadReader::read(self::putFile($m), UploadReader::HERALDRY);
                $ok++;
                $this->assertContains($r['mime'], ['image/jpeg', 'image/png']);
                $this->assertSame($r['mime'], self::sniff($r['bytes']));
                $this->assertNotFalse(@imagecreatefromstring($r['bytes']));
                $this->assertStringNotContainsString('<?php', $r['bytes']);
            } catch (Problem $p) {
                $this->assertContains($p->status, [413, 415, 422], (string) $p->detail);
            }
        }
        $this->assertGreaterThan(0, $ok);
    }

    // -- POST: PHP's own $_FILES / $_POST -------------------------------------------------------------

    public function testPostReadsFilesAndForm(): void
    {
        $r = UploadReader::read(self::post(['file' => $this->phpFile(self::image('gif'))], ['waivered' => '0']), UploadReader::WAIVER, ['waivered']);
        $this->assertSame('image/jpeg', $r['mime']);
        $this->assertSame(['waivered' => '0'], $r['fields']);
    }

    public function testPostUploadErrors(): void
    {
        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE] as $err) {
            $this->problem(413, fn () => UploadReader::read(self::post(['file' => $this->phpFile('', $err)]), UploadReader::HERALDRY));
        }
        $p = $this->problem(422, fn () => UploadReader::read(self::post(['file' => $this->phpFile('', UPLOAD_ERR_NO_FILE)]), UploadReader::HERALDRY));
        $this->assertSame('required', $p->errors[0]['code']);
        $this->problem(400, fn () => UploadReader::read(self::post(['file' => $this->phpFile('', UPLOAD_ERR_PARTIAL)]), UploadReader::HERALDRY));
        $this->expectException(\RuntimeException::class);
        UploadReader::read(self::post(['file' => $this->phpFile('', UPLOAD_ERR_NO_TMP_DIR)]), UploadReader::HERALDRY);
    }

    public function testPostSizeIsMeasuredNotTrusted(): void
    {
        $f = $this->phpFile(self::image('png') . str_repeat("\0", 348001));
        $f['size'] = 10;
        $this->problem(413, fn () => UploadReader::read(self::post(['file' => $f]), UploadReader::HERALDRY));
    }

    public function testPostRefusesExtraFilesArraysAndUndeclaredForm(): void
    {
        $good = $this->phpFile(self::image('png'));
        $p = $this->problem(422, fn () => UploadReader::read(self::post(['file' => $good, 'other' => $good]), UploadReader::HERALDRY));
        $this->assertSame('body.other', $p->errors[0]['field']);
        $multi = ['name' => ['a', 'b'], 'type' => ['x', 'y'], 'tmp_name' => [$good['tmp_name'], $good['tmp_name']], 'error' => [0, 0], 'size' => [1, 1]];
        $this->assertSame('body.file', $this->problem(422, fn () => UploadReader::read(self::post(['file' => $multi]), UploadReader::HERALDRY))->errors[0]['field']);
        $this->assertSame('body.x', $this->problem(422, fn () => UploadReader::read(self::post(['file' => $good], ['x' => '1']), UploadReader::HERALDRY))->errors[0]['field']);
        $this->assertSame('body.waivered', $this->problem(422, fn () => UploadReader::read(self::post(['file' => $good], ['waivered' => ['a']]), UploadReader::WAIVER, ['waivered']))->errors[0]['field']);
        // a hostile form key is never echoed back
        $p = $this->problem(422, fn () => UploadReader::read(self::post(['file' => $good], ['<b>' => '1']), UploadReader::HERALDRY));
        $this->assertSame('body', $p->errors[0]['field']);
        // more than MAX_PARTS parts
        $form = [];
        for ($i = 0; $i < 8; $i++) {
            $form['f' . $i] = '1';
        }
        $this->problem(400, fn () => UploadReader::read(self::post(['file' => $good], $form), UploadReader::HERALDRY, array_keys($form)));
    }

    // -- validate-only (survey image, P3-41) ----------------------------------------------------------

    public function testValidateOnlyReturnsTheOriginalUploadPath(): void
    {
        $f = $this->phpFile(self::image('jpeg'));
        $r = UploadReader::validateOnly(self::post(['file' => $f], ['alt' => 'A']), UploadReader::SURVEY_IMAGE, ['alt']);
        $this->assertSame($f['tmp_name'], $r['path']);
        $this->assertSame('image/jpeg', $r['mime']);
        $this->assertSame(filesize($f['tmp_name']), $r['size']);
        $this->assertSame(['alt' => 'A'], $r['fields']);
        $this->assertArrayNotHasKey('bytes', $r);
    }

    public function testValidateOnlyStillSniffsCapsAndDecodes(): void
    {
        $this->problem(415, fn () => UploadReader::validateOnly(self::post(['file' => $this->phpFile('<svg xmlns="http://www.w3.org/2000/svg"/>')]), UploadReader::SURVEY_IMAGE));
        $this->problem(415, fn () => UploadReader::validateOnly(self::post(['file' => $this->phpFile(substr(self::image('png'), 0, 40))]), UploadReader::SURVEY_IMAGE));
        $this->problem(413, fn () => UploadReader::validateOnly(self::post(['file' => $this->phpFile(self::pngBomb(30000, 30000))]), UploadReader::SURVEY_IMAGE));
    }

    public function testSurveyImageIsJpegOrPngOnly(): void
    {
        foreach (['gif', 'webp'] as $fmt) {
            $p = $this->problem(415, fn () => UploadReader::validateOnly(self::post(['file' => $this->phpFile(self::image($fmt))]), UploadReader::SURVEY_IMAGE));
            $this->assertSame('The file must be JPEG or PNG.', $p->detail);
            $this->problem(415, fn () => UploadReader::read(self::putFile(self::image($fmt)), UploadReader::SURVEY_IMAGE));
        }
        foreach (['png' => 'image/png', 'jpeg' => 'image/jpeg'] as $fmt => $mime) {
            $this->assertSame($mime, UploadReader::validateOnly(self::post(['file' => $this->phpFile(self::image($fmt))]), UploadReader::SURVEY_IMAGE)['mime']);
        }
    }

    public function testFilenameStarAloneMakesTheFilePart(): void
    {
        $raw = '--' . self::B . "\r\nContent-Disposition: form-data; name=\"file\"; filename*=UTF-8''x.png\r\n\r\n" . self::image('png') . "\r\n--" . self::B . "--\r\n";
        $this->assertSame('image/png', UploadReader::read(self::put($raw), UploadReader::HERALDRY)['mime']);
    }

    public function testDeclaredFieldNamesArePlainIdentifiers(): void
    {
        foreach (['a.b', '_x', '1a', 'a-b', 'file', ''] as $bad) {
            try {
                UploadReader::read(self::putFile(self::image('png')), UploadReader::HERALDRY, [$bad]);
                $this->fail('accepted declared name ' . $bad);
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], UploadReader::read(self::putFile(self::image('png')), UploadReader::HERALDRY, ['offset_x', 'Logo2'])['fields']);
    }

    public function testValidateOnlyNeedsAPhpUpload(): void
    {
        $this->expectException(\LogicException::class);
        UploadReader::validateOnly(self::putFile(self::image('png')), UploadReader::SURVEY_IMAGE);
    }

    /**
     * H-13 F-6: GD decodes with the system libgd allocate outside PHP's memory accounting (memory_limit never sees them),
     * so concurrent large uploads were bounded only by the FPM worker count. Decoding and re-encoding now hold a slot of
     * the site-wide upload semaphore: with every slot taken, an upload is 503 busy before GD allocates anything.
     */
    public function testDecodingHoldsAnUploadSlotAndIsBusyWhenNoneIsFree(): void
    {
        $store = new \Ork\Api\RateLimit\ArrayStore();
        \Ork\Api\Kernel\Context::useShared(new \Ork\Api\RateLimit\Semaphore($store), null, null);
        try {
            for ($i = 0; $i < \Ork\Api\RateLimit\Limits::UPLOAD_CONCURRENCY; $i++) {
                $this->assertTrue($store->add('sem:upload:' . $i, 'other', 30));
            }
            $p = $this->problem(503, fn () => UploadReader::read(self::putFile(self::image('png')), UploadReader::HERALDRY));
            $this->assertSame('busy', $p->errorCode);
            $this->problem(503, fn () => UploadReader::validateOnly(self::post(['file' => $this->phpFile(self::image('png'))]), UploadReader::SURVEY_IMAGE));
            // A free slot: the upload runs and gives the slot back.
            $store->delete('sem:upload:0');
            $this->assertSame('image/png', UploadReader::read(self::putFile(self::image('png')), UploadReader::HERALDRY)['mime']);
            $this->assertNull($store->get('sem:upload:0'));
            // A route wraps the read and the domain's own decode in one slot: the read inside takes no second one.
            $mime = UploadReader::withSlot(function () use ($store): string {
                $this->assertNotNull($store->get('sem:upload:0'), 'the route holds the one free slot');
                return UploadReader::read(self::putFile(self::image('png')), UploadReader::HERALDRY)['mime'];
            });
            $this->assertSame('image/png', $mime);
            $this->assertNull($store->get('sem:upload:0'));
        } finally {
            \Ork\Api\Kernel\Context::useShared(null, null, null);
        }
    }

    public function testReaderCreatesNoTempFiles(): void
    {
        // PHP's own temp files (tmpfile, tempnam, php://temp spill-over) are named php*; other processes share the dir
        $mine = fn (): array => array_values(preg_grep('/^php/i', scandir(sys_get_temp_dir())) ?: []);
        $before = $mine();
        UploadReader::read(self::putFile(self::jpegWithExif(3)), UploadReader::PLAYER_IMAGE);
        UploadReader::read(self::putFile(self::image('webp', 30, 30, true)), UploadReader::HERALDRY);
        $this->assertSame([], array_values(array_diff($mine(), $before)));
    }
}
