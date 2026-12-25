<?php

/**
 * IMP Press Kit files: sniffing, storage, a small zip directory reader and
 * IPTC credit embedding. No SQL: ImpPress stores the FileKey this returns.
 *
 * sniff() decides the kind from the bytes, never from the client's name or
 * label (the name only words a size refusal). Documents (PDF, DOCX, ODT) are
 * kept byte-for-byte and capped at 8 MB; graphics (PNG, JPEG, WebP) are capped
 * at 5 MB and re-encoded by GD on store, which strips every bit of metadata
 * and proves the bytes are an image. SVG is never accepted.
 *
 * Files live under DIR_IMP . 'press/{yyyymm}/{key}.{ext}', which the nginx
 * /assets/imp/ deny covers; they are served only through access-checked
 * actions that emit headersFor() verbatim.
 *
 * The app image has no php-zip, so zipEntries() reads the central directory
 * itself (store-only and deflated entries alike; it never inflates).
 */
class ImpPressMedia
{
    public const MAX_BYTES = 8388608;        // documents
    public const MAX_IMAGE_BYTES = 5242880;  // graphics (suite Ruling R27)
    public const MAX_PIXELS = 30000000;
    public const PDF_INLINE = true;
    public const KINDS = [   // kind => [ext, mime, family]
        'pdf' => ['pdf', 'application/pdf', 'document'],
        'docx' => ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'document'],
        'odt' => ['odt', 'application/vnd.oasis.opendocument.text', 'document'],
        'png' => ['png', 'image/png', 'graphic'],
        'jpeg' => ['jpg', 'image/jpeg', 'graphic'],
        'webp' => ['webp', 'image/webp', 'graphic'],
    ];

    private const MAX_ZIP_ENTRIES = 2000;
    private const ODT_MIME = 'application/vnd.oasis.opendocument.text';
    private const IMAGE_TYPES = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpeg', IMAGETYPE_WEBP => 'webp'];
    private const JPEG_QUALITY = 90;
    private const WEBP_QUALITY = 90;
    private const PNG_LEVEL = 6;
    private const WEB_JPEG_QUALITY = 88;
    /** Most bytes one PDF object stream may inflate to while looking for hidden names. */
    private const OBJSTM_INFLATE_CAP = 16777216;

    private const E_READ = "That file couldn't be read.";
    private const E_PDF_SCRIPT = 'That PDF contains scripts. Export it again as a plain PDF.';
    private const E_ENCRYPTED = 'That file is password-protected. Remove the password and try again.';
    private const E_MACROS = 'That document contains macros. Save it as a plain .docx or .odt (no macros) and try again.';
    private const E_ZIP = "That's a .zip. Upload the files inside it one at a time.";
    private const E_PIXELS = 'That image is too large to process. Save it smaller and try again.';
    private const E_SVG = "SVG files can't be uploaded here. Export a PNG instead.";
    private const E_TYPE = "That file type can't be uploaded. Use PDF, DOCX, ODT, PNG, JPEG or WebP.";
    private const E_SAVE = "The file couldn't be saved. Please try again.";
    private const E_SIZE_PDF = "8 MB is the limit. Export the PDF at 'smallest file size' or 'standard'.";
    private const E_SIZE_DOC = '8 MB is the limit. Save a smaller copy and try again.';
    private const E_SIZE_IMAGE = '5 MB is the limit for images. Save a smaller copy and try again.';

    public function __construct()
    {
    }

    // -----------------------------------------------------------------------
    // Sniffing (presskit-design 5.2)
    // -----------------------------------------------------------------------

    /**
     * Decide what an uploaded file is from its bytes.
     *
     * @return array{Status:int, Error:string, Kind?:string, Ext?:string, Mime?:string, Family?:string, Bytes?:int}
     */
    public function sniff(string $tmpPath, string $clientName = ''): array
    {
        // 1. Readable at all.
        if (!is_file($tmpPath) || !is_readable($tmpPath)) {
            return self::fail(self::E_READ);
        }
        $bytes = filesize($tmpPath);
        if ($bytes === false || $bytes === 0) {
            return self::fail(self::E_READ);
        }
        // 2. The document ceiling, before anything is read.
        if ($bytes > self::MAX_BYTES) {
            return self::fail(self::sizeError(self::kindFromName($clientName)));
        }
        $fh = @fopen($tmpPath, 'rb');
        if ($fh === false) {
            return self::fail(self::E_READ);
        }
        $head = (string) fread($fh, 1024);
        fclose($fh);

        // 3. PDF.
        if (str_starts_with($head, '%PDF-')) {
            $scripted = self::pdfHasScript($tmpPath);
            if ($scripted === null) {
                return self::fail(self::E_READ);
            }
            return $scripted ? self::fail(self::E_PDF_SCRIPT) : self::ok('pdf', $bytes);
        }

        // 4. Zip containers: DOCX, ODT, or a refusal.
        if (str_starts_with($head, "PK\x03\x04")) {
            return $this->sniffZip($tmpPath, $bytes);
        }

        // An encrypted Office file is an OLE compound file, not a zip.
        if (str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")
            && in_array(strtolower(pathinfo($clientName, PATHINFO_EXTENSION)), ['docx', 'odt'], true)) {
            return self::fail(self::E_ENCRYPTED);
        }

        // 5. Raster images.
        $info = @getimagesize($tmpPath);
        if (is_array($info) && isset(self::IMAGE_TYPES[$info[2]])) {
            $kind = self::IMAGE_TYPES[$info[2]];
            if ($bytes > self::MAX_IMAGE_BYTES) {
                return self::fail(self::sizeError($kind));
            }
            $w = (int) $info[0];
            $h = (int) $info[1];
            if ($w < 1 || $h < 1) {
                return self::fail(self::E_READ);
            }
            if ($w * $h > self::MAX_PIXELS) {
                return self::fail(self::E_PIXELS);
            }
            return self::ok($kind, $bytes);
        }

        // 6. SVG gets its own message.
        $trimmed = ltrim(str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head);
        if ((str_starts_with($trimmed, '<?xml') || str_starts_with($trimmed, '<svg')) && stripos($head, '<svg') !== false) {
            return self::fail(self::E_SVG);
        }

        // 7. Anything else.
        return self::fail(self::E_TYPE);
    }

    private function sniffZip(string $path, int $bytes): array
    {
        $entries = self::zipEntries($path);
        if ($entries === null || count($entries) > self::MAX_ZIP_ENTRIES) {
            return self::fail(self::E_READ);
        }
        foreach ($entries as $e) {
            if ($e['encrypted']) {
                return self::fail(self::E_ENCRYPTED);
            }
        }
        $names = [];
        foreach ($entries as $e) {
            $name = $e['name'];
            $base = basename(str_replace('\\', '/', $name));
            if (strcasecmp($base, 'vbaProject.bin') === 0 || str_starts_with($name, 'Basic/') || str_starts_with($name, 'Scripts/')) {
                return self::fail(self::E_MACROS);
            }
            $names[$name] = true;
        }
        if (isset($names['[Content_Types].xml'], $names['word/document.xml'])) {
            return self::ok('docx', $bytes);
        }
        $first = $entries[0] ?? null;
        if ($first !== null && $first['name'] === 'mimetype' && $first['method'] === 0
            && $first['csize'] === strlen(self::ODT_MIME) && isset($names['content.xml'])
            && self::zipStoredBytes($path, $first) === self::ODT_MIME) {
            return self::ok('odt', $bytes);
        }
        return self::fail(self::E_ZIP);
    }

    /**
     * Whether a PDF names /JavaScript or /Launch anywhere, including inside
     * Flate-compressed object streams and with #xx-escaped name characters.
     * null when the file cannot be read.
     */
    private static function pdfHasScript(string $path): ?bool
    {
        $data = @file_get_contents($path);
        if ($data === false) {
            return null;
        }
        if (self::namesScript($data)) {
            return true;
        }
        // Object streams (PDF 1.5+) can hold dictionaries out of plain sight.
        $offset = 0;
        while (($pos = strpos($data, '/ObjStm', $offset)) !== false) {
            $offset = $pos + 7;
            $start = strpos($data, 'stream', $offset);
            if ($start === false) {
                break;
            }
            $start += 6;
            if (($data[$start] ?? '') === "\r") {
                $start++;
            }
            if (($data[$start] ?? '') === "\n") {
                $start++;
            }
            $end = strpos($data, 'endstream', $start);
            if ($end === false) {
                break;
            }
            $inflated = @gzuncompress(substr($data, $start, $end - $start), self::OBJSTM_INFLATE_CAP);
            if ($inflated === false) {
                // Some writers leave a trailing EOL inside the length; try raw deflate as well.
                $inflated = @gzinflate(substr($data, $start + 2, $end - $start - 2), self::OBJSTM_INFLATE_CAP);
            }
            if (is_string($inflated) && self::namesScript($inflated)) {
                return true;
            }
            $offset = $end;
        }
        return false;
    }

    private static function namesScript(string $s): bool
    {
        if (str_contains($s, '/JavaScript') || str_contains($s, '/Launch')) {
            return true;
        }
        // A name may spell any character as #xx: /J#61vaScript is /JavaScript.
        if (!str_contains($s, '#')) {
            return false;
        }
        if (preg_match_all('~/((?:[A-Za-z]|#[0-9A-Fa-f]{2}){4,40})~', $s, $m)) {
            foreach ($m[1] as $raw) {
                if (!str_contains($raw, '#')) {
                    continue;
                }
                $name = preg_replace_callback('/#([0-9A-Fa-f]{2})/', static fn ($x) => chr(hexdec($x[1])), $raw);
                if ($name === 'JavaScript' || $name === 'Launch') {
                    return true;
                }
            }
        }
        return false;
    }

    // -----------------------------------------------------------------------
    // Storage
    // -----------------------------------------------------------------------

    /**
     * Store a sniffed file. Documents are copied byte-for-byte; graphics are
     * decoded and re-encoded by GD (PNG keeps alpha, JPEG is turned upright).
     *
     * @return array{Status:int, Error:string, FileKey?:string, Ext?:string, Mime?:string, Bytes?:int, Width?:int, Height?:int}
     */
    public function store(string $tmpPath, string $kind): array
    {
        if (!isset(self::KINDS[$kind])) {
            return self::fail(self::E_TYPE);
        }
        [$ext, $mime, $family] = self::KINDS[$kind];
        if (!is_file($tmpPath) || !is_readable($tmpPath)) {
            return self::fail(self::E_READ);
        }
        // The caller sniffed already; prove the kind again rather than trust it.
        $check = $this->sniff($tmpPath, 'upload.' . $ext);
        if ($check['Status'] !== 0) {
            return $check;
        }
        if ($check['Kind'] !== $kind) {
            return self::fail(self::E_TYPE);
        }

        $width = 0;
        $height = 0;
        if ($family === 'document') {
            $blob = @file_get_contents($tmpPath);
            if ($blob === false) {
                return self::fail(self::E_READ);
            }
            $limit = self::MAX_BYTES;
        } else {
            $previous = self::ensureMemory();
            try {
                $enc = $this->reencode($tmpPath, $kind);
            } finally {
                if ($previous !== null) {
                    @ini_set('memory_limit', $previous);
                }
            }
            if ($enc === null) {
                return self::fail(self::E_READ);
            }
            [$blob, $width, $height] = $enc;
            $limit = self::MAX_IMAGE_BYTES;
        }
        if (strlen($blob) > $limit) {
            return self::fail(self::sizeError($kind));
        }

        $key = bin2hex(random_bytes(16));
        $dir = self::root() . date('Ym') . '/';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            error_log(__METHOD__ . ': could not write to ' . $dir);
            return self::fail(self::E_SAVE);
        }
        $path = $dir . $key . '.' . $ext;
        if (@file_put_contents($path, $blob) !== strlen($blob)) {
            @unlink($path);
            error_log(__METHOD__ . ': could not write to ' . $path);
            return self::fail(self::E_SAVE);
        }
        @chmod($path, 0664);

        return [
            'Status' => 0,
            'Error' => '',
            'FileKey' => $key,
            'Ext' => $ext,
            'Mime' => $mime,
            'Bytes' => strlen($blob),
            'Width' => $width,
            'Height' => $height,
        ];
    }

    /** Absolute path of a stored file, or null when the key, extension or file is not there. */
    public function path(string $fileKey, string $ext): ?string
    {
        if (!self::validKey($fileKey) || !in_array($ext, self::exts(), true)) {
            return null;
        }
        $hits = glob(self::root() . '[0-9][0-9][0-9][0-9][0-9][0-9]/' . $fileKey . '.' . $ext) ?: [];
        return $hits === [] ? null : $hits[0];
    }

    /**
     * Unlink every stored file of a key. Returns the paths it could not
     * remove (each is error_logged), [] when everything went.
     *
     * @return list<string>
     */
    public function delete(string $fileKey): array
    {
        if (!self::validKey($fileKey)) {
            return [];
        }
        $failed = [];
        $pattern = self::root() . '[0-9][0-9][0-9][0-9][0-9][0-9]/' . $fileKey . '.{' . implode(',', self::exts()) . '}';
        foreach (glob($pattern, GLOB_BRACE) ?: [] as $f) {
            if (!@unlink($f) && file_exists($f)) {
                $failed[] = $f;
                error_log('ImpPressMedia::delete: could not remove ' . $f);
            }
        }
        return $failed;
    }

    /**
     * Every stored press file, for the orphan sweep.
     *
     * @return array<string, array{path:string, mtime:int, bytes:int}> keyed by file key
     */
    public function storedFiles(): array
    {
        $out = [];
        $re = '/^([0-9a-f]{32})\.(' . implode('|', self::exts()) . ')$/';
        foreach (glob(self::root() . '[0-9][0-9][0-9][0-9][0-9][0-9]/*') ?: [] as $f) {
            if (!is_file($f) || preg_match($re, basename($f), $m) !== 1) {
                continue;
            }
            $out[$m[1]] = ['path' => $f, 'mtime' => (int) filemtime($f), 'bytes' => (int) filesize($f)];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Zip directory reader
    // -----------------------------------------------------------------------

    /**
     * The central directory of a zip, or null when it is not a readable,
     * non-zip64 zip.
     *
     * @return list<array{name:string, method:int, csize:int, usize:int, offset:int, encrypted:bool}>|null
     */
    public static function zipEntries(string $path): ?array
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $size = filesize($path);
        if ($size === false || $size < 22) {
            return null;
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        try {
            // End of central directory: last 22 bytes plus a comment of up to 65 535.
            $tailLen = (int) min($size, 22 + 65535);
            fseek($fh, $size - $tailLen);
            $tail = (string) fread($fh, $tailLen);
            $at = strrpos($tail, "PK\x05\x06");
            if ($at === false || strlen($tail) - $at < 22) {
                return null;
            }
            $eocd = unpack('vdisk/vcdDisk/vdiskEntries/ventries/VcdSize/VcdOffset/vcommentLen', substr($tail, $at + 4, 18));
            if ($eocd === false || $at + 22 + $eocd['commentLen'] > strlen($tail)) {
                return null;
            }
            if ($eocd['entries'] === 0xFFFF || $eocd['diskEntries'] === 0xFFFF
                || $eocd['cdSize'] === 0xFFFFFFFF || $eocd['cdOffset'] === 0xFFFFFFFF) {
                return null; // zip64
            }
            if ($at >= 20 && substr($tail, $at - 20, 4) === "PK\x06\x07") {
                return null; // zip64 locator
            }
            if ($eocd['disk'] !== 0 || $eocd['cdDisk'] !== 0 || $eocd['diskEntries'] !== $eocd['entries']) {
                return null; // multi-volume
            }
            $eocdPos = $size - $tailLen + $at;
            if ($eocd['cdOffset'] + $eocd['cdSize'] > $eocdPos) {
                return null;
            }
            if ($eocd['cdSize'] === 0) {
                return $eocd['entries'] === 0 ? [] : null;
            }
            fseek($fh, $eocd['cdOffset']);
            $cd = (string) fread($fh, $eocd['cdSize']);
            if (strlen($cd) !== $eocd['cdSize']) {
                return null;
            }
        } finally {
            fclose($fh);
        }

        $entries = [];
        $p = 0;
        $len = strlen($cd);
        for ($i = 0; $i < $eocd['entries']; $i++) {
            if ($p + 46 > $len || substr($cd, $p, 4) !== "PK\x01\x02") {
                return null;
            }
            $h = unpack('vflags/vmethod/Vtime/Vcrc/Vcsize/Vusize/vnameLen/vextraLen/vcommentLen/vdisk/vintAttr/VextAttr/Voffset', substr($cd, $p + 8, 38));
            if ($h === false) {
                return null;
            }
            $next = $p + 46 + $h['nameLen'] + $h['extraLen'] + $h['commentLen'];
            if ($next > $len) {
                return null;
            }
            if ($h['csize'] === 0xFFFFFFFF || $h['usize'] === 0xFFFFFFFF || $h['offset'] === 0xFFFFFFFF) {
                return null; // zip64 entry
            }
            if ($h['offset'] + 30 > $eocd['cdOffset']) {
                return null;
            }
            $entries[] = [
                'name' => substr($cd, $p + 46, $h['nameLen']),
                'method' => $h['method'],
                'csize' => $h['csize'],
                'usize' => $h['usize'],
                'offset' => $h['offset'],
                'encrypted' => ($h['flags'] & 1) === 1,
            ];
            $p = $next;
        }
        return $entries;
    }

    /** The raw bytes of a stored (method 0) zip entry, or null. */
    private static function zipStoredBytes(string $path, array $entry): ?string
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        try {
            fseek($fh, $entry['offset']);
            $lh = (string) fread($fh, 30);
            if (strlen($lh) !== 30 || substr($lh, 0, 4) !== "PK\x03\x04") {
                return null;
            }
            $l = unpack('vnameLen/vextraLen', substr($lh, 26, 4));
            fseek($fh, $entry['offset'] + 30 + $l['nameLen'] + $l['extraLen']);
            $data = $entry['csize'] > 0 ? (string) fread($fh, $entry['csize']) : '';
            return strlen($data) === $entry['csize'] ? $data : null;
        } finally {
            fclose($fh);
        }
    }

    // -----------------------------------------------------------------------
    // IPTC
    // -----------------------------------------------------------------------

    /**
     * A binary IPTC-IIM block for iptcembed(): ['2#080' => 'text', ...].
     * Record 1 dataset 90 (coded character set = UTF-8) always leads, so
     * readers decode non-ASCII credits correctly. Keys that are not
     * '{1|2}#{ddd}' are dropped; control characters are removed; values are
     * never truncated below the 32 767-byte field limit (a credit is shown whole).
     */
    public static function iptcBlock(array $fields): string
    {
        $records = [1 => [[90, "\x1B%G"]], 2 => []];
        foreach ($fields as $key => $value) {
            if (!is_string($key) || preg_match('/^([12])#(\d{3})$/', $key, $m) !== 1) {
                continue;
            }
            $record = (int) $m[1];
            $dataset = (int) $m[2];
            if ($dataset > 255 || ($record === 1 && $dataset === 90)) {
                continue;
            }
            $text = self::cleanText((string) $value);
            if ($text === '') {
                continue;
            }
            $records[$record][] = [$dataset, substr($text, 0, 32767)];
        }
        $out = '';
        foreach ($records as $record => $sets) {
            foreach ($sets as [$dataset, $text]) {
                $out .= chr(0x1C) . chr($record) . chr($dataset) . pack('n', strlen($text)) . $text;
            }
        }
        return $out;
    }

    /** A JPEG's bytes with the IPTC block embedded; the source file is not changed. */
    public function jpegWithIptc(string $jpegPath, array $fields): ?string
    {
        if (!is_file($jpegPath) || !is_readable($jpegPath)) {
            return null;
        }
        $info = @getimagesize($jpegPath);
        if (!is_array($info) || $info[2] !== IMAGETYPE_JPEG) {
            return null;
        }
        $bytes = @iptcembed(self::iptcBlock($fields), $jpegPath, 0);
        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    /**
     * A WebP or JPEG rendition decoded, flattened onto white, re-encoded as a
     * JPEG at quality 88 (no metadata) and given the IPTC block; bytes.
     */
    public function webJpegWithIptc(string $renditionPath, array $fields): ?string
    {
        if (!is_file($renditionPath) || !is_readable($renditionPath)) {
            return null;
        }
        $info = @getimagesize($renditionPath);
        if (!is_array($info) || !in_array($info[2], [IMAGETYPE_WEBP, IMAGETYPE_JPEG], true)) {
            return null;
        }
        $data = @file_get_contents($renditionPath);
        $gd = $data === false ? false : @imagecreatefromstring($data);
        unset($data);
        if (!$gd instanceof \GdImage) {
            return null;
        }
        $w = imagesx($gd);
        $h = imagesy($gd);
        $flat = imagecreatetruecolor($w, $h);
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagealphablending($flat, true);
        imagecopy($flat, $gd, 0, 0, 0, 0, $w, $h);
        imagedestroy($gd);

        $tmp = tempnam(sys_get_temp_dir(), 'imppj');
        if ($tmp === false) {
            imagedestroy($flat);
            return null;
        }
        try {
            if (!imagejpeg($flat, $tmp, self::WEB_JPEG_QUALITY)) {
                return null;
            }
            $bytes = @iptcembed(self::iptcBlock($fields), $tmp, 0);
            return is_string($bytes) && $bytes !== '' ? $bytes : null;
        } finally {
            imagedestroy($flat);
            @unlink($tmp);
        }
    }

    // -----------------------------------------------------------------------
    // Serving
    // -----------------------------------------------------------------------

    /**
     * Header lines for a stored file of $kind; the controller emits them
     * verbatim. PDFs open inline in a sandbox; everything else downloads.
     *
     * @return list<string>
     */
    public static function headersFor(string $kind, string $downloadName, int $bytes): array
    {
        $mime = self::KINDS[$kind][1] ?? 'application/octet-stream';
        $inline = $kind === 'pdf' && self::PDF_INLINE;

        $clean = preg_match('//u', $downloadName) === 1 ? $downloadName : mb_convert_encoding($downloadName, 'UTF-8', 'UTF-8');
        // CR/LF become "_" so a header can never be split; other controls go.
        $clean = (string) preg_replace('/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/', '', (string) preg_replace('/[\r\n]/', '_', $clean));
        $name = $clean === '' ? 'download' : $clean;
        // The quoted form is printable ASCII: quotes, backslashes and non-ASCII characters each become "_".
        $ascii = (string) preg_replace('/[^\x20-\x7E]|["\\\\]/u', '_', $name);
        $disposition = ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"';
        if (preg_match('/[^\x00-\x7F]/', $name) === 1) {
            $disposition .= "; filename*=UTF-8''" . rawurlencode($name);
        }

        $lines = [
            'Content-Type: ' . $mime,
            'Content-Length: ' . max(0, $bytes),
            'X-Content-Type-Options: nosniff',
            'Cache-Control: private, no-cache',
            'Content-Disposition: ' . $disposition,
        ];
        if ($inline) {
            $lines[] = "Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'self'";
        }
        return $lines;
    }

    /** The size refusal for a kind: PDF wording, 5 MB for graphics, else the 8 MB document wording. */
    public static function sizeError(string $kind = ''): string
    {
        if ($kind === 'pdf') {
            return self::E_SIZE_PDF;
        }
        if ((self::KINDS[$kind][2] ?? '') === 'graphic') {
            return self::E_SIZE_IMAGE;
        }
        return self::E_SIZE_DOC;
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /** Storage root: DIR_IMP when the config defines it (production config.php may not). */
    private static function root(): string
    {
        return (defined('DIR_IMP') ? DIR_IMP : DIR_ASSETS . 'imp/') . 'press/';
    }

    /** @return list<string> */
    private static function exts(): array
    {
        return array_values(array_unique(array_column(self::KINDS, 0)));
    }

    private static function validKey(string $fileKey): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $fileKey) === 1;
    }

    /** The kind a client file name suggests, used only to word a size refusal. */
    private static function kindFromName(string $clientName): string
    {
        $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        foreach (self::KINDS as $kind => [$kExt]) {
            if ($ext === $kExt || $ext === $kind) {
                return $kind;
            }
        }
        return '';
    }

    /**
     * Decode and re-encode a graphic.
     *
     * @return array{0:string, 1:int, 2:int}|null [bytes, width, height]
     */
    private function reencode(string $path, string $kind): ?array
    {
        $data = @file_get_contents($path);
        $gd = $data === false ? false : @imagecreatefromstring($data);
        unset($data);
        if (!$gd instanceof \GdImage) {
            return null;
        }
        if (!imageistruecolor($gd)) {
            imagepalettetotruecolor($gd);
        }
        if ($kind === 'jpeg') {
            $gd = self::orient($gd, $path);
        } else {
            imagealphablending($gd, false);
            imagesavealpha($gd, true);
        }
        ob_start();
        $ok = match ($kind) {
            'jpeg' => imagejpeg($gd, null, self::JPEG_QUALITY),
            'webp' => imagewebp($gd, null, self::WEBP_QUALITY),
            default => imagepng($gd, null, self::PNG_LEVEL),
        };
        $bytes = (string) ob_get_clean();
        $w = imagesx($gd);
        $h = imagesy($gd);
        imagedestroy($gd);
        return ($ok && $bytes !== '') ? [$bytes, $w, $h] : null;
    }

    /** Apply the EXIF Orientation tag (1-8) so the pixels are stored upright, since the tag itself is dropped. */
    private static function orient(\GdImage $gd, string $path): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $gd;
        }
        $exif = @exif_read_data($path);
        $o = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        // imagerotate() turns counter-clockwise.
        [$angle, $mirror] = match ($o) {
            2 => [0, true],
            3 => [180, false],
            4 => [180, true],
            5 => [270, true],
            6 => [270, false],
            7 => [90, true],
            8 => [90, false],
            default => [0, false],
        };
        if ($angle !== 0) {
            $rotated = imagerotate($gd, $angle, 0);
            if ($rotated instanceof \GdImage) {
                imagedestroy($gd);
                $gd = $rotated;
            }
        }
        if ($mirror) {
            imageflip($gd, IMG_FLIP_HORIZONTAL);
        }
        return $gd;
    }

    /** A 30-megapixel decode needs ~120 MB; raise low limits. Returns the previous limit when raised. */
    private static function ensureMemory(): ?string
    {
        $limit = ini_get('memory_limit');
        if ($limit === false || $limit === '' || $limit === '-1') {
            return null;
        }
        $n = (int) $limit;
        $bytes = match (strtolower(substr(trim($limit), -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
        if ($bytes < 536870912 && @ini_set('memory_limit', '512M') !== false) {
            return $limit;
        }
        return null;
    }

    /** Control characters out, valid UTF-8 in. */
    private static function cleanText(string $s): string
    {
        if (preg_match('//u', $s) !== 1) {
            $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        }
        return trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $s));
    }

    private static function ok(string $kind, int $bytes): array
    {
        [$ext, $mime, $family] = self::KINDS[$kind];
        return ['Status' => 0, 'Error' => '', 'Kind' => $kind, 'Ext' => $ext, 'Mime' => $mime, 'Family' => $family, 'Bytes' => $bytes];
    }

    private static function fail(string $e): array
    {
        return ['Status' => 1, 'Error' => $e];
    }
}
