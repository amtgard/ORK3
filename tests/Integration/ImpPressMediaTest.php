<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Press Kit file sniffing and storage: the six accepted kinds, every refusal
 * message, the 8 MB document and 5 MB graphic ceilings, byte-for-byte PDFs,
 * GD re-encoded graphics under DIR_IMP/press/{yyyymm}/, and IPTC credit
 * embedding that never touches the source file. No database.
 */
final class ImpPressMediaTest extends TestCase
{
    private ImpPressMedia $m;

    /** @var list<string> */
    private array $keys = [];

    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->m = new ImpPressMedia();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
    }

    protected function tearDown(): void
    {
        foreach ($this->keys as $key) {
            $this->m->delete($key);
        }
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
    }

    // ---------------------------------------------------------------- fixtures

    private function tmpFile(string $bytes = ''): string
    {
        $f = tempnam(sys_get_temp_dir(), 'imppm');
        file_put_contents($f, $bytes);
        $this->tmp[] = $f;
        return $f;
    }

    /** @param array<string, string> $entries */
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

    /** @param array<string, string> $entries */
    private function zip(array $entries, int $flags = 0): string
    {
        return $this->tmpFile(self::zipBytes($entries, $flags));
    }

    private function docx(): string
    {
        return $this->zip(['[Content_Types].xml' => '<Types/>', '_rels/.rels' => '<Relationships/>', 'word/document.xml' => '<w:document/>']);
    }

    private function docm(): string
    {
        return $this->zip(['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>', 'word/vbaProject.bin' => 'VBA']);
    }

    private function odt(array $extra = []): string
    {
        return $this->zip(['mimetype' => 'application/vnd.oasis.opendocument.text', 'content.xml' => '<office:document-content/>'] + $extra);
    }

    private function encryptedZip(): string
    {
        return $this->zip(['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>'], 1);
    }

    private const PDF_BODY = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [] /Count 0 >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    private function pdf(): string
    {
        return $this->tmpFile(self::PDF_BODY);
    }

    private function pdfWith(string $token): string
    {
        return $this->tmpFile("%PDF-1.4\n1 0 obj << /Type /Catalog /OpenAction << /S {$token} /JS (app.alert(1)) >> >> endobj\n%%EOF\n");
    }

    /** The script dictionary is hidden inside a Flate-compressed object stream. */
    private function pdfWithObjStmScript(): string
    {
        $z = gzcompress('3 0 << /S /JavaScript /JS (app.alert(1)) >>');
        return $this->tmpFile("%PDF-1.5\n4 0 obj << /Type /ObjStm /N 1 /First 4 /Filter /FlateDecode /Length " . strlen($z) . " >>\nstream\n" . $z . "\nendstream\nendobj\n%%EOF\n");
    }

    private function pdfOfBytes(int $n): string
    {
        return $this->tmpFile(self::PDF_BODY . str_repeat('%', $n - strlen(self::PDF_BODY)));
    }

    private function textFile(): string
    {
        return $this->tmpFile("These are my notes.\nNot a PDF at all.\n");
    }

    private function svgFile(): string
    {
        return $this->tmpFile("\xEF\xBB\xBF  <?xml version=\"1.0\"?>\n<svg xmlns=\"http://www.w3.org/2000/svg\"><script>alert(1)</script></svg>");
    }

    private function pngGd(bool $alpha = true, int $w = 40, int $h = 30): \GdImage
    {
        $gd = imagecreatetruecolor($w, $h);
        imagealphablending($gd, false);
        imagesavealpha($gd, true);
        imagefill($gd, 0, 0, imagecolorallocatealpha($gd, 20, 40, 90, $alpha ? 127 : 0));
        imagefilledrectangle($gd, 5, 5, 15, 15, imagecolorallocatealpha($gd, 250, 10, 10, 0));
        return $gd;
    }

    private function png(bool $alpha = true): string
    {
        $f = $this->tmpFile();
        imagepng($this->pngGd($alpha), $f);
        return $f;
    }

    /** A real PNG padded with a private ancillary chunk to exactly $n bytes. */
    private function pngOfBytes(int $n): string
    {
        ob_start();
        imagepng($this->pngGd(false, 8, 8));
        $png = (string) ob_get_clean();
        $iend = substr($png, -12);
        $body = substr($png, 0, -12);
        $pad = $n - strlen($png) - 12;
        $data = str_repeat('a', $pad);
        $chunk = pack('N', $pad) . 'prVt' . $data . pack('N', crc32('prVt' . $data));
        return $this->tmpFile($body . $chunk . $iend);
    }

    /** A PNG whose header claims $w x $h; getimagesize() reads the header only. */
    private function pngHeader(int $w, int $h): string
    {
        $ihdr = 'IHDR' . pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0);
        return $this->tmpFile("\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr)));
    }

    /** A JPEG carrying an EXIF APP1 segment with a recognisable marker. */
    private function jpegWithExif(): string
    {
        $gd = imagecreatetruecolor(64, 48);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 30, 160, 60));
        ob_start();
        imagejpeg($gd, null, 90);
        $jpeg = (string) ob_get_clean();
        $tiff = "MM\x00\x2A\x00\x00\x00\x08" . "\x00\x01" . "\x01\x0F\x00\x02\x00\x00\x00\x08\x00\x00\x00\x1A" . "\x00\x00\x00\x00" . "SECRETGPS\x00";
        $app1 = "Exif\x00\x00" . $tiff;
        return $this->tmpFile(substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpeg, 2));
    }

    private function webp(): string
    {
        $f = $this->tmpFile();
        imagewebp($this->pngGd(false), $f, 90);
        return $f;
    }

    /** @return array<string, mixed> */
    private function stored(string $path, string $kind): array
    {
        $r = $this->m->store($path, $kind);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $r['FileKey']);
        $this->keys[] = $r['FileKey'];
        return $r;
    }

    // ------------------------------------------------------------------ sniff

    public function testSniffAcceptsEachOfTheSixKinds(): void
    {
        $cases = [
            [$this->pdf(), 'kit.pdf', 'pdf', 'document'],
            [$this->docx(), 'letter.docx', 'docx', 'document'],
            [$this->odt(), 'letter.odt', 'odt', 'document'],
            [$this->png(), 'logo.png', 'png', 'graphic'],
            [$this->jpegWithExif(), 'poster.jpg', 'jpeg', 'graphic'],
            [$this->webp(), 'poster.webp', 'webp', 'graphic'],
        ];
        foreach ($cases as [$path, $name, $kind, $family]) {
            $r = $this->m->sniff($path, $name);
            $this->assertSame(0, $r['Status'], $name . ': ' . $r['Error']);
            $this->assertSame('', $r['Error']);
            $this->assertSame($kind, $r['Kind'], $name);
            $this->assertSame($family, $r['Family'], $name);
            $this->assertSame(ImpPressMedia::KINDS[$kind][0], $r['Ext'], $name);
            $this->assertSame(ImpPressMedia::KINDS[$kind][1], $r['Mime'], $name);
            $this->assertSame(filesize($path), $r['Bytes'], $name);
        }
    }

    public function testSniffKindComesFromTheBytesNotTheName(): void
    {
        $this->assertSame('pdf', $this->m->sniff($this->pdf(), 'image.png')['Kind']);
        $this->assertSame('png', $this->m->sniff($this->png(), '')['Kind']);
    }

    public function testSniffRefusesWhatItCannotProve(): void
    {
        foreach ([
            [$this->svgFile(), 'logo.svg'], [$this->zip(['a.txt' => 'x']), 'files.zip'], [$this->docm(), 'letter.docm'],
            [$this->pdfWith('/JavaScript'), 'form.pdf'], [$this->textFile(), 'notes.pdf'], [$this->encryptedZip(), 'letter.docx'],
        ] as [$path, $name]) {
            $this->assertSame(1, $this->m->sniff($path, $name)['Status'], $name);
        }
        $this->assertSame('document', $this->m->sniff($this->pdf(), 'kit.pdf')['Family']);
    }

    public function testSniffRefusalMessages(): void
    {
        $cases = [
            "That file couldn't be read." => [$this->tmpFile(''), '/nonexistent/' . bin2hex(random_bytes(4))],
            "That PDF contains scripts. Export it again as a plain PDF." => [$this->pdfWith('/JavaScript'), $this->pdfWith('/Launch'), $this->pdfWith('/J#61vaScript'), $this->pdfWithObjStmScript()],
            "That's a .zip. Upload the files inside it one at a time." => [$this->zip(['a.txt' => 'x'])],
            "That document contains macros. Save it as a plain .docx or .odt (no macros) and try again." => [$this->docm(), $this->odt(['Basic/Standard/Module1.xml' => '<m/>']), $this->odt(['Scripts/python/x.py' => 'x'])],
            "That file is password-protected. Remove the password and try again." => [$this->encryptedZip()],
            "SVG files can't be uploaded here. Export a PNG instead." => [$this->svgFile(), $this->tmpFile('<svg xmlns="http://www.w3.org/2000/svg"/>')],
            "That file type can't be uploaded. Use PDF, DOCX, ODT, PNG, JPEG or WebP." => [$this->textFile(), $this->tmpFile("GIF89a\x01\x00\x01\x00\x00\x00\x00;")],
            "That image is too large to process. Save it smaller and try again." => [$this->pngHeader(6000, 5200)],
        ];
        foreach ($cases as $message => $paths) {
            foreach ($paths as $i => $path) {
                $r = $this->m->sniff($path, 'upload');
                $this->assertSame(1, $r['Status'], $message . ' #' . $i);
                $this->assertSame($message, $r['Error'], $message . ' #' . $i);
            }
        }
    }

    public function testOdtNeedsAStoredMimetypeFirst(): void
    {
        $wrongOrder = $this->zip(['content.xml' => '<x/>', 'mimetype' => 'application/vnd.oasis.opendocument.text']);
        $this->assertSame("That's a .zip. Upload the files inside it one at a time.", $this->m->sniff($wrongOrder, 'a.odt')['Error']);
        $spreadsheet = $this->zip(['mimetype' => 'application/vnd.oasis.opendocument.spreadsheet', 'content.xml' => '<x/>']);
        $this->assertSame(1, $this->m->sniff($spreadsheet, 'a.ods')['Status']);
    }

    public function testCeilingsAre8MbForDocumentsAnd5MbForGraphics(): void
    {
        $this->assertSame(0, $this->m->sniff($this->pdfOfBytes(8388608), 'a.pdf')['Status']);
        $over = $this->m->sniff($this->pdfOfBytes(8388609), 'a.pdf');
        $this->assertSame(1, $over['Status']);
        $this->assertSame("8 MB is the limit. Export the PDF at 'smallest file size' or 'standard'.", $over['Error']);
        $this->assertSame('8 MB is the limit. Save a smaller copy and try again.', $this->m->sniff($this->pdfOfBytes(8388609), 'a.docx')['Error']);

        $this->assertSame(0, $this->m->sniff($this->pngOfBytes(5242880), 'a.png')['Status']);
        $big = $this->m->sniff($this->pngOfBytes(5242881), 'a.png');
        $this->assertSame(1, $big['Status']);
        $this->assertSame(ImpPressMedia::sizeError('png'), $big['Error']);
    }

    // ------------------------------------------------------------------ store

    public function testStoreKeepsPdfBytesReencodesImagesAndWritesUnderPress(): void
    {
        $src = $this->pdf();
        $r = $this->stored($src, 'pdf');
        $this->assertSame('pdf', $r['Ext']);
        $this->assertSame('application/pdf', $r['Mime']);
        $this->assertSame(filesize($src), $r['Bytes']);
        $path = $this->m->path($r['FileKey'], 'pdf');
        $this->assertNotNull($path);
        $this->assertStringStartsWith(DIR_IMP, $path);
        $this->assertStringContainsString('/press/' . date('Ym') . '/', $path);
        $this->assertSame(sha1_file($src), sha1_file($path));

        $docx = $this->docx();
        $d = $this->stored($docx, 'docx');
        $this->assertSame(sha1_file($docx), sha1_file($this->m->path($d['FileKey'], 'docx')));

        $jpeg = $this->jpegWithExif();
        $this->assertStringContainsString('SECRETGPS', (string) file_get_contents($jpeg));
        $j = $this->stored($jpeg, 'jpeg');
        $this->assertSame('jpg', $j['Ext']);
        $this->assertSame([64, 48], [$j['Width'], $j['Height']]);
        $jp = $this->m->path($j['FileKey'], 'jpg');
        $this->assertStringNotContainsString('SECRETGPS', (string) file_get_contents($jp));
        $this->assertStringNotContainsString('Exif', (string) file_get_contents($jp));
        $this->assertSame(IMAGETYPE_JPEG, getimagesize($jp)[2]);
        $this->assertSame(filesize($jp), $j['Bytes']);

        $p = $this->stored($this->png(true), 'png');
        $pp = $this->m->path($p['FileKey'], 'png');
        $gd = imagecreatefrompng($pp);
        $this->assertSame(127, (imagecolorat($gd, 30, 25) >> 24) & 0x7F, 'PNG keeps its transparency.');
        $this->assertSame(0, (imagecolorat($gd, 10, 10) >> 24) & 0x7F);

        $w = $this->stored($this->webp(), 'webp');
        $this->assertSame(IMAGETYPE_WEBP, getimagesize($this->m->path($w['FileKey'], 'webp'))[2]);
        $this->assertSame(0664, fileperms($this->m->path($w['FileKey'], 'webp')) & 0777);
    }

    public function testStoreRefusesUnknownKindsAndBytesThatAreNotTheKind(): void
    {
        $this->assertSame(1, $this->m->store($this->pdf(), 'exe')['Status']);
        $this->assertSame(1, $this->m->store($this->textFile(), 'png')['Status']);
        $this->assertSame(1, $this->m->store($this->png(), 'jpeg')['Status']);
        $this->assertSame(1, $this->m->store($this->textFile(), 'pdf')['Status']);
    }

    public function testPathDeleteAndStoredFiles(): void
    {
        $r = $this->stored($this->pdf(), 'pdf');
        $key = $r['FileKey'];
        $this->assertNull($this->m->path($key, 'png'), 'Wrong extension.');
        $this->assertNull($this->m->path('../../etc/passwd', 'pdf'));
        $this->assertNull($this->m->path(strtoupper($key), 'pdf'));
        $this->assertNull($this->m->path($key, '*'));

        $all = $this->m->storedFiles();
        $this->assertArrayHasKey($key, $all);
        $this->assertSame($this->m->path($key, 'pdf'), $all[$key]['path']);
        $this->assertSame($r['Bytes'], $all[$key]['bytes']);
        $this->assertGreaterThan(0, $all[$key]['mtime']);

        $this->assertSame([], $this->m->delete($key));
        $this->assertNull($this->m->path($key, 'pdf'));
        $this->assertArrayNotHasKey($key, $this->m->storedFiles());
        $this->assertSame([], $this->m->delete('not-a-key'));
    }

    // ------------------------------------------------------------------- IPTC

    public function testJpegWithIptcCarriesTheFieldsAndLeavesTheSourceAlone(): void
    {
        $src = $this->jpegWithExif();
        $before = sha1_file($src);
        $bytes = $this->m->jpegWithIptc($src, ['2#080' => 'Zoë Ångström', '2#110' => 'Photo: Zoë Ångström']);
        $this->assertIsString($bytes);
        $this->assertSame($before, sha1_file($src));
        $out = $this->tmpFile($bytes);
        $info = [];
        $this->assertSame(IMAGETYPE_JPEG, getimagesize($out, $info)[2]);
        $parsed = iptcparse($info['APP13']);
        $this->assertSame('Zoë Ångström', $parsed['2#080'][0]);
        $this->assertSame('Photo: Zoë Ångström', $parsed['2#110'][0]);

        $this->assertNull($this->m->jpegWithIptc($this->png(), ['2#080' => 'x']));
        $this->assertNull($this->m->jpegWithIptc('/nonexistent.jpg', ['2#080' => 'x']));
    }

    public function testWebJpegWithIptcDecodesWebpOrJpeg(): void
    {
        foreach ([$this->webp(), $this->jpegWithExif()] as $src) {
            $before = sha1_file($src);
            $bytes = $this->m->webJpegWithIptc($src, ['2#110' => 'Photo: Zoë Ångström']);
            $this->assertIsString($bytes);
            $this->assertSame($before, sha1_file($src));
            $out = $this->tmpFile($bytes);
            $info = [];
            $this->assertSame(IMAGETYPE_JPEG, getimagesize($out, $info)[2]);
            $this->assertSame('Photo: Zoë Ångström', iptcparse($info['APP13'])['2#110'][0]);
            $this->assertStringNotContainsString('SECRETGPS', $bytes);
        }
        $this->assertNull($this->m->webJpegWithIptc($this->textFile(), ['2#110' => 'x']));
    }
}
