<?php

declare(strict_types=1);

/** Image bytes for the event site map tests. */
final class EventSiteMapImages
{
    public static function jpeg(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 120, 40));
        imagefilledrectangle($im, 0, 0, max(1, intdiv($w, 4)), max(1, intdiv($h, 4)), imagecolorallocate($im, 20, 60, 160));
        ob_start();
        imagejpeg($im, null, 85);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    public static function png(int $w, int $h, bool $alpha = false): string
    {
        $im = imagecreatetruecolor($w, $h);
        if ($alpha) {
            imagealphablending($im, false);
            imagesavealpha($im, true);
            imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
        } else {
            imagefill($im, 0, 0, imagecolorallocate($im, 60, 140, 80));
        }
        ob_start();
        imagepng($im, null, 6);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    public static function gif(): string
    {
        $im = imagecreatetruecolor(4, 4);
        ob_start();
        imagegif($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    public static function svg(): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg"/>';
    }

    public static function pdf(): string
    {
        return "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
    }

    /** A PNG that declares $w x $h but carries no image data. */
    public static function pngHeaderOnly(int $w, int $h): string
    {
        $ihdr = pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0);
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', $ihdr) . $chunk('IEND', '');
    }

    /** $jpeg with an EXIF APP1 segment carrying Orientation $o. */
    public static function withOrientation(string $jpeg, int $o): string
    {
        $p = "Exif\0\0" . "MM\x00\x2A\x00\x00\x00\x08" . "\x00\x01" . "\x01\x12\x00\x03\x00\x00\x00\x01" . pack('n', $o) . "\x00\x00" . "\x00\x00\x00\x00";
        $seg = "\xFF\xE1" . pack('n', strlen($p) + 2) . $p;

        return substr($jpeg, 0, 2) . $seg . substr($jpeg, 2);
    }
}
