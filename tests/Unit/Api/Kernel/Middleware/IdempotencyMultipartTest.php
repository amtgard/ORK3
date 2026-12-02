<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel\Middleware;

use Ork\Api\Kernel\Middleware\Idempotency;
use Ork\Api\Kernel\Request;
use PHPUnit\Framework\TestCase;

/**
 * W-00.1 (P3-02): the multipart request hash covers the sorted field names and values and the sha256 of each
 * file's bytes, on POST (PHP's $_FILES/$_POST, where rawBody is '') and on PUT/PATCH (the raw body, parsed).
 */
final class IdempotencyMultipartTest extends TestCase
{
    /** @var string[] */
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
    }

    private function file(string $bytes, string $clientName = 'a.png'): array
    {
        $path = tempnam(sys_get_temp_dir(), 'w00idem');
        file_put_contents($path, $bytes);
        $this->tmp[] = $path;
        return ['name' => $clientName, 'type' => 'image/png', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
    }

    private static function post(array $files, array $form = [], string $path = '/v2/up'): Request
    {
        return new Request('POST', $path, [], ['content-type' => 'multipart/form-data; boundary=----x'], '', $files, '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ', $form);
    }

    private static function raw(string $boundary, array $fields, string $fileBytes, string $method = 'PUT', string $clientName = 'a.png'): Request
    {
        $body = '';
        foreach ($fields as $n => $v) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$n\"\r\n\r\n$v\r\n";
        }
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"$clientName\"\r\nContent-Type: image/png\r\n\r\n$fileBytes\r\n--$boundary--\r\n";
        return new Request($method, '/v2/up', [], ['content-type' => "multipart/form-data; boundary=$boundary"], $body, [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
    }

    public function testPostHashDependsOnFileBytes(): void
    {
        $mw = new Idempotency();
        $a = $mw->requestHash(self::post(['file' => $this->file('AAAA')]));
        $b = $mw->requestHash(self::post(['file' => $this->file('BBBB')]));
        $this->assertNotSame($a, $b, 'two different files must not share a hash (the P3-02 bug)');
        $this->assertSame($a, $mw->requestHash(self::post(['file' => $this->file('AAAA', 'other-name.jpg')])), 'client filename is not part of the hash');
    }

    public function testPostHashDependsOnFieldsNotTheirOrder(): void
    {
        $mw = new Idempotency();
        $f = $this->file('AAAA');
        $one = $mw->requestHash(self::post(['file' => $f], ['a' => '1', 'b' => '2']));
        $this->assertSame($one, $mw->requestHash(self::post(['file' => $f], ['b' => '2', 'a' => '1'])));
        $this->assertNotSame($one, $mw->requestHash(self::post(['file' => $f], ['a' => '1', 'b' => '3'])));
        $this->assertNotSame($one, $mw->requestHash(self::post(['file' => $f], ['a' => '1'])));
        $this->assertNotSame($one, $mw->requestHash(self::post(['file' => $f], ['a' => '1', 'b' => '2'], '/v2/other')));
        // binary field values never collide (no UTF-8 substitution)
        $this->assertNotSame(
            $mw->requestHash(self::post(['file' => $f], ['a' => "x\xC3"])),
            $mw->requestHash(self::post(['file' => $f], ['a' => "x\xC4"]))
        );
        // a field and a file of the same name and content are different requests
        $this->assertNotSame(
            $mw->requestHash(self::post([], ['file' => 'AAAA'])),
            $mw->requestHash(self::post(['file' => $f]))
        );
    }

    public function testRawHashIgnoresBoundaryAndClientFilename(): void
    {
        $mw = new Idempotency();
        $a = $mw->requestHash(self::raw('b1', ['x' => '1', 'y' => '2'], 'PNGDATA'));
        $this->assertSame($a, $mw->requestHash(self::raw('other-boundary', ['y' => '2', 'x' => '1'], 'PNGDATA', 'PUT', 'z.gif')));
        $this->assertNotSame($a, $mw->requestHash(self::raw('b1', ['x' => '1', 'y' => '2'], 'PNGDATB')));
        $this->assertNotSame($a, $mw->requestHash(self::raw('b1', ['x' => '1', 'y' => '3'], 'PNGDATA')));
        $this->assertNotSame($a, $mw->requestHash(self::raw('b1', ['x' => '1', 'y' => '2'], 'PNGDATA', 'PATCH')));
    }

    public function testFilenameStarAloneMakesAFilePart(): void
    {
        $mw = new Idempotency();
        $mk = fn (string $disp): Request => new Request(
            'PUT',
            '/v2/up',
            [],
            ['content-type' => 'multipart/form-data; boundary=b'],
            "--b\r\nContent-Disposition: form-data; name=\"file\"$disp\r\n\r\nDATA\r\n--b--\r\n",
            [],
            '127.0.0.1',
            '01HZZZZZZZZZZZZZZZZZZZZZZZ'
        );
        $star = $mw->requestHash($mk("; filename*=UTF-8''x.png"));
        $this->assertSame($mw->requestHash($mk('; filename="y.png"')), $star, 'a file either way');
        $this->assertNotSame($mw->requestHash($mk('')), $star, 'a plain field is not a file');
    }

    public function testPostAndPutOfTheSameContentHashAlikeApartFromTheMethod(): void
    {
        $mw = new Idempotency();
        $put = $mw->requestHash(self::raw('b1', ['x' => '1'], 'PNGDATA', 'POST'));
        $post = $mw->requestHash(self::post(['file' => $this->file('PNGDATA')], ['x' => '1']));
        $this->assertSame($put, $post);
    }

    public function testUnparsableRawBodyFallsBackToItsBytes(): void
    {
        $mw = new Idempotency();
        $mk = fn (string $raw): Request => new Request('PUT', '/v2/up', [], ['content-type' => 'multipart/form-data; boundary=x'], $raw, [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
        $this->assertNotSame($mw->requestHash($mk('--x broken 1')), $mw->requestHash($mk('--x broken 2')));
        $this->assertSame($mw->requestHash($mk('--x broken 1')), $mw->requestHash($mk('--x broken 1')));
    }

    public function testJsonHashUnchanged(): void
    {
        $r = new Request('POST', '/v2/things', [], ['content-type' => 'application/json'], '{"b":1,"a":2}', [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
        $r->input = ['query' => [], 'body' => ['b' => 1, 'a' => 2]];
        // CL-IDEM: the same canonical text as before, now signed with ORK_API_IDEMPOTENCY_SECRET instead of a bare SHA-256
        $this->assertSame("POST\n/v2/things\n" . '{"a":2,"b":1}', (new Idempotency())->hashInput($r));
        $this->assertSame(hash_hmac('sha256', "POST\n/v2/things\n" . '{"a":2,"b":1}', ORK_API_IDEMPOTENCY_SECRET), (new Idempotency())->requestHash($r));
    }
}
