<?php

/**
 * Shared image-file helpers for the IMP media classes (ImpMedia,
 * ImpBrandMedia, ImpPlanFile, ImpPressMedia). Named without a second dot on
 * purpose, as imp_db.php: startup.php instantiates `class.X.php` files by
 * name, and a trait cannot be instantiated.
 */
trait ImpImageFile
{
    private static function validKey(string $fileKey): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $fileKey) === 1;
    }

    /** Apply the EXIF Orientation tag (1-8) so the pixels are stored upright: the tag itself is dropped. */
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

    /**
     * A 30-megapixel decode plus a working copy needs a few hundred MB; raise low limits.
     * Returns the previous limit when it was raised (the caller restores it), else null.
     */
    private static function ensureMemory(): ?string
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
}
