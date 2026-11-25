<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel;

use Ork\Api\Kernel\Response;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function testJsonEncodingFlags(): void
    {
        $r = Response::json(['a' => 'é/b', 'n' => '12', 'f' => 1.5], 201, ['X-A' => '1']);
        $this->assertSame('{"a":"é/b","n":"12","f":1.5}', $r->body);
        $this->assertSame(201, $r->status);
        $this->assertSame('application/json; charset=utf-8', $r->headers['Content-Type']);
        $this->assertSame('1', $r->headers['X-A']);
    }

    public function testJsonThrowsOnUnencodable(): void
    {
        $this->expectException(\JsonException::class);
        Response::json(["bad" => "\xB1\x31"]);
    }

    public function testNoContentAndWithHeaderCopies(): void
    {
        $r = Response::noContent(['ETag' => 'x']);
        $this->assertSame(204, $r->status);
        $this->assertNull($r->body);
        $r2 = $r->withHeader('etag', 'y');
        $this->assertSame('x', $r->headers['ETag']);
        $this->assertSame(['etag' => 'y'], $r2->headers);
    }

    public function testStream(): void
    {
        $r = Response::stream('text/csv', static function (): void {
            echo 'a,b';
        });
        $this->assertSame('text/csv', $r->headers['Content-Type']);
        $this->assertNull($r->body);
        $this->assertIsCallable($r->emit);
    }
}
