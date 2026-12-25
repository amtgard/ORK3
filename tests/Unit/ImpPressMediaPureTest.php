<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Press Kit media statics that never touch storage: the zip directory reader,
 * the IPTC block, the serving headers and the size messages.
 */
final class ImpPressMediaPureTest extends TestCase
{
    /** @var list<string> */
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
    }

    private function tmpFile(string $bytes): string
    {
        $f = tempnam(sys_get_temp_dir(), 'imppm');
        file_put_contents($f, $bytes);
        $this->tmp[] = $f;
        return $f;
    }

    /**
     * A store-only zip. $flags is the general-purpose flag word of every entry
     * (bit 0 = encrypted).
     *
     * @param array<string, string> $entries
     */
    private static function zipBytes(array $entries, int $flags = 0): string
    {
        $local = '';
        $central = '';
        foreach ($entries as $name => $data) {
            $crc = crc32($data);
            $len = strlen($data);
            $offset = strlen($local);
            $local .= pack('VvvvvvVVVvv', 0x04034b50, 20, $flags, 0, 0, 0, $crc, $len, $len, strlen($name), 0) . $name . $data;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, $flags, 0, 0, 0, $crc, $len, $len, strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        }
        $n = count($entries);
        return $local . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($central), strlen($local), 0);
    }

    private function jpeg(): string
    {
        $gd = imagecreatetruecolor(32, 24);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 200, 40, 40));
        $f = $this->tmpFile('');
        imagejpeg($gd, $f, 90);
        imagedestroy($gd);
        return $f;
    }

    public function testConstants(): void
    {
        $this->assertSame(8388608, ImpPressMedia::MAX_BYTES);
        $this->assertSame(5242880, ImpPressMedia::MAX_IMAGE_BYTES);
        $this->assertSame(30000000, ImpPressMedia::MAX_PIXELS);
        $this->assertSame(['pdf', 'docx', 'odt', 'png', 'jpeg', 'webp'], array_keys(ImpPressMedia::KINDS));
        $this->assertSame(['jpg', 'image/jpeg', 'graphic'], ImpPressMedia::KINDS['jpeg']);
        $this->assertSame('document', ImpPressMedia::KINDS['odt'][2]);
    }

    public function testZipEntriesReadsAStoreOnlyZip(): void
    {
        $e = ImpPressMedia::zipEntries($this->tmpFile(self::zipBytes(['mimetype' => 'abc', 'dir/b.xml' => '<x/>'])));
        $this->assertNotNull($e);
        $this->assertCount(2, $e);
        $this->assertSame('mimetype', $e[0]['name']);
        $this->assertSame(0, $e[0]['method']);
        $this->assertSame(3, $e[0]['csize']);
        $this->assertSame(3, $e[0]['usize']);
        $this->assertSame(0, $e[0]['offset']);
        $this->assertFalse($e[0]['encrypted']);
        $this->assertSame('dir/b.xml', $e[1]['name']);
        $this->assertGreaterThan(0, $e[1]['offset']);
    }

    public function testZipEntriesFlagsEncryption(): void
    {
        $e = ImpPressMedia::zipEntries($this->tmpFile(self::zipBytes(['a.txt' => 'x'], 1)));
        $this->assertNotNull($e);
        $this->assertTrue($e[0]['encrypted']);
    }

    public function testZipEntriesNullForTruncatedOrNonZip(): void
    {
        $zip = self::zipBytes(['a.txt' => 'hello', 'b.txt' => 'world']);
        $this->assertNull(ImpPressMedia::zipEntries($this->tmpFile(substr($zip, 0, strlen($zip) - 10))));
        $this->assertNull(ImpPressMedia::zipEntries($this->tmpFile(substr($zip, 0, 40))));
        $this->assertNull(ImpPressMedia::zipEntries($this->tmpFile('just text')));
        $this->assertNull(ImpPressMedia::zipEntries('/nonexistent/' . bin2hex(random_bytes(4))));
    }

    public function testZipEntriesNullForZip64Markers(): void
    {
        $zip = self::zipBytes(['a.txt' => 'x']);
        // Entry count 0xFFFF in the end record means "see the zip64 record".
        $zip64 = substr($zip, 0, -12) . pack('vv', 0xFFFF, 0xFFFF) . substr($zip, -8);
        $this->assertNull(ImpPressMedia::zipEntries($this->tmpFile($zip64)));
    }

    public function testIptcRoundTripsANonAsciiCredit(): void
    {
        $fields = [
            '2#080' => 'Zoë Ångström',
            '2#110' => 'Photo: Zoë Ångström',
            '2#116' => '© Zoë Ångström. Press use under Amtgard Press Use press-1.0; credit required.',
            '2#120' => trim(str_repeat('Caption words ', 40)),
            '2#105' => 'Spring war',
            '2#115' => 'Kingdom of the Celestial Kingdom',
        ];
        $block = ImpPressMedia::iptcBlock($fields);
        $bytes = iptcembed($block, $this->jpeg());
        $this->assertIsString($bytes);
        $out = $this->tmpFile($bytes);
        getimagesize($out, $info);
        $this->assertArrayHasKey('APP13', $info);
        $parsed = iptcparse($info['APP13']);
        $this->assertIsArray($parsed);
        foreach ($fields as $k => $v) {
            $this->assertSame($v, $parsed[$k][0], $k);
        }
        $this->assertSame("\x1B%G", $parsed['1#090'][0], 'Values are declared UTF-8.');
    }

    public function testIptcBlockDropsBadKeysAndControlCharacters(): void
    {
        $parsed = iptcparse(ImpPressMedia::iptcBlock(['2#080' => "A\x00B\nC", 'nope' => 'x', '9#999' => 'y']));
        $this->assertSame('ABC', $parsed['2#080'][0]);
        $this->assertArrayNotHasKey('nope', $parsed);
        $this->assertArrayNotHasKey('9#999', $parsed);
    }

    public function testHeadersFor(): void
    {
        $pdf = ImpPressMedia::headersFor('pdf', 'kit-release-v1.pdf', 1234);
        $this->assertContains('Content-Type: application/pdf', $pdf);
        $this->assertContains('Content-Length: 1234', $pdf);
        $this->assertContains('X-Content-Type-Options: nosniff', $pdf);
        $this->assertContains('Cache-Control: private, no-cache', $pdf);
        $this->assertContains('Content-Disposition: inline; filename="kit-release-v1.pdf"', $pdf);
        $this->assertContains("Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'self'", $pdf);

        $docx = ImpPressMedia::headersFor('docx', 'letter-v2.docx', 10);
        $this->assertContains('Content-Type: ' . ImpPressMedia::KINDS['docx'][1], $docx);
        $this->assertContains('Content-Disposition: attachment; filename="letter-v2.docx"', $docx);
        $this->assertContains('X-Content-Type-Options: nosniff', $docx);

        $png = ImpPressMedia::headersFor('png', 'poster.png', 10);
        $this->assertContains('Content-Type: image/png', $png);
        $this->assertContains('Content-Disposition: attachment; filename="poster.png"', $png);
        $this->assertContains('X-Content-Type-Options: nosniff', $png);
        foreach ($png as $line) {
            $this->assertStringStartsNotWith('Content-Security-Policy', $line);
        }
    }

    public function testHeadersForQuotesTheFilenameSafely(): void
    {
        $h = ImpPressMedia::headersFor('png', "a\"b\\c\r\nX-Evil: 1.png", 5);
        foreach ($h as $line) {
            $this->assertStringNotContainsString("\r", $line);
            $this->assertStringNotContainsString("\n", $line);
            $this->assertStringStartsNotWith('X-Evil', $line);
        }
        $this->assertContains('Content-Disposition: attachment; filename="a_b_c__X-Evil: 1.png"', $h);

        $u = ImpPressMedia::headersFor('jpeg', 'photo-by-zoë.jpg', 5);
        $this->assertContains("Content-Disposition: attachment; filename=\"photo-by-zo_.jpg\"; filename*=UTF-8''photo-by-zo%C3%AB.jpg", $u);

        $unknown = ImpPressMedia::headersFor('exe', 'x.exe', 5);
        $this->assertContains('Content-Type: application/octet-stream', $unknown);
        $this->assertContains('Content-Disposition: attachment; filename="x.exe"', $unknown);
    }

    public function testSizeError(): void
    {
        $this->assertSame("8 MB is the limit. Export the PDF at 'smallest file size' or 'standard'.", ImpPressMedia::sizeError('pdf'));
        $this->assertSame('8 MB is the limit. Save a smaller copy and try again.', ImpPressMedia::sizeError('docx'));
        $this->assertSame('8 MB is the limit. Save a smaller copy and try again.', ImpPressMedia::sizeError());
        $this->assertSame('5 MB is the limit for images. Save a smaller copy and try again.', ImpPressMedia::sizeError('png'));
        $this->assertSame(ImpPressMedia::sizeError('png'), ImpPressMedia::sizeError('jpeg'));
        $this->assertSame(ImpPressMedia::sizeError('png'), ImpPressMedia::sizeError('webp'));
    }
}
