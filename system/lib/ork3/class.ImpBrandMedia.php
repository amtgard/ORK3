<?php

/**
 * IMP Brand mark files: upload processing and storage for logos, wordmarks,
 * icons and heraldry. No SQL: ImpBrand stores the FileKey this returns.
 *
 * process() re-encodes every upload with GD (brand-design Ruling 13): a PNG
 * or WebP keeps its alpha and becomes a PNG master, a JPEG stays a JPEG
 * master, and no metadata survives. Renditions display (<= 1024 px) and
 * thumb (<= 256 px) are WebP with alpha where GD has it, else PNG. Files live
 * under DIR_IMP . 'brand/{yyyymm}/' ({key}.png|.jpg, {key}_display.webp|.png,
 * {key}_thumb.webp|.png), which the nginx /assets/imp/ deny covers and the
 * photo sweep never looks inside.
 *
 * SVG is never accepted: it is a document that can carry script, and the
 * suite places marks on canvases that must not taint.
 */
class ImpBrandMedia
{
    public const MAX_BYTES = 5242880;       // same ceiling as ImpMedia
    public const MAX_EDGE = 4000;
    public const DISPLAY_EDGE = 1024;
    public const THUMB_EDGE = 256;
    public const MAX_PIXELS = 30000000;

    /** Client labels accepted; image/jpg and image/pjpeg are common JPEG aliases. The sniffed bytes are the real gate. */
    private const MIMES = ['image/jpeg', 'image/jpg', 'image/pjpeg', 'image/png', 'image/webp'];
    private const TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];
    private const JPEG_QUALITY = 90;
    private const WEBP_QUALITY = 90;
    private const PNG_LEVEL = 9;
    private const SHRINK = 0.85;
    private const ALPHA_PROBE_EDGE = 128;

    private const E_SIZE = 'Logos must be 5 MB or smaller.';
    private const E_TYPE = 'Upload a PNG, JPEG or WebP image. SVG files are not accepted.';
    private const E_READ = "That file couldn't be read as an image.";
    private const E_SAVE = "The image couldn't be saved. Please try again.";

    public function __construct()
    {
    }

    /** The size-limit message, for callers that refuse an upload before it reaches process(). */
    public static function sizeError(): string
    {
        return self::E_SIZE;
    }

    /**
     * @return array{Status:int, Error:string, FileKey?:string, Ext?:string, Width?:int, Height?:int, Transparent?:bool, Bytes?:int}
     */
    public function process(string $tmpPath, string $clientMime): array
    {
        $previousLimit = $this->ensureMemory();
        try {
            return $this->processFile($tmpPath, $clientMime);
        } finally {
            if ($previousLimit !== null) {
                @ini_set('memory_limit', $previousLimit);
            }
        }
    }

    /** Absolute path of a stored variant (master|display|thumb), or null when missing. */
    public function path(string $fileKey, string $size): ?string
    {
        if (!self::validKey($fileKey)) {
            return null;
        }
        $names = match ($size) {
            'master' => [$fileKey . '.png', $fileKey . '.jpg'],
            'display', 'thumb' => [$fileKey . '_' . $size . '.webp', $fileKey . '_' . $size . '.png'],
            default => [],
        };
        foreach ($names as $name) {
            $hits = glob(self::dirRoot() . '[0-9][0-9][0-9][0-9][0-9][0-9]/' . $name) ?: [];
            if ($hits !== []) {
                return $hits[0];
            }
        }
        return null;
    }

    /**
     * Unlinks the master and every rendition of a key. Returns the paths it
     * could not remove (each is error_logged), [] when everything went.
     *
     * @return list<string>
     */
    public function delete(string $fileKey): array
    {
        if (!self::validKey($fileKey)) {
            return [];
        }
        $failed = [];
        $pattern = self::dirRoot() . '[0-9][0-9][0-9][0-9][0-9][0-9]/' . $fileKey . '{.png,.jpg,_display.webp,_display.png,_thumb.webp,_thumb.png}';
        foreach (glob($pattern, GLOB_BRACE) ?: [] as $f) {
            if (!@unlink($f) && file_exists($f)) {
                $failed[] = $f;
                error_log('ImpBrandMedia::delete: could not remove ' . $f);
            }
        }
        return $failed;
    }

    // -----------------------------------------------------------------------
    // Processing (brand-design 4.1, rules 1-8)
    // -----------------------------------------------------------------------

    /** Storage root: DIR_IMP when the config defines it (production config.php may not). */
    private static function root(): string
    {
        return defined('DIR_IMP') ? DIR_IMP : DIR_ASSETS . 'imp/';
    }

    private static function dirRoot(): string
    {
        return self::root() . 'brand/';
    }

    private function processFile(string $tmpPath, string $clientMime): array
    {
        // 1. Readable, and within the ceiling before anything decodes the bytes.
        if (!is_file($tmpPath) || !is_readable($tmpPath)) {
            return $this->fail(self::E_READ);
        }
        $bytes = filesize($tmpPath);
        if ($bytes === false) {
            return $this->fail(self::E_READ);
        }
        if ($bytes > self::MAX_BYTES) {
            return $this->fail(self::E_SIZE);
        }
        // 2. The label and the sniffed bytes must both be a raster type we take.
        if (!in_array(strtolower(trim($clientMime)), self::MIMES, true)) {
            return $this->fail(self::E_TYPE);
        }
        $info = @getimagesize($tmpPath);
        if ($info === false || !in_array($info[2], self::TYPES, true)) {
            return $this->fail(self::E_TYPE);
        }
        // 3. Zero or oversized pixel counts.
        if ($info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            return $this->fail(self::E_READ);
        }

        // 4. Decode and fit.
        $data = file_get_contents($tmpPath);
        $gd = $data === false ? false : @imagecreatefromstring($data);
        unset($data);
        if (!$gd instanceof \GdImage) {
            return $this->fail(self::E_READ);
        }
        $isJpeg = $info[2] === IMAGETYPE_JPEG;
        if (!imageistruecolor($gd)) {
            imagepalettetotruecolor($gd);
        }
        if ($isJpeg) {
            $gd = $this->fit($gd, self::MAX_EDGE, false);
            $gd = $this->orient($gd, $tmpPath);
        } else {
            imagealphablending($gd, false);
            imagesavealpha($gd, true);
            $gd = $this->fit($gd, self::MAX_EDGE, false);
        }

        // 5. Transparency, probed on a small copy.
        $transparent = !$isJpeg && $this->hasAlpha($gd);

        // 6. Master.
        $ext = $isJpeg ? 'jpg' : 'png';
        $master = $this->encodeMaster($gd, $ext);
        if ($master === null) {
            imagedestroy($gd);
            return $this->fail(self::E_SAVE);
        }
        [$masterBytes, $gd] = $master;

        // 7. Renditions.
        $key = bin2hex(random_bytes(16));
        $dir = self::dirRoot() . date('Ym') . '/';
        $files = [$dir . $key . '.' . $ext => $masterBytes];
        $masterLen = strlen($masterBytes);
        unset($masterBytes);
        foreach (['display' => self::DISPLAY_EDGE, 'thumb' => self::THUMB_EDGE] as $name => $edge) {
            $r = $this->encodeRendition($gd, $edge);
            if ($r === null) {
                imagedestroy($gd);
                return $this->fail(self::E_SAVE);
            }
            $files[$dir . $key . '_' . $name . '.' . $r[0]] = $r[1];
        }
        $width = imagesx($gd);
        $height = imagesy($gd);
        imagedestroy($gd);

        // 8. Write; any failure removes whatever was written.
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            error_log(__METHOD__ . ': could not write to ' . $dir);
            return $this->fail(self::E_SAVE);
        }
        foreach ($files as $path => $blob) {
            if (@file_put_contents($path, $blob) !== strlen($blob)) {
                $this->delete($key);
                error_log(__METHOD__ . ': could not write to ' . $path);
                return $this->fail(self::E_SAVE);
            }
            @chmod($path, 0664);
        }

        return [
            'Status' => 0,
            'Error' => '',
            'FileKey' => $key,
            'Ext' => $ext,
            'Width' => $width,
            'Height' => $height,
            'Transparent' => $transparent,
            'Bytes' => $masterLen,
        ];
    }

    private static function validKey(string $fileKey): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $fileKey) === 1;
    }

    /** Any pixel with GD alpha above 0, tested on a copy fitted to 128 px. */
    private function hasAlpha(\GdImage $gd): bool
    {
        $probe = $this->fit($gd, self::ALPHA_PROBE_EDGE, true);
        $w = imagesx($probe);
        $h = imagesy($probe);
        $found = false;
        for ($y = 0; $y < $h && !$found; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if (((imagecolorat($probe, $x, $y) >> 24) & 0x7F) > 0) {
                    $found = true;
                    break;
                }
            }
        }
        if ($probe !== $gd) {
            imagedestroy($probe);
        }
        return $found;
    }

    /** Apply the EXIF Orientation tag (1-8) so the pixels are stored upright. */
    private function orient(\GdImage $gd, string $path): \GdImage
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

    /** Downscale (never upscale) so the long edge is at most $edge. $keep leaves the source alive. */
    private function fit(\GdImage $gd, int $edge, bool $keep): \GdImage
    {
        $w = imagesx($gd);
        $h = imagesy($gd);
        if (max($w, $h) <= $edge) {
            return $gd;
        }
        $scale = $edge / max($w, $h);
        return $this->resize($gd, (int) round($w * $scale), (int) round($h * $scale), $keep);
    }

    /** Alpha-preserving resample: never flattened onto white. */
    private function resize(\GdImage $gd, int $nw, int $nh, bool $keep): \GdImage
    {
        $nw = max(1, $nw);
        $nh = max(1, $nh);
        $out = imagecreatetruecolor($nw, $nh);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $gd, 0, 0, 0, 0, $nw, $nh, imagesx($gd), imagesy($gd));
        if (!$keep) {
            imagedestroy($gd);
        }
        return $out;
    }

    /**
     * JPEG at quality 90 or PNG at level 9; while the result is over 5 MB,
     * scale by 0.85 and try again.
     *
     * @return array{0:string, 1:\GdImage}|null the bytes and the image they encode
     */
    private function encodeMaster(\GdImage $gd, string $ext): ?array
    {
        while (true) {
            $bytes = $ext === 'jpg' ? $this->encode($gd, 'jpg') : $this->encode($gd, 'png');
            if ($bytes === null) {
                return null;
            }
            if (strlen($bytes) <= self::MAX_BYTES) {
                return [$bytes, $gd];
            }
            if (imagesx($gd) <= 1 && imagesy($gd) <= 1) {
                return null;
            }
            $gd = $this->resize($gd, (int) floor(imagesx($gd) * self::SHRINK), (int) floor(imagesy($gd) * self::SHRINK), false);
        }
    }

    /** @return array{0:string, 1:string}|null [extension, bytes] */
    private function encodeRendition(\GdImage $master, int $edge): ?array
    {
        $gd = $this->fit($master, $edge, true);
        $ext = function_exists('imagewebp') ? 'webp' : 'png';
        $bytes = $this->encode($gd, $ext);
        if ($gd !== $master) {
            imagedestroy($gd);
        }
        return ($bytes !== null && strlen($bytes) <= self::MAX_BYTES) ? [$ext, $bytes] : null;
    }

    private function encode(\GdImage $gd, string $ext): ?string
    {
        imagesavealpha($gd, true);
        ob_start();
        $ok = match ($ext) {
            'jpg' => imagejpeg($gd, null, self::JPEG_QUALITY),
            'webp' => imagewebp($gd, null, self::WEBP_QUALITY),
            default => imagepng($gd, null, self::PNG_LEVEL),
        };
        $bytes = (string) ob_get_clean();
        return ($ok && $bytes !== '') ? $bytes : null;
    }

    /**
     * A 4000x3000 decode plus a working copy needs ~100 MB; raise low limits.
     * Returns the previous limit when it was raised (process() restores it), else null.
     */
    private function ensureMemory(): ?string
    {
        $limit = ini_get('memory_limit');
        if ($limit === false || $limit === '' || $limit === '-1') {
            return null;
        }
        $n = (int) $limit;
        $unit = strtolower(substr(trim($limit), -1));
        $bytes = match ($unit) {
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

    private function fail(string $e): array
    {
        return ['Status' => 1, 'Error' => $e];
    }
}
