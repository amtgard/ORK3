<?php

/**
 * IMP photo files: server-side upload processing and storage.
 *
 * process() turns an uploaded JPEG, PNG or WebP into a stored master JPEG plus
 * display and thumbnail renditions under DIR_IMP/{yyyymm}/. Every stored file is
 * a fresh GD re-encode, so no EXIF (camera, GPS, orientation) survives. The
 * 5 MB ceiling applies to the upload and to every stored file.
 *
 * No SQL: the photo record (Task 5) stores the FileKey this returns. Envelopes
 * follow the IMP lib shape: ['Status'=>0,'Error'=>''] + payload, Status 1 on
 * rejected input.
 */
class ImpMedia
{
    public const MAX_EDGE = 4000;
    public const THUMB_EDGE = 400;
    public const DISPLAY_EDGE = 1600;
    public const MAX_BYTES = 5242880;

    /**
     * Decoding guard: 5 MB of PNG can expand to gigabytes of pixels. 30 MP
     * covers every phone camera the browser path sends (it downsizes first);
     * a 30 MP truecolor decode is about 120 MB before the fit shrinks it.
     */
    public const MAX_PIXELS = 30000000;

    /** Client labels accepted; image/jpg and image/pjpeg are common JPEG aliases. The sniffed bytes are the real gate. */
    private const MIMES = ['image/jpeg', 'image/jpg', 'image/pjpeg', 'image/png', 'image/webp'];
    private const TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];
    private const MASTER_QUALITIES = [90, 85, 80, 75];
    private const SHRINK = 0.85;
    private const RENDITION_QUALITY = 82;

    /** DejaVu Sans Bold: covers the accents, Greek and Cyrillic that personas use. */
    private const CREDIT_FONT = __DIR__ . '/../fonts/DejaVuSans-Bold.ttf';

    private const E_SIZE = 'Photos must be 5 MB or smaller.';

    /** The size-limit message, for callers that refuse an upload before it reaches process(). */
    public static function sizeError(): string
    {
        return self::E_SIZE;
    }
    private const E_TYPE = 'Upload a JPEG, PNG or WebP photo.';
    private const E_READ = "That file couldn't be read as an image.";
    private const E_SAVE = "The photo couldn't be saved. Please try again.";

    public function __construct()
    {
    }

    /**
     * $key: the file key to store under, for a caller that must recognize the
     * photo again; a random one otherwise.
     *
     * @return array{Status:int, Error:string, FileKey?:string, Width?:int, Height?:int}
     */
    public function process(string $tmpPath, string $clientMime, ?string $key = null): array
    {
        $previousLimit = $this->ensureMemory();
        try {
            return $this->processFile($tmpPath, $clientMime, $key);
        } finally {
            if ($previousLimit !== null) {
                @ini_set('memory_limit', $previousLimit);
            }
        }
    }

    /** Storage root: DIR_IMP when the config defines it (production config.php may not). */
    private static function root(): string
    {
        return defined('DIR_IMP') ? DIR_IMP : DIR_ASSETS . 'imp/';
    }

    private function processFile(string $tmpPath, string $clientMime, ?string $key): array
    {
        if (!is_file($tmpPath) || !is_readable($tmpPath)) {
            return $this->fail(self::E_READ);
        }
        // Size first, before anything reads or decodes the bytes.
        $bytes = filesize($tmpPath);
        if ($bytes === false) {
            return $this->fail(self::E_READ);
        }
        if ($bytes > self::MAX_BYTES) {
            return $this->fail(self::E_SIZE);
        }
        if (!in_array(strtolower(trim($clientMime)), self::MIMES, true)) {
            return $this->fail(self::E_TYPE);
        }
        $info = @getimagesize($tmpPath);
        if ($info === false) {
            return $this->fail(self::E_READ);
        }
        // Trust the bytes, not the browser's label.
        if (!in_array($info[2], self::TYPES, true)) {
            return $this->fail(self::E_TYPE);
        }
        if ($info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            return $this->fail(self::E_READ);
        }

        $data = file_get_contents($tmpPath);
        $gd = $data === false ? false : @imagecreatefromstring($data);
        unset($data);
        if (!$gd instanceof \GdImage) {
            return $this->fail(self::E_READ);
        }

        // Shrink first, so rotating or flattening never works on the full decode.
        if ($info[2] === IMAGETYPE_JPEG) {
            $gd = $this->fit($gd, self::MAX_EDGE);
            $gd = $this->orient($gd, $tmpPath);
        } else {
            $gd = $this->flatten($gd, self::MAX_EDGE);
        }

        $master = $this->encodeMaster($gd);
        if ($master === null) {
            return $this->fail(self::E_SAVE);
        }
        [$jpeg, $gd] = $master;

        $key ??= bin2hex(random_bytes(16));
        $dir = self::root() . date('Ym') . '/';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            error_log(__METHOD__ . ': could not write to ' . $dir);
            return $this->fail(self::E_SAVE);
        }

        $files = [$dir . $key . '.jpg' => $jpeg];
        unset($jpeg);
        foreach (['display' => self::DISPLAY_EDGE, 'thumb' => self::THUMB_EDGE] as $name => $edge) {
            $r = $this->encodeRendition($gd, $edge);
            if ($r === null) {
                return $this->fail(self::E_SAVE);
            }
            $files[$dir . $key . '_' . $name . '.' . $r[0]] = $r[1];
        }
        $width = imagesx($gd);
        $height = imagesy($gd);
        imagedestroy($gd);

        foreach ($files as $path => $blob) {
            if (@file_put_contents($path, $blob) !== strlen($blob)) {
                $this->delete($key);
                error_log(__METHOD__ . ': could not write to ' . $path);
                return $this->fail(self::E_SAVE);
            }
            @chmod($path, 0664);
        }

        return ['Status' => 0, 'Error' => '', 'FileKey' => $key, 'Width' => $width, 'Height' => $height];
    }

    /** Absolute path of a stored variant (master|display|thumb), or null when missing. */
    public function path(string $fileKey, string $size): ?string
    {
        if (!self::validKey($fileKey)) {
            return null;
        }
        $names = match ($size) {
            'master' => [$fileKey . '.jpg'],
            'display', 'thumb' => [$fileKey . '_' . $size . '.webp', $fileKey . '_' . $size . '.jpg'],
            default => [],
        };
        foreach ($names as $name) {
            $hits = glob(self::root() . '[0-9][0-9][0-9][0-9][0-9][0-9]/' . $name) ?: [];
            if ($hits !== []) {
                return $hits[0];
            }
        }
        return null;
    }

    /**
     * Removes the master and every rendition of a key. Returns the paths it
     * could not unlink (each is error_logged), [] when everything went.
     *
     * @return list<string>
     */
    public function delete(string $fileKey, int $photoId = 0): array
    {
        if (!self::validKey($fileKey)) {
            return [];
        }
        $failed = [];
        foreach (glob(self::root() . '[0-9][0-9][0-9][0-9][0-9][0-9]/' . $fileKey . '{.jpg,_*.webp,_*.jpg}', GLOB_BRACE) ?: [] as $f) {
            if (!@unlink($f) && file_exists($f)) {
                $failed[] = $f;
                error_log('ImpMedia::delete: could not remove ' . $f . ($photoId > 0 ? ' (photo ' . $photoId . ')' : ''));
            }
        }
        return $failed;
    }

    /**
     * Every stored file, grouped by file key (for the sweep).
     *
     * @return array<string, list<array{path:string, mtime:int}>>
     */
    public function storedFiles(): array
    {
        $out = [];
        foreach (glob(self::root() . '[0-9][0-9][0-9][0-9][0-9][0-9]/*') ?: [] as $f) {
            if (!is_file($f) || preg_match('/^([0-9a-f]{32})(?:\.jpg|_(?:display|thumb)\.(?:webp|jpg))$/', basename($f), $m) !== 1) {
                continue;
            }
            $out[$m[1]][] = ['path' => $f, 'mtime' => (int) @filemtime($f)];
        }
        return $out;
    }

    /**
     * The stored master as JPEG bytes with "Photo: {credit}" drawn on a strip
     * along its bottom edge, for downloads of credit-required photos. null when
     * the file is missing or can't be drawn: callers must then refuse, never
     * send the photo without its credit. The stored file is not touched.
     */
    public function credited(string $fileKey, string $credit): ?string
    {
        $path = $this->path($fileKey, 'master');
        $credit = trim((string) preg_replace('/\s+/u', ' ', $credit));
        if ($path === null || $credit === '' || !function_exists('imagettftext') || !is_readable(self::CREDIT_FONT)) {
            return null;
        }
        $previousLimit = $this->ensureMemory();
        try {
            $gd = @imagecreatefromjpeg($path);
            if (!$gd instanceof \GdImage) {
                return null;
            }
            $w = imagesx($gd);
            $h = imagesy($gd);
            $text = 'Photo: ' . $credit;
            // About 2.2% of the short edge, then down until the whole credit fits on one line.
            $size = max(9.0, min($w, $h) * 0.022);
            $width = 0;
            for ($i = 0; $i < 60; $i++) {
                $box = imagettfbbox($size, 0, self::CREDIT_FONT, $text);
                if ($box === false) {
                    return null;
                }
                $width = $box[2] - $box[0];
                if ($width <= $w - 2 * $size || $size <= 4.0) {
                    break;
                }
                $size *= 0.92;
            }
            $pad = (int) max(3, round($size * 0.6));
            // Ascent and descent of the face, so every credit sits on the same strip.
            $line = imagettfbbox($size, 0, self::CREDIT_FONT, 'Áy');
            $strip = $line[1] - $line[7] + 2 * $pad;
            imagealphablending($gd, true);
            imagefilledrectangle($gd, 0, $h - $strip, $w, $h, imagecolorallocatealpha($gd, 0, 0, 0, 45));
            $x = (int) max($pad, $w - $width - $pad * 2);
            if (imagettftext($gd, $size, 0, $x, $h - $pad - $line[1], imagecolorallocate($gd, 255, 255, 255), self::CREDIT_FONT, $text) === false) {
                return null;
            }
            return $this->jpeg($gd, self::MASTER_QUALITIES[0]);
        } finally {
            if ($previousLimit !== null) {
                @ini_set('memory_limit', $previousLimit);
            }
        }
    }

    private static function validKey(string $fileKey): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $fileKey) === 1;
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

    /**
     * Composite onto white so transparent areas don't turn black in the JPEG,
     * downscaling in the same step (never upscaling) so the long edge is at
     * most $edge.
     */
    private function flatten(\GdImage $gd, int $edge): \GdImage
    {
        $w = imagesx($gd);
        $h = imagesy($gd);
        $scale = max($w, $h) > $edge ? $edge / max($w, $h) : 1.0;
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagealphablending($out, true);
        if ($scale === 1.0) {
            imagecopy($out, $gd, 0, 0, 0, 0, $w, $h);
        } else {
            imagecopyresampled($out, $gd, 0, 0, 0, 0, $nw, $nh, $w, $h);
        }
        imagedestroy($gd);
        return $out;
    }

    /** Downscale (never upscale) so the long edge is at most $edge. */
    private function fit(\GdImage $gd, int $edge, bool $keep = false): \GdImage
    {
        $w = imagesx($gd);
        $h = imagesy($gd);
        if (max($w, $h) <= $edge) {
            return $gd;
        }
        $scale = $edge / max($w, $h);
        return $this->resize($gd, (int) round($w * $scale), (int) round($h * $scale), $keep);
    }

    private function resize(\GdImage $gd, int $nw, int $nh, bool $keep): \GdImage
    {
        $nw = max(1, $nw);
        $nh = max(1, $nh);
        $out = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($out, $gd, 0, 0, 0, 0, $nw, $nh, imagesx($gd), imagesy($gd));
        if (!$keep) {
            imagedestroy($gd);
        }
        return $out;
    }

    /**
     * Quality 90, then 85/80/75, then shrink by 0.85 per step at 75 until the
     * JPEG fits under MAX_BYTES.
     *
     * @return array{0:string, 1:\GdImage}|null the bytes and the image they encode
     */
    private function encodeMaster(\GdImage $gd): ?array
    {
        foreach (self::MASTER_QUALITIES as $q) {
            $jpeg = $this->jpeg($gd, $q);
            if ($jpeg === null) {
                return null;
            }
            if (strlen($jpeg) <= self::MAX_BYTES) {
                return [$jpeg, $gd];
            }
        }
        $q = self::MASTER_QUALITIES[count(self::MASTER_QUALITIES) - 1];
        while (imagesx($gd) > 1 || imagesy($gd) > 1) {
            $gd = $this->resize($gd, (int) floor(imagesx($gd) * self::SHRINK), (int) floor(imagesy($gd) * self::SHRINK), false);
            $jpeg = $this->jpeg($gd, $q);
            if ($jpeg === null) {
                return null;
            }
            if (strlen($jpeg) <= self::MAX_BYTES) {
                return [$jpeg, $gd];
            }
        }
        return null;
    }

    /** @return array{0:string, 1:string}|null [extension, bytes] */
    private function encodeRendition(\GdImage $master, int $edge): ?array
    {
        $gd = $this->fit($master, $edge, true);
        if (function_exists('imagewebp')) {
            ob_start();
            $ok = imagewebp($gd, null, self::RENDITION_QUALITY);
            $out = ['webp', (string) ob_get_clean()];
        } else {
            $bytes = $this->jpeg($gd, self::RENDITION_QUALITY);
            $ok = $bytes !== null;
            $out = ['jpg', (string) $bytes];
        }
        if ($gd !== $master) {
            imagedestroy($gd);
        }
        return ($ok && $out[1] !== '' && strlen($out[1]) <= self::MAX_BYTES) ? $out : null;
    }

    private function jpeg(\GdImage $gd, int $quality): ?string
    {
        ob_start();
        $ok = imagejpeg($gd, null, $quality);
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
