<?php

/**
 * Marketing Planner attachment storage: images and PDFs attached to plan items.
 *
 * Files live under DIR_IMP . 'plan/{yyyymm}/' as {key}.jpg + {key}_thumb.jpg
 * (images) or {key}.pdf, and are served only through ImpPlan/file. The photo
 * sweep (ImpPhoto::fileSweep) globs DIR_IMP/{yyyymm}/* only, so it never sees
 * them.
 *
 * Every stored image is a fresh GD re-encode (JPEG q92, alpha flattened on
 * white), whatever its origin, so no EXIF/GPS survives and no client can store
 * arbitrary bytes under an image name. PDFs must start with "%PDF-" and are
 * stored as-is. The 5 MB ceiling applies to the upload and to the stored file.
 *
 * No SQL and no actor: the asset record (ImpPlanAsset) stores the FileKey this
 * returns. Envelopes follow the IMP lib shape: ['Status'=>0,'Error'=>''] +
 * payload, Status 1 on rejected input.
 */
class ImpPlanFile
{
    public const MAX_BYTES = 5242880;      // same ceiling as ImpMedia
    public const MAX_PIXELS = 30000000;    // decode guard, as ImpMedia
    public const THUMB_EDGE = 400;

    private const MIMES = ['image/jpeg', 'image/jpg', 'image/pjpeg', 'image/png', 'image/webp'];
    private const TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];
    private const QUALITIES = [92, 88, 84, 80];
    private const SHRINK = 0.85;
    private const THUMB_QUALITY = 82;

    private const E_SIZE = 'Files must be 5 MB or smaller.';
    private const E_TYPE = 'Upload a JPEG, PNG or WebP image.';
    private const E_READ = "That file couldn't be read as an image.";
    private const E_PDF = 'That file is not a PDF.';
    private const E_SAVE = "The file couldn't be saved. Please try again.";

    public function __construct()
    {
    }

    /** The size-limit message, for callers that refuse an upload before it reaches this class. */
    public static function sizeError(): string
    {
        return self::E_SIZE;
    }

    /**
     * JPEG/PNG/WebP -> re-encoded JPEG (q92, then 88/84/80 until <= MAX_BYTES,
     * then shrinking at q80) plus a thumb of at most THUMB_EDGE on the long edge.
     *
     * @return array{Status:int, Error:string, FileKey?:string, Width?:int, Height?:int, Bytes?:int}
     */
    public function storeImage(string $tmpPath, string $clientMime): array
    {
        $previousLimit = $this->ensureMemory();
        try {
            return $this->storeImageFile($tmpPath, $clientMime);
        } finally {
            if ($previousLimit !== null) {
                @ini_set('memory_limit', $previousLimit);
            }
        }
    }

    /**
     * Bytes must start with "%PDF-" and be <= MAX_BYTES; stored as-is.
     *
     * @return array{Status:int, Error:string, FileKey?:string, Bytes?:int}
     */
    public function storePdf(string $tmpPath): array
    {
        if (!is_file($tmpPath) || !is_readable($tmpPath)) {
            return $this->fail(self::E_PDF);
        }
        $bytes = filesize($tmpPath);
        if ($bytes === false) {
            return $this->fail(self::E_PDF);
        }
        if ($bytes > self::MAX_BYTES) {
            return $this->fail(self::E_SIZE);
        }
        $fh = @fopen($tmpPath, 'rb');
        $head = $fh === false ? false : fread($fh, 5);
        if ($fh !== false) {
            fclose($fh);
        }
        if ($head !== '%PDF-') {
            return $this->fail(self::E_PDF);
        }
        $data = file_get_contents($tmpPath);
        if ($data === false || strlen($data) !== $bytes) {
            return $this->fail(self::E_SAVE);
        }
        $dir = $this->monthDir();
        if ($dir === null) {
            error_log(__METHOD__ . ': could not write to ' . self::root());
            return $this->fail(self::E_SAVE);
        }
        $key = bin2hex(random_bytes(16));
        if (!$this->write($dir . $key . '.pdf', $data)) {
            $this->delete($key);
            error_log(__METHOD__ . ': could not write to ' . $dir);
            return $this->fail(self::E_SAVE);
        }
        return ['Status' => 0, 'Error' => '', 'FileKey' => $key, 'Bytes' => $bytes];
    }

    /** Absolute path of a stored variant ('full' | 'thumb'; thumbs exist for images only), or null. */
    public function path(string $fileKey, string $variant): ?string
    {
        if (!self::validKey($fileKey)) {
            return null;
        }
        $names = match ($variant) {
            'full' => [$fileKey . '.jpg', $fileKey . '.pdf'],
            'thumb' => [$fileKey . '_thumb.jpg'],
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

    /** Copies every variant of a key under a new key in this month's folder; the new key, or null. */
    public function copy(string $fileKey): ?string
    {
        $full = $this->path($fileKey, 'full');
        if ($full === null) {
            return null;
        }
        $dir = $this->monthDir();
        if ($dir === null) {
            return null;
        }
        $key = bin2hex(random_bytes(16));
        $pairs = [[$full, $dir . $key . (str_ends_with($full, '.pdf') ? '.pdf' : '.jpg')]];
        $thumb = $this->path($fileKey, 'thumb');
        if ($thumb !== null) {
            $pairs[] = [$thumb, $dir . $key . '_thumb.jpg'];
        }
        foreach ($pairs as [$from, $to]) {
            if (!@copy($from, $to)) {
                $this->delete($key);
                return null;
            }
            @chmod($to, 0664);
        }
        return $key;
    }

    /**
     * Removes every variant of a key. Returns the paths it could not unlink
     * (each is error_logged), [] when everything went.
     *
     * @return list<string>
     */
    public function delete(string $fileKey): array
    {
        if (!self::validKey($fileKey)) {
            return [];
        }
        $failed = [];
        $pattern = self::root() . '[0-9][0-9][0-9][0-9][0-9][0-9]/' . $fileKey . '{.jpg,_thumb.jpg,.pdf}';
        foreach (glob($pattern, GLOB_BRACE) ?: [] as $f) {
            if (!@unlink($f) && file_exists($f)) {
                $failed[] = $f;
                error_log('ImpPlanFile::delete: could not remove ' . $f);
            }
        }
        return $failed;
    }

    /**
     * Every stored file, grouped by file key (for a sweep).
     *
     * @return array<string, list<array{path:string, mtime:int}>>
     */
    public function storedFiles(): array
    {
        $out = [];
        foreach (glob(self::root() . '[0-9][0-9][0-9][0-9][0-9][0-9]/*') ?: [] as $f) {
            if (!is_file($f) || preg_match('/^([0-9a-f]{32})(?:\.jpg|_thumb\.jpg|\.pdf)$/', basename($f), $m) !== 1) {
                continue;
            }
            $out[$m[1]][] = ['path' => $f, 'mtime' => (int) @filemtime($f)];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /** Planner storage root: DIR_IMP when the config defines it (production config.php may not). */
    private static function root(): string
    {
        return (defined('DIR_IMP') ? DIR_IMP : DIR_ASSETS . 'imp/') . 'plan/';
    }

    private static function validKey(string $fileKey): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $fileKey) === 1;
    }

    /** This month's folder, created on demand; null when it cannot be made. */
    private function monthDir(): ?string
    {
        $dir = self::root() . date('Ym') . '/';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }
        return $dir;
    }

    private function write(string $path, string $blob): bool
    {
        if (@file_put_contents($path, $blob) !== strlen($blob)) {
            return false;
        }
        @chmod($path, 0664);
        return true;
    }

    private function storeImageFile(string $tmpPath, string $clientMime): array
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
        $gd = $info[2] === IMAGETYPE_JPEG ? $this->orient($gd, $tmpPath) : $this->flatten($gd);

        $full = $this->encodeFull($gd);
        if ($full === null) {
            return $this->fail(self::E_SAVE);
        }
        [$jpeg, $gd] = $full;
        $thumb = $this->encodeThumb($gd);
        $width = imagesx($gd);
        $height = imagesy($gd);
        imagedestroy($gd);
        if ($thumb === null) {
            return $this->fail(self::E_SAVE);
        }

        $dir = $this->monthDir();
        if ($dir === null) {
            error_log(__METHOD__ . ': could not write to ' . self::root());
            return $this->fail(self::E_SAVE);
        }
        $key = bin2hex(random_bytes(16));
        if (!$this->write($dir . $key . '.jpg', $jpeg) || !$this->write($dir . $key . '_thumb.jpg', $thumb)) {
            $this->delete($key);
            error_log(__METHOD__ . ': could not write to ' . $dir);
            return $this->fail(self::E_SAVE);
        }
        return ['Status' => 0, 'Error' => '', 'FileKey' => $key, 'Width' => $width, 'Height' => $height, 'Bytes' => strlen($jpeg)];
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

    /** Composite onto white so transparent areas don't turn black in the JPEG. */
    private function flatten(\GdImage $gd): \GdImage
    {
        $w = imagesx($gd);
        $h = imagesy($gd);
        $out = imagecreatetruecolor($w, $h);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagealphablending($out, true);
        imagecopy($out, $gd, 0, 0, 0, 0, $w, $h);
        imagedestroy($gd);
        return $out;
    }

    /**
     * Quality 92, then 88/84/80, then shrink by 0.85 per step at 80 until the
     * JPEG fits under MAX_BYTES.
     *
     * @return array{0:string, 1:\GdImage}|null the bytes and the image they encode
     */
    private function encodeFull(\GdImage $gd): ?array
    {
        foreach (self::QUALITIES as $q) {
            $jpeg = $this->jpeg($gd, $q);
            if ($jpeg === null) {
                return null;
            }
            if (strlen($jpeg) <= self::MAX_BYTES) {
                return [$jpeg, $gd];
            }
        }
        $q = self::QUALITIES[count(self::QUALITIES) - 1];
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

    private function encodeThumb(\GdImage $full): ?string
    {
        $w = imagesx($full);
        $h = imagesy($full);
        if (max($w, $h) <= self::THUMB_EDGE) {
            return $this->jpeg($full, self::THUMB_QUALITY);
        }
        $scale = self::THUMB_EDGE / max($w, $h);
        $gd = $this->resize($full, (int) round($w * $scale), (int) round($h * $scale), true);
        $bytes = $this->jpeg($gd, self::THUMB_QUALITY);
        imagedestroy($gd);
        return $bytes;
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

    private function jpeg(\GdImage $gd, int $quality): ?string
    {
        ob_start();
        $ok = imagejpeg($gd, null, $quality);
        $bytes = (string) ob_get_clean();
        return ($ok && $bytes !== '') ? $bytes : null;
    }

    /**
     * A 30 MP decode plus a working copy needs a few hundred MB; raise low limits.
     * Returns the previous limit when it was raised (storeImage() restores it), else null.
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
