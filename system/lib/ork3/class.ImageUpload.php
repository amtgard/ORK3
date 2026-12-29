<?php

/**
 * The one place that turns uploaded bytes into a safe stored image: size cap,
 * magic-byte sniff (never the client's mime or file name), pixel guard, GD
 * re-encode (which drops EXIF, GPS included), a high-quality downscale and an
 * upright JPEG. No authorization and no SQL: callers decide who may upload.
 *
 * Format: a JPEG stays JPEG; an image with real transparency stays PNG (scaled
 * down further if its file would pass MAX_BYTES); an opaque PNG or GIF stays
 * lossless PNG while that is small (flat art and lettering), else JPEG.
 *
 * JPEGs are written progressive, PNGs non-interlaced.
 *
 * Options: 'edge' longest stored edge (default MAX_EDGE), 'gif' accept GIF,
 * 'trim' crop fully transparent borders (heraldry), 'small' also keep a
 * $base-s copy for lists (store() only).
 */
class ImageUpload
{
    public const MAX_BYTES      = 2097152;  // 2 MB, on the compressed upload
    // GD's memory is outside PHP's memory_limit: about 120 MB at worst for this
    // size. The browser shrinks anything larger first.
    public const MAX_PIXELS     = 16000000;
    public const MAX_EDGE       = 1600;     // longest edge of a stored image
    public const BANNER_EDGE    = 2400;     // banners are full-bleed
    public const JPEG_QUALITY   = 90;
    public const PNG_KEEP_BYTES = 1048576;  // an opaque PNG/GIF this small stays lossless
    public const SMALL_EDGE     = 320;      // longest edge of a list-sized copy
    public const SMALL_QUALITY  = 82;       // JPEG quality of the smaller copies

    public const TOO_LARGE = 'That image is too large (max 2 MB).';

    private const NO_FILE    = 'No file was uploaded.';
    private const UNREADABLE = 'That image could not be read.';

    /**
     * Check and decode an uploaded file.
     *
     * @return array{Error:string}|array{Image:GdImage,Ext:string,Bytes?:string} Ext is
     *         'jpg' or 'png'; Bytes is the PNG already encoded, for write()/replace()
     */
    public static function fromFile(string $path, array $opts = []): array
    {
        // is_uploaded_file is the real guard; the CLI escape hatch exists only so
        // callers can be exercised from tests (no uploads there).
        if ($path === '' || !is_readable($path) || (!is_uploaded_file($path) && PHP_SAPI !== 'cli')) {
            return ['Error' => self::NO_FILE];
        }
        $size = @filesize($path);
        if ($size === false || $size <= 0) {
            return ['Error' => self::NO_FILE];
        }
        if ($size > self::MAX_BYTES) {
            return ['Error' => self::TOO_LARGE];
        }

        return self::decode((string) file_get_contents($path), $opts);
    }

    /** fromFile() for a base64 payload, the form the services take. */
    public static function fromBase64(string $data, array $opts = []): array
    {
        // Refuse before decoding what cannot be within the limit.
        if (strlen($data) > 2 * self::MAX_BYTES) {
            return ['Error' => self::TOO_LARGE];
        }

        return self::decode((string) base64_decode($data), $opts);
    }

    /**
     * Store a base64 upload as $base.jpg or $base.png, replacing whichever was there.
     *
     * @return array a service status; Detail is the extension written
     */
    public static function store(string $data, string $base, array $opts = []): array
    {
        $read = self::fromBase64($data, $opts);
        if (isset($read['Error'])) {
            return InvalidParameter($read['Error']);
        }
        if (!self::replace($read['Image'], $base, $read['Ext'], $read['Bytes'] ?? null)) {
            return ProcessingError('Image could not be written to storage.');
        }
        if (!empty($opts['small'])) {
            self::storeSmall($read, $base);
        }

        return Success($read['Ext']);
    }

    /** Unlink a stored image: either extension, and its small copy. */
    public static function removeStored(string $base): void
    {
        foreach (['.jpg', '.png', '-s.jpg', '-s.png'] as $suffix) {
            if (is_file($base . $suffix)) {
                @unlink($base . $suffix);
            }
        }
    }

    /**
     * The size of a copy of a $width x $height image with its longest edge at
     * $edge, or null when the image is already that small. PURE.
     *
     * @return array{width:int,height:int}|null
     */
    public static function smallSize(int $width, int $height, int $edge): ?array
    {
        $longest = max($width, $height);
        if ($width <= 0 || $height <= 0 || $longest <= $edge) {
            return null;
        }
        $scale = $edge / $longest;

        return [
            'width'  => max(1, (int) round($width * $scale)),
            'height' => max(1, (int) round($height * $scale)),
        ];
    }

    /** $bytes, when given, is $img already encoded and is written as is. */
    public static function write($img, string $path, string $ext, int $jpegQuality = self::JPEG_QUALITY, ?string $bytes = null): bool
    {
        if ($bytes !== null) {
            $written = @file_put_contents($path, $bytes) === strlen($bytes);
        } else {
            // Progressive JPEG; a PNG is never left interlaced like its source.
            imageinterlace($img, $ext === 'jpg');
            $written = $ext === 'png' ? @imagepng($img, $path, 6) : @imagejpeg($img, $path, $jpegQuality);
        }
        clearstatcache(true, $path);

        return $written && @filesize($path) > 0;
    }

    /**
     * Write beside the target, rename into place, and only then remove the file
     * with the other extension: a failed write leaves the old image as it was.
     */
    public static function replace($img, string $base, string $ext, ?string $bytes = null, int $jpegQuality = self::JPEG_QUALITY): bool
    {
        if (!is_dir(dirname($base))) {
            @mkdir(dirname($base), 0775, true);
        }
        $tmp = $base . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!self::write($img, $tmp, $ext, $jpegQuality, $bytes) || !@rename($tmp, $base . '.' . $ext)) {
            @unlink($tmp);
            return false;
        }
        $other = $base . ($ext === 'png' ? '.jpg' : '.png');
        if (is_file($other)) {
            @unlink($other);
        }

        return true;
    }

    /**
     * $base-s.<ext> beside a stored image. Written even when the image is already
     * small, so a list's address never goes missing. A failure is not one for
     * the upload: with no small copy, lists use the image itself.
     *
     * @param array{Image:GdImage,Ext:string,Bytes?:string} $read
     */
    private static function storeSmall(array $read, string $base): void
    {
        $img   = $read['Image'];
        $bytes = $read['Bytes'] ?? null;
        $size  = self::smallSize(imagesx($img), imagesy($img), self::SMALL_EDGE);
        if ($size !== null) {
            $img   = self::resample($img, $size['width'], $size['height']);
            $bytes = null;
        }
        if (!self::replace($img, $base . '-s', $read['Ext'], $bytes, self::SMALL_QUALITY)) {
            self::removeStored($base . '-s');
        }
    }

    /**
     * $img (or its $from rectangle) at $width x $height, alpha kept. Resampled:
     * imagescale() skips pixels when shrinking, which aliases fine detail.
     *
     * @param array{x:int,y:int,width:int,height:int}|null $from
     */
    public static function resample($img, int $width, int $height, ?array $from = null)
    {
        $from ??= ['x' => 0, 'y' => 0, 'width' => imagesx($img), 'height' => imagesy($img)];
        $out = self::canvas($width, $height);
        if ($width === $from['width'] && $height === $from['height']) {
            imagecopy($out, $img, 0, 0, $from['x'], $from['y'], $width, $height);
        } else {
            imagecopyresampled($out, $img, 0, 0, $from['x'], $from['y'], $width, $height, $from['width'], $from['height']);
        }

        return $out;
    }

    /**
     * EXIF Orientation (1-8) to the correction that makes the pixels upright:
     * [clockwise rotation in degrees (0/90/180/270), flip ('' | 'h' | 'v')].
     * Apply the flip first, then the rotation. Unknown values mean "leave it".
     * PURE.
     *
     * @return array{0:int,1:string}
     */
    public static function orientationTransform(int $exif): array
    {
        switch ($exif) {
            case 2:
                return [0, 'h'];
            case 3:
                return [180, ''];
            case 4:
                return [0, 'v'];
            case 5:
                return [90, 'v'];   // transpose
            case 6:
                return [90, ''];
            case 7:
                return [90, 'h'];   // transverse
            case 8:
                return [270, ''];
            default:
                return [0, ''];
        }
    }

    private static function decode(string $raw, array $opts): array
    {
        if ($raw === '') {
            return ['Error' => self::NO_FILE];
        }
        if (strlen($raw) > self::MAX_BYTES) {
            return ['Error' => self::TOO_LARGE];
        }

        $gif    = !empty($opts['gif']);
        $isJpeg = str_starts_with($raw, "\xFF\xD8\xFF");
        if (!$isJpeg && !str_starts_with($raw, "\x89PNG\r\n\x1a\n")
            && !($gif && (str_starts_with($raw, 'GIF87a') || str_starts_with($raw, 'GIF89a')))) {
            return ['Error' => $gif ? 'Only JPEG, PNG and GIF images are supported.' : 'Only JPEG and PNG images are supported.'];
        }

        // The 2 MB cap is on the COMPRESSED file: a 40 KB single-colour PNG can
        // claim 30000x30000 and take the worker with it. Read the header first.
        $info = @getimagesizefromstring($raw);
        if (!is_array($info) || empty($info[0]) || empty($info[1])) {
            return ['Error' => self::UNREADABLE];
        }
        if ((int) $info[0] * (int) $info[1] > self::MAX_PIXELS) {
            return ['Error' => 'That image has too many pixels (max '
                . (int) (self::MAX_PIXELS / 1000000) . ' megapixels).'];
        }
        $img = @imagecreatefromstring($raw);
        if (!$img) {
            return ['Error' => self::UNREADABLE];
        }

        // Palettes and colour-key transparency become real alpha: imagecopy
        // leaves the canvas clear wherever the source is transparent.
        if (!imageistruecolor($img) || imagecolortransparent($img) >= 0) {
            $out = self::canvas(imagesx($img), imagesy($img));
            imagecopy($out, $img, 0, 0, 0, 0, imagesx($img), imagesy($img));
            $img = $out;
        }

        // Trim and shrink in one resample, from the full-size pixels.
        $whole = ['x' => 0, 'y' => 0, 'width' => imagesx($img), 'height' => imagesy($img)];
        $from  = !empty($opts['trim']) && !$isJpeg ? (Common::gd_opaque_bounds($img) ?? $whole) : $whole;
        $scale = min(1, ($opts['edge'] ?? self::MAX_EDGE) / max($from['width'], $from['height']));
        if ($scale < 1 || $from !== $whole) {
            $img = self::resample($img, max(1, (int) round($from['width'] * $scale)), max(1, (int) round($from['height'] * $scale)), $from);
        }
        imagealphablending($img, false);

        if ($isJpeg) {
            return ['Image' => self::upright($img, $raw), 'Ext' => 'jpg'];
        }
        if (self::hasAlpha($img)) {
            imagesavealpha($img, true);
            [$img, $bytes] = self::fitPng($img);
            return ['Image' => $img, 'Ext' => 'png', 'Bytes' => $bytes];
        }
        imagesavealpha($img, false);
        $bytes = self::pngBytes($img);

        return strlen($bytes) <= self::PNG_KEEP_BYTES
            ? ['Image' => $img, 'Ext' => 'png', 'Bytes' => $bytes]
            : ['Image' => $img, 'Ext' => 'jpg'];
    }

    /** A clear truecolor canvas that takes alpha as it is written. */
    private static function canvas(int $width, int $height)
    {
        $img = imagecreatetruecolor($width, $height);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 255, 255, 255, 127));

        return $img;
    }

    /** Rotate/flip a JPEG upright from its EXIF Orientation. */
    private static function upright($img, string $raw)
    {
        if (!function_exists('exif_read_data')) {
            return $img;
        }
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $raw);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);

        [$deg, $flip] = self::orientationTransform(is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1);
        if ($flip !== '') {
            imageflip($img, $flip === 'h' ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
        }
        // imagerotate turns counter-clockwise.
        $turned = $deg === 0 ? false : @imagerotate($img, 360 - $deg, 0);

        return $turned ?: $img;
    }

    /** True when any pixel is not fully opaque. Every pixel: sampling misses sparse transparency. */
    private static function hasAlpha($img): bool
    {
        $w = imagesx($img);
        $h = imagesy($img);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if ((imagecolorat($img, $x, $y) >> 24) & 0x7F) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function pngBytes($img): string
    {
        imageinterlace($img, false);
        ob_start();
        imagepng($img, null, 6);

        return (string) ob_get_clean();
    }

    /**
     * A transparent PNG cannot become a JPEG, so shrink it until its file fits MAX_BYTES.
     *
     * @return array{0:GdImage,1:string} the image and its PNG bytes
     */
    private static function fitPng($img): array
    {
        $bytes = self::pngBytes($img);
        $out   = $img;
        $scale = 1.0;
        while (strlen($bytes) > self::MAX_BYTES) {
            // File size follows area; the margin keeps this to a few encodes.
            $scale *= sqrt(self::MAX_BYTES / strlen($bytes)) * 0.95;
            $out    = self::resample($img, max(1, (int) round(imagesx($img) * $scale)), max(1, (int) round(imagesy($img) * $scale)));
            $bytes  = self::pngBytes($out);
        }

        return [$out, $bytes];
    }
}
