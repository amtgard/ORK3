<?php

declare(strict_types=1);

require_once __DIR__ . '/W14WriteFixture.php';

use Ork\Api\Kernel\Response;

/**
 * Shared harness of the W-14 media write tests: the fixture, a multipart PUT/POST builder, and small generated images
 * (a PNG, a JPEG with an EXIF/GPS segment, an SVG, a PNG with a trailing payload). Upload tests remove the files they
 * made (fixture cleanup, P3-19); every count is scoped to fixture ids.
 */
abstract class W14MediaTestCase extends ApiTestCase
{
    protected W14WriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W14WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    protected function key(array $extra = []): array
    {
        return $extra + ['key_type' => 'secret', 'scopes' => ['media:write']];
    }

    /** A secret key that acts as `$owner` (carry-over CO-5): no Bearer is sent with it. */
    protected function actingKey(int $owner): array
    {
        return ['key_type' => 'secret', 'acts_as_owner' => 1, 'owner_mundane_id' => $owner, 'scopes' => ['media:write'],
            'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
    }

    /**
     * A multipart request with one `file` part (and any extra named text parts).
     *
     * @param array<string,string> $fields
     * @param array<string,mixed>  $opts   key / actor, as ApiTestCase::call
     */
    protected function upload(string $method, string $path, string $bytes, int $actor, array $fields = [], array $opts = [], string $partType = 'application/octet-stream'): Response
    {
        $b = 'w14' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--$b\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
        }
        $body .= "--$b\r\nContent-Disposition: form-data; name=\"file\"; filename=\"x.bin\"\r\nContent-Type: $partType\r\n\r\n" . $bytes . "\r\n--$b--\r\n";
        $opts += ['key' => $this->key()];
        if ($actor > 0) {
            $opts['actor'] = $actor;
        }

        return $this->call($method, $path, $opts + ['body' => $body, 'headers' => ['Content-Type' => "multipart/form-data; boundary=$b"]]);
    }

    protected static function png(int $w = 60, int $h = 40): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 200, 40, 40));
        imagefilledellipse($im, intdiv($w, 2), intdiv($h, 2), intdiv($w, 2), intdiv($h, 2), imagecolorallocate($im, 20, 20, 200));
        ob_start();
        imagepng($im);
        return (string) ob_get_clean();
    }

    protected static function jpeg(int $w = 60, int $h = 40): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 30, 160, 60));
        ob_start();
        imagejpeg($im, null, 90);
        return (string) ob_get_clean();
    }

    /** A JPEG with an APP1 "Exif" segment carrying a recognisable GPS marker string right after the SOI. */
    protected static function jpegWithExif(): string
    {
        $jpeg = self::jpeg();
        $payload = "Exif\0\0MM\0*\0\0\0\x08" . 'GPSLatitudeW14MARKER48.8584N' . str_repeat("\0", 8);
        $segment = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;

        return substr($jpeg, 0, 2) . $segment . substr($jpeg, 2);
    }

    protected static function svg(): string
    {
        return '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script><rect width="10" height="10"/></svg>';
    }

    /** A valid PNG followed by a PHP/script payload (a polyglot). */
    protected static function polyglot(): string
    {
        return self::png() . '<?php system($_GET["w14polyglot"]); ?><script>w14polyglot()</script>';
    }

    /** True when `$needle` is in any file of `$kind` for the entity id. */
    protected function filesContain(string $kind, string $entity, int $id, string $needle): bool
    {
        foreach ($this->w->files($kind, $entity, $id) as $ext) {
            if (str_contains((string) file_get_contents($this->w->path($kind, $entity, $id, $ext)), $needle)) {
                return true;
            }
        }
        return false;
    }
}
