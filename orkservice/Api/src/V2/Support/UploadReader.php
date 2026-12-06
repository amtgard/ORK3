<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Multipart;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;

/**
 * The one reader of an upload (W-00.1, P3-02, P3-03). Every upload handler calls it; none reads `$_FILES`,
 * `$request->files`, `$request->form` or a multipart `rawBody` itself.
 *
 * It reads exactly one file part named `file` and, optionally, the scalar fields the route declares:
 * - POST: from PHP's `$_FILES`/`$_POST` (`Request::$files`, `Request::$form`);
 * - PUT/PATCH (PHP 8.1 parses neither): from `Request::$rawBody` through the strict, bounded `Multipart` parser.
 * At most `Multipart::MAX_PARTS` parts; an undeclared part is 422 `unknown_property`.
 *
 * POST and PUT/PATCH differ where PHP has already parsed a POST before we see it:
 * - duplicate names: PUT/PATCH refuses a repeated part name (400). On POST PHP keeps only the last `$_POST` value
 *   of a repeated name, so a duplicate field cannot be detected; a repeated `file` becomes PHP's last file;
 * - `file` sent as a plain field: PUT/PATCH answers 422 `invalid` on `body.file` (the part has no `filename` or
 *   `filename*`). On POST PHP puts it in `$_POST`, where it is an undeclared field (422 `unknown_property` on
 *   `body.file`), and the missing upload adds 422 `required`;
 * - a declared field sent as a file: 422 `invalid` on PUT/PATCH; on POST it lands in `$_FILES` under its own
 *   name, so it is 422 `unknown_property`;
 * - a field part's `Content-Type`: PUT/PATCH requires `text/plain` when one is sent (422 `invalid`); PHP drops
 *   part types for `$_POST`, so on POST any field type is read as text. Either way the value must be UTF-8 text
 *   without control characters, at most FIELD_MAX_BYTES.
 *
 * Nothing the client says about the file is trusted: the filename is ignored, the part `Content-Type` is ignored,
 * PHP's `size` is ignored (the bytes are measured). The type is sniffed with `finfo` on the bytes and must be in
 * the kind's TYPES list (SVG never is): JPEG, PNG, GIF or WebP; the survey image JPEG or PNG only (the domain's
 * own list); the waiver also a PDF whose bytes start `%PDF-` and end with `%%EOF` in the last KiB.
 * Images are decoded with GD and re-encoded (PNG stays PNG, as does a GIF or WebP with transparency; everything
 * else becomes JPEG), which strips EXIF/GPS and every trailing or embedded payload (polyglots). A JPEG's EXIF
 * orientation is applied before the EXIF is dropped. Declared dimensions are checked against the kind's MAX_PIXELS
 * and MAX_SIDE before decoding, so a small file cannot expand into gigabytes of pixels. GD (the system libgd in the
 * images) allocates its pixel buffers with malloc, outside PHP's memory accounting, so `memory_limit` does not bound
 * a decode: every decode and re-encode holds a slot of the site-wide `upload` semaphore (Limits::UPLOAD_CONCURRENCY,
 * 503 `busy` when none is free; H-13 F-6), which bounds that memory across workers.
 *
 * Caps (CAPS, decoded bytes; the domain limits are in base64 characters) apply to the input and to the
 * re-encoded output: an output over the cap is 413 "too large after re-encoding" and never reaches the domain.
 * A route's `x-ork-max-body` is `UploadReader::MAX_BODY[UploadReader::<KIND>]` (a constant expression, usable in
 * the attribute): the cap plus 16 KiB of multipart overhead.
 *
 * No temporary files: the parser works on the in-memory body, GD reads from and writes to strings. A POST upload's
 * temp file belongs to PHP, which deletes it at the end of the request; validate-only mode hands its path to the
 * domain (survey images, P3-41) and never moves or copies it.
 */
final class UploadReader
{
    public const HERALDRY = 'heraldry';
    public const WAIVER = 'waiver';
    public const PLAYER_IMAGE = 'player_image';
    public const BANNER = 'banner';
    public const SURVEY_IMAGE = 'survey_image';

    /** Decoded byte caps per upload kind (P3-03). */
    public const CAPS = [
        self::HERALDRY => 348000,
        self::WAIVER => 348000,
        self::PLAYER_IMAGE => 1000000,
        self::BANNER => 1048576,
        self::SURVEY_IMAGE => 2000000,
    ];

    /** Multipart overhead allowed on top of the file cap in `x-ork-max-body`. */
    public const MULTIPART_OVERHEAD = 16384;

    /** `x-ork-max-body` per kind: the cap plus MULTIPART_OVERHEAD. */
    public const MAX_BODY = [
        self::HERALDRY => self::CAPS[self::HERALDRY] + self::MULTIPART_OVERHEAD,
        self::WAIVER => self::CAPS[self::WAIVER] + self::MULTIPART_OVERHEAD,
        self::PLAYER_IMAGE => self::CAPS[self::PLAYER_IMAGE] + self::MULTIPART_OVERHEAD,
        self::BANNER => self::CAPS[self::BANNER] + self::MULTIPART_OVERHEAD,
        self::SURVEY_IMAGE => self::CAPS[self::SURVEY_IMAGE] + self::MULTIPART_OVERHEAD,
    ];

    private const IMAGES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** Sniffed types each kind accepts. The survey image matches `Survey::imageAdd`'s own JPEG/PNG list. */
    public const TYPES = [
        self::HERALDRY => self::IMAGES,
        self::WAIVER => ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'],
        self::PLAYER_IMAGE => self::IMAGES,
        self::BANNER => self::IMAGES,
        self::SURVEY_IMAGE => ['image/jpeg', 'image/png'],
    ];

    /**
     * Most decoded pixels per kind. Heraldry and waiver outputs must fit 348,000 bytes, so anything past about
     * 8 MP cannot succeed and only costs GD memory; photos (player image, banner, survey image) keep 20 MP.
     */
    public const MAX_PIXELS = [
        self::HERALDRY => 8000000,
        self::WAIVER => 8000000,
        self::PLAYER_IMAGE => 20000000,
        self::BANNER => 20000000,
        self::SURVEY_IMAGE => 20000000,
    ];
    /** Longest declared field value, in bytes. */
    public const FIELD_MAX_BYTES = 1024;
    /** Decoded-image bounds, checked from the header before GD allocates anything. */
    public const MAX_SIDE = 12000;
    public const JPEG_QUALITY = 90;

    /** Bytes GD needs per pixel, generously: a truecolor buffer plus the flattening canvas. */
    private const BYTES_PER_PIXEL = 10;

    /** @throws \InvalidArgumentException for an unknown kind */
    public static function cap(string $kind): int
    {
        if (!isset(self::CAPS[$kind])) {
            throw new \InvalidArgumentException('Unknown upload kind: ' . $kind);
        }
        return self::CAPS[$kind];
    }

    /** The `x-ork-max-body` for an upload route of this kind. */
    public static function maxBody(string $kind): int
    {
        self::cap($kind);
        return self::MAX_BODY[$kind];
    }

    /** True when the request body is multipart/form-data (for routes that also accept JSON, such as the waiver). */
    public static function isMultipart(Request $request): bool
    {
        return Multipart::isFormData($request->header('content-type') ?? '');
    }

    /**
     * Reads, checks and re-encodes the upload.
     *
     * @param string   $kind   one of the kind constants (sets the cap; WAIVER also admits a PDF)
     * @param string[] $fields declared scalar field names (never `file`); absent fields are omitted from `fields`
     * @return array{bytes: string, mime: string, base64: string, fields: array<string, string>}
     *         `mime` is image/jpeg, image/png or (waiver only) application/pdf; `bytes` are the re-encoded image
     *         (a PDF unchanged); `base64` is `base64_encode(bytes)`, ready for the domain
     * @throws Problem 400 malformed multipart, 413 over the cap (input, output or dimensions), 415 not multipart or
     *                 not an accepted type, 422 missing/empty file, bad or undeclared fields
     */
    public static function read(Request $request, string $kind, array $fields = []): array
    {
        $cap = self::cap($kind);
        self::checkDeclared($fields);
        if ($request->rawBody !== '') {
            [$bytes, $values] = self::fromRaw($request, $cap, $fields);
        } else {
            [$path, $values] = self::fromPhp($request, $fields);
            $bytes = self::readUpload($path, $cap);
        }
        $mime = self::sniff($bytes, $kind);
        if ($mime === 'application/pdf') {
            return ['bytes' => $bytes, 'mime' => $mime, 'base64' => base64_encode($bytes), 'fields' => $values];
        }
        [$out, $outMime] = self::slot(static fn (): array => self::reencode($bytes, $mime, $kind));
        unset($bytes);
        if (strlen($out) > $cap) {
            throw new Problem(413, ErrorCodes::PAYLOAD_TOO_LARGE, 'Payload too large', 'too large after re-encoding');
        }
        return ['bytes' => $out, 'mime' => $outMime, 'base64' => base64_encode($out), 'fields' => $values];
    }

    /**
     * Validate-only mode (survey images, P3-41): the same part, field, cap, type and decode checks as `read`, but
     * the domain re-encodes, so this returns PHP's upload path instead of bytes. POST only: the domain requires
     * `is_uploaded_file()`, which a PUT body can never satisfy.
     *
     * @param string[] $fields
     * @return array{path: string, mime: string, size: int, fields: array<string, string>}
     * @throws Problem as `read`
     * @throws \LogicException when the request is not a PHP-parsed (POST) upload
     */
    public static function validateOnly(Request $request, string $kind, array $fields = []): array
    {
        $cap = self::cap($kind);
        self::checkDeclared($fields);
        if ($request->rawBody !== '') {
            if (!self::isMultipart($request)) {
                self::notMultipart();
            }
            throw new \LogicException('UploadReader::validateOnly needs a POST upload; a PUT/PATCH body has no upload path.');
        }
        [$path, $values] = self::fromPhp($request, $fields);
        $bytes = self::readUpload($path, $cap);
        $mime = self::sniff($bytes, $kind);
        if ($mime !== 'application/pdf') {
            self::slot(static function () use ($bytes, $mime, $kind): void {
                self::decode($bytes, $mime, $kind);
            });
        }
        return ['path' => $path, 'mime' => $mime, 'size' => strlen($bytes), 'fields' => $values];
    }

    // -- collecting the parts ----------------------------------------------------------------------------

    /**
     * @param string[] $declared
     * @return array{0: string, 1: array<string, string>}
     */
    private static function fromRaw(Request $request, int $cap, array $declared): array
    {
        if (!self::isMultipart($request)) {
            self::notMultipart();
        }
        $errors = [];
        $file = null;
        $values = [];
        foreach (Multipart::parse((string) $request->header('content-type'), $request->rawBody) as $part) {
            $name = $part['name'];
            if ($name === 'file') {
                if (!$part['is_file']) {
                    $errors[] = self::error('body.file', 'invalid', 'The `file` part must be a file part (with a filename parameter).');
                    continue;
                }
                if (strlen($part['body']) > $cap) {
                    self::tooLarge($cap);
                }
                $file = $part['body'];
            } elseif (!in_array($name, $declared, true)) {
                $errors[] = self::error('body.' . $name, 'unknown_property', 'Unknown property.');
            } elseif ($part['is_file']) {
                $errors[] = self::error('body.' . $name, 'invalid', 'This field must be a plain form field, not a file.');
            } elseif ($part['type'] !== null && $part['type'] !== 'text/plain') {
                $errors[] = self::error('body.' . $name, 'invalid', 'This field must be text/plain.');
            } else {
                $err = self::fieldError($name, $part['body']);
                if ($err !== null) {
                    $errors[] = $err;
                } else {
                    $values[$name] = $part['body'];
                }
            }
        }
        if ($file === null) {
            if (!self::hasFileError($errors)) {
                $errors[] = self::required();
            }
        } elseif ($file === '') {
            $errors[] = self::error('body.file', 'invalid', 'The file is empty.');
        }
        if ($errors !== []) {
            self::invalid($errors);
        }
        return [(string) $file, $values];
    }

    /**
     * @param string[] $declared
     * @return array{0: string, 1: array<string, string>} the upload's temp path (owned by PHP) and the fields
     */
    private static function fromPhp(Request $request, array $declared): array
    {
        if (!self::isMultipart($request)) {
            self::notMultipart();
        }
        $files = $request->files;
        $form = $request->form;
        if (count($files) + count($form) > Multipart::MAX_PARTS) {
            throw new Problem(400, ErrorCodes::BAD_REQUEST, 'Bad request', 'The multipart body has more than ' . Multipart::MAX_PARTS . ' parts.');
        }
        $errors = [];
        foreach ($files as $name => $_) {
            if ($name !== 'file') {
                $errors[] = self::error(self::fieldName($name), 'unknown_property', 'Unknown property.');
            }
        }
        $values = [];
        foreach ($form as $name => $value) {
            if (!in_array($name, $declared, true)) {
                $errors[] = self::error(self::fieldName($name), 'unknown_property', 'Unknown property.');
            } elseif (!is_string($value)) {
                $errors[] = self::error('body.' . $name, 'invalid', 'This field must be a single text value.');
            } else {
                $err = self::fieldError((string) $name, $value);
                if ($err !== null) {
                    $errors[] = $err;
                } else {
                    $values[(string) $name] = $value;
                }
            }
        }

        $path = null;
        $entry = $files['file'] ?? null;
        if ($entry === null) {
            $errors[] = self::required();
        } elseif (!is_array($entry) || !array_key_exists('tmp_name', $entry) || is_array($entry['tmp_name']) || is_array($entry['error'] ?? null)) {
            $errors[] = self::error('body.file', 'invalid', 'Send exactly one file, in a part named `file`.');
        } else {
            $error = (int) ($entry['error'] ?? UPLOAD_ERR_NO_FILE);
            switch ($error) {
                case UPLOAD_ERR_OK:
                    $path = self::uploadedPath($entry['tmp_name']);
                    break;
                case UPLOAD_ERR_INI_SIZE:
                case UPLOAD_ERR_FORM_SIZE:
                    throw new Problem(413, ErrorCodes::PAYLOAD_TOO_LARGE, 'Payload too large', 'The file exceeds the upload size limit.');
                case UPLOAD_ERR_NO_FILE:
                    $errors[] = self::required();
                    break;
                case UPLOAD_ERR_PARTIAL:
                    throw new Problem(400, ErrorCodes::BAD_REQUEST, 'Bad request', 'The file was only partly uploaded.');
                default:
                    // NO_TMP_DIR, CANT_WRITE, EXTENSION: a server fault, never the client's
                    throw new \RuntimeException('PHP upload error ' . $error);
            }
        }
        if ($errors !== []) {
            self::invalid($errors);
        }
        return [(string) $path, $values];
    }

    /** The temp path PHP gave the upload, checked: a local regular file, and (outside the CLI) a real upload. */
    private static function uploadedPath(mixed $tmp): string
    {
        if (!is_string($tmp) || $tmp === '' || str_contains($tmp, '://') || str_contains($tmp, "\0")) {
            throw new \RuntimeException('PHP gave an invalid upload path');
        }
        if (PHP_SAPI !== 'cli' && !is_uploaded_file($tmp)) {
            throw new \RuntimeException('Not an uploaded file');
        }
        if (!is_file($tmp)) {
            throw new \RuntimeException('The uploaded file is missing');
        }
        return $tmp;
    }

    /**
     * Reads PHP's temp file for an upload, measured on disk (PHP's `size` is the client's word) and refused over
     * the cap before it is read. The path is PHP's own (`uploadedPath`), never a caller-supplied target.
     */
    private static function readUpload(string $path, int $cap): string
    {
        clearstatcache(true, $path);
        $size = filesize($path);
        if ($size === false) {
            throw new \RuntimeException('The uploaded file is unreadable');
        }
        if ($size > $cap) {
            self::tooLarge($cap);
        }
        if ($size === 0) {
            self::invalid([self::error('body.file', 'invalid', 'The file is empty.')]);
        }
        $bytes = (new \SplFileObject($path, 'rb'))->fread($cap + 1);
        if (!is_string($bytes)) {
            throw new \RuntimeException('The uploaded file is unreadable');
        }
        if (strlen($bytes) > $cap) {
            self::tooLarge($cap);
        }
        return $bytes;
    }

    // -- type and image work -----------------------------------------------------------------------------

    /** The sniffed type, or 415. */
    private static function sniff(string $bytes, string $kind): string
    {
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $accepted = self::TYPES[$kind];
        if ($mime === 'application/pdf') {
            // a whole PDF: the header at the start and the end-of-file marker in the last KiB
            $ok = in_array($mime, $accepted, true) && strncmp($bytes, '%PDF-', 5) === 0
                && str_contains(substr($bytes, -1024), '%%EOF');
        } else {
            $ok = in_array($mime, $accepted, true);
        }
        if (!$ok) {
            $names = ['image/jpeg' => 'JPEG', 'image/png' => 'PNG', 'image/gif' => 'GIF', 'image/webp' => 'WebP', 'application/pdf' => 'PDF'];
            $list = array_map(static fn (string $t): string => $names[$t], $accepted);
            $last = array_pop($list);
            throw new Problem(415, ErrorCodes::UNSUPPORTED_MEDIA_TYPE, 'Unsupported media type', 'The file must be '
                . ($list === [] ? '' : implode(', ', $list) . ' or ') . $last . '.');
        }
        return $mime;
    }

    /** Nesting depth of slot(): an inner call runs inside the slot its caller already holds. */
    private static int $slotDepth = 0;

    /**
     * Runs $work holding one `upload` semaphore slot (503 busy when none is free; unguarded with no kernel wired). Upload
     * routes wrap the read AND the domain call that decodes the image again (SetImage, SetHeraldry, SetBanner, the survey
     * image re-encode), so the slot bounds every GD buffer of the request; read() and validateOnly() inside it take no
     * second slot.
     */
    public static function withSlot(callable $work): mixed
    {
        return self::slot($work);
    }

    private static function slot(callable $work): mixed
    {
        $semaphore = \Ork\Api\Kernel\Context::sharedSemaphore();
        if ($semaphore === null || self::$slotDepth > 0) {
            return $work();
        }
        return $semaphore->guard('upload', \Ork\Api\RateLimit\Limits::UPLOAD_CONCURRENCY, static function () use ($work): mixed {
            self::$slotDepth++;
            try {
                return $work();
            } finally {
                self::$slotDepth--;
            }
        });
    }

    /** Decodes after checking the declared dimensions; 415 when GD cannot, 413 when it is too big to try. */
    private static function decode(string $bytes, string $mime, string $kind): \GdImage
    {
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || ($info['mime'] ?? '') !== $mime || (int) $info[0] < 1 || (int) $info[1] < 1) {
            self::undecodable();
        }
        $w = (int) $info[0];
        $h = (int) $info[1];
        $maxPixels = self::MAX_PIXELS[$kind];
        if ($w > self::MAX_SIDE || $h > self::MAX_SIDE || $w * $h > $maxPixels) {
            throw new Problem(413, ErrorCodes::PAYLOAD_TOO_LARGE, 'Payload too large', 'The image is larger than '
                . self::MAX_SIDE . ' pixels on a side or ' . $maxPixels . ' pixels in all.');
        }
        $limit = self::memoryLimit();
        if ($limit > 0 && memory_get_usage() + $w * $h * self::BYTES_PER_PIXEL > $limit) {
            throw new Problem(413, ErrorCodes::PAYLOAD_TOO_LARGE, 'Payload too large', 'The image has too many pixels to process.');
        }
        $im = @imagecreatefromstring($bytes);
        if (!$im instanceof \GdImage) {
            self::undecodable();
        }
        return $im;
    }

    /** @return array{0: string, 1: string} re-encoded bytes and their type (image/png or image/jpeg) */
    private static function reencode(string $bytes, string $mime, string $kind): array
    {
        $im = self::decode($bytes, $mime, $kind);
        if ($mime === 'image/jpeg') {
            $im = self::orient($im, $bytes);
        }
        $png = $mime === 'image/png'
            || ($mime === 'image/gif' && imagecolortransparent($im) >= 0)
            || ($mime === 'image/webp' && self::webpHasAlpha($bytes));
        if ($png) {
            if (imageistruecolor($im)) {
                imagealphablending($im, false);
                imagesavealpha($im, true);
            }
            return [self::emit(static fn (): bool => imagepng($im, null, 9)), 'image/png'];
        }
        if ($mime !== 'image/jpeg' || !imageistruecolor($im)) {
            // flatten any transparency onto white rather than GD's black
            $w = imagesx($im);
            $h = imagesy($im);
            $canvas = imagecreatetruecolor($w, $h);
            imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
            imagealphablending($canvas, true);
            imagecopy($canvas, $im, 0, 0, 0, 0, $w, $h);
            $im = $canvas;
        }
        return [self::emit(static fn (): bool => imagejpeg($im, null, self::JPEG_QUALITY)), 'image/jpeg'];
    }

    /** Runs a GD writer into an output buffer (no temp file); the buffer is always closed. */
    private static function emit(callable $write): string
    {
        $level = ob_get_level();
        ob_start();
        try {
            $ok = $write();
            $out = (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        if ($ok !== true || $out === '') {
            throw new \RuntimeException('Image re-encoding failed');
        }
        return $out;
    }

    /** Applies a JPEG's EXIF orientation (the EXIF itself is dropped by the re-encode). */
    private static function orient(\GdImage $im, string $bytes): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $im;
        }
        $fh = fopen('php://memory', 'r+b');
        if ($fh === false) {
            return $im;
        }
        try {
            fwrite($fh, $bytes);
            rewind($fh);
            $exif = @exif_read_data($fh);
        } finally {
            fclose($fh);
        }
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        $flip = [2 => IMG_FLIP_HORIZONTAL, 4 => IMG_FLIP_VERTICAL, 5 => IMG_FLIP_VERTICAL, 7 => IMG_FLIP_HORIZONTAL][$orientation] ?? null;
        $angle = [3 => 180, 5 => -90, 6 => -90, 7 => -90, 8 => 90][$orientation] ?? 0;
        if ($flip !== null) {
            imageflip($im, $flip);
        }
        if ($angle !== 0) {
            $rotated = imagerotate($im, $angle, 0);
            if ($rotated instanceof \GdImage) {
                $im = $rotated;
            }
        }
        return $im;
    }

    /** Whether a WebP can carry transparency: VP8X with the alpha flag, or VP8L with alpha_is_used. */
    private static function webpHasAlpha(string $bytes): bool
    {
        if (strlen($bytes) < 30 || strncmp($bytes, 'RIFF', 4) !== 0 || substr($bytes, 8, 4) !== 'WEBP') {
            return false;
        }
        $chunk = substr($bytes, 12, 4);
        if ($chunk === 'VP8X') {
            return (ord($bytes[20]) & 0x10) !== 0;
        }
        if ($chunk === 'VP8L') {
            return (ord($bytes[24]) & 0x10) !== 0;
        }
        return false;
    }

    private static function memoryLimit(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return 0;
        }
        $n = (int) $raw;
        return match (strtolower(substr($raw, -1))) {
            'g' => $n * 1024 * 1024 * 1024,
            'm' => $n * 1024 * 1024,
            'k' => $n * 1024,
            default => $n,
        };
    }

    // -- fields and errors -------------------------------------------------------------------------------

    /** @param string[] $fields */
    private static function checkDeclared(array $fields): void
    {
        foreach ($fields as $f) {
            // a letter, then letters, digits and underscores: PHP leaves such a name unchanged in $_POST
            if (!is_string($f) || $f === 'file' || strlen($f) > 64 || preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $f) !== 1) {
                throw new \InvalidArgumentException('Invalid declared upload field');
            }
        }
    }

    /** @return array{field: string, code: string, message: string}|null */
    private static function fieldError(string $name, string $value): ?array
    {
        if (strlen($value) > self::FIELD_MAX_BYTES) {
            return self::error('body.' . $name, 'too_long', 'At most ' . self::FIELD_MAX_BYTES . ' bytes.');
        }
        // valid UTF-8 text: no NUL or other control characters except tab, LF and CR
        if (preg_match('/\A[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*\z/u', $value) !== 1) {
            return self::error('body.' . $name, 'invalid', 'This field must be UTF-8 text without control characters.');
        }
        return null;
    }

    /** A client-chosen form key, named in an error only when it is a plain identifier. */
    private static function fieldName(int|string $name): string
    {
        return preg_match(Multipart::NAME_PATTERN, (string) $name) === 1 ? 'body.' . $name : 'body';
    }

    /** @param list<array{field: string, code: string, message: string}> $errors */
    private static function hasFileError(array $errors): bool
    {
        foreach ($errors as $e) {
            if ($e['field'] === 'body.file') {
                return true;
            }
        }
        return false;
    }

    /** @return array{field: string, code: string, message: string} */
    private static function error(string $field, string $code, string $message): array
    {
        return ['field' => $field, 'code' => $code, 'message' => $message];
    }

    /** @return array{field: string, code: string, message: string} */
    private static function required(): array
    {
        return self::error('body.file', 'required', 'A file part named `file` is required.');
    }

    /** @param list<array{field: string, code: string, message: string}> $errors */
    private static function invalid(array $errors): never
    {
        throw new Problem(
            422,
            ErrorCodes::VALIDATION_FAILED,
            'Validation failed',
            count($errors) === 1 ? '1 field failed validation.' : count($errors) . ' fields failed validation.',
            $errors
        );
    }

    private static function tooLarge(int $cap): never
    {
        throw new Problem(413, ErrorCodes::PAYLOAD_TOO_LARGE, 'Payload too large', 'The file exceeds the limit of ' . $cap . ' bytes for this operation.');
    }

    private static function notMultipart(): never
    {
        throw new Problem(415, ErrorCodes::UNSUPPORTED_MEDIA_TYPE, 'Unsupported media type', 'This operation expects multipart/form-data with a part named `file`.');
    }

    private static function undecodable(): never
    {
        throw new Problem(415, ErrorCodes::UNSUPPORTED_MEDIA_TYPE, 'Unsupported media type', 'The file is not a decodable JPEG, PNG, GIF or WebP image.');
    }
}
