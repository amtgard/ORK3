<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel;

use Ork\Api\Kernel\Multipart;
use Ork\Api\Kernel\Problem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The strict RFC 7578 parser behind PUT/PATCH uploads (W-00.1, P3-02). */
final class MultipartTest extends TestCase
{
    private const CT = 'multipart/form-data; boundary=XyZ123';

    private static function part(string $headers, string $body): string
    {
        return "--XyZ123\r\n" . $headers . "\r\n\r\n" . $body . "\r\n";
    }

    private static function close(): string
    {
        return "--XyZ123--\r\n";
    }

    private function expectProblem(int $status, callable $fn): Problem
    {
        try {
            $fn();
        } catch (Problem $p) {
            $this->assertSame($status, $p->status, (string) $p->detail);
            return $p;
        }
        $this->fail('expected a ' . $status . ' Problem');
    }

    public function testParsesFieldsAndFile(): void
    {
        $bin = "\x89PNG\r\n\x1a\n\0\0--XyZ123 not a delimiter\r\n-- also not";
        $body = self::part('Content-Disposition: form-data; name="waivered"', '1')
            . self::part("Content-Disposition: form-data; name=\"file\"; filename=\"a b.png\"\r\nContent-Type: image/png", $bin)
            . self::close();
        $parts = Multipart::parse(self::CT, $body);
        $this->assertCount(2, $parts);
        $this->assertSame(['name' => 'waivered', 'is_file' => false, 'filename' => null, 'type' => null, 'body' => '1'], $parts[0]);
        $this->assertSame('file', $parts[1]['name']);
        $this->assertTrue($parts[1]['is_file']);
        $this->assertSame('a b.png', $parts[1]['filename']);
        $this->assertSame('image/png', $parts[1]['type']);
        $this->assertSame($bin, $parts[1]['body']);
    }

    public function testQuotedBoundaryCaseInsensitiveNamesAndNoTrailingCrlf(): void
    {
        $ct = 'Multipart/Form-Data; charset=utf-8; BOUNDARY="a\'()+_,-./:=? b"';
        $body = "--a'()+_,-./:=? b\r\ncontent-disposition: FORM-DATA; NAME=x\r\n\r\nv\r\n--a'()+_,-./:=? b--";
        $parts = Multipart::parse($ct, $body);
        $this->assertSame('x', $parts[0]['name']);
        $this->assertSame('v', $parts[0]['body']);
    }

    public function testFilenameStarMarksAFilePartAndIsNeverDecoded(): void
    {
        // .NET MultipartFormDataContent sends both parameters
        $both = Multipart::parse(self::CT, self::part("Content-Disposition: form-data; name=file; filename=a.png; filename*=utf-8''%E2%82%AC.png", 'B') . self::close());
        $this->assertTrue($both[0]['is_file']);
        $this->assertSame('a.png', $both[0]['filename']);
        $star = Multipart::parse(self::CT, self::part("Content-Disposition: form-data; name=\"file\"; filename*=UTF-8''a.png", 'B') . self::close());
        $this->assertTrue($star[0]['is_file']);
        $this->assertNull($star[0]['filename']);
        $this->assertSame('B', $star[0]['body']);
        $plain = Multipart::parse(self::CT, self::part('Content-Disposition: form-data; name="file"', 'B') . self::close());
        $this->assertFalse($plain[0]['is_file']);
    }

    public function testEmptyBodyPartAndZeroParts(): void
    {
        $this->assertSame([], Multipart::parse(self::CT, "--XyZ123--\r\n"));
        $parts = Multipart::parse(self::CT, self::part('Content-Disposition: form-data; name="e"', '') . self::close());
        $this->assertSame('', $parts[0]['body']);
    }

    public function testUnknownPartHeadersAreIgnoredButCounted(): void
    {
        $parts = Multipart::parse(self::CT, self::part("Content-Disposition: form-data; name=\"x\"\r\nX-Other: 1", 'v') . self::close());
        $this->assertSame('v', $parts[0]['body']);
        $many = "Content-Disposition: form-data; name=\"x\"" . str_repeat("\r\nX-A: 1", Multipart::MAX_HEADERS_PER_PART);
        $this->expectProblem(400, fn () => Multipart::parse(self::CT, self::part($many, 'v') . self::close()));
    }

    /** @return array<string, array{0:string, 1:string, 2:int}> content type, body, status */
    public static function hostile(): array
    {
        $ok = "--XyZ123\r\nContent-Disposition: form-data; name=\"x\"\r\n\r\nv\r\n";
        $cd = 'Content-Disposition: form-data; name="x"';
        return [
            'not multipart' => ['application/json', '{}', 415],
            'mixed not form-data' => ['multipart/mixed; boundary=XyZ123', $ok . "--XyZ123--", 415],
            'no boundary' => ['multipart/form-data', $ok . "--XyZ123--", 400],
            'empty boundary' => ['multipart/form-data; boundary=""', "--\r\n", 400],
            'boundary too long' => ['multipart/form-data; boundary=' . str_repeat('a', 71), '', 400],
            'boundary bad char' => ['multipart/form-data; boundary=ab<c', '', 400],
            'boundary ends in space' => ['multipart/form-data; boundary="ab "', '', 400],
            'two boundaries' => ['multipart/form-data; boundary=a; boundary=b', '', 400],
            'boundary with CRLF' => ["multipart/form-data; boundary=\"a\r\nb\"", '', 400],
            'empty body' => [self::CT, '', 400],
            'preamble' => [self::CT, "junk\r\n" . $ok . "--XyZ123--", 400],
            'wrong boundary' => [self::CT, "--Other\r\n$cd\r\n\r\nv\r\n--Other--", 400],
            'unterminated' => [self::CT, $ok, 400],
            'unterminated mid part' => [self::CT, "--XyZ123\r\n$cd\r\n\r\nvvvvvvvv", 400],
            'delimiter followed by garbage' => [self::CT, "--XyZ123\r\n$cd\r\n\r\nv\r\n--XyZ123zz\r\n$cd\r\n\r\nw\r\n--XyZ123--", 400],
            'transport padding' => [self::CT, "--XyZ123  \r\n$cd\r\n\r\nv\r\n--XyZ123--", 400],
            'epilogue' => [self::CT, $ok . "--XyZ123--\r\nsmuggled", 400],
            'no headers' => [self::CT, "--XyZ123\r\n\r\nv\r\n--XyZ123--", 400],
            'no header terminator' => [self::CT, "--XyZ123\r\n$cd\r\nv\r\n--XyZ123--", 400],
            'header line too long' => [self::CT, "--XyZ123\r\n$cd; filename=\"" . str_repeat('a', 1100) . "\"\r\n\r\nv\r\n--XyZ123--", 400],
            'folded header' => [self::CT, "--XyZ123\r\n$cd\r\n continued\r\n\r\nv\r\n--XyZ123--", 400],
            'bare LF in header' => [self::CT, "--XyZ123\r\n$cd\nContent-Type: text/plain\r\n\r\nv\r\n--XyZ123--", 400],
            'bare CR in header' => [self::CT, "--XyZ123\r\n$cd\rX: y\r\n\r\nv\r\n--XyZ123--", 400],
            'NUL in header' => [self::CT, "--XyZ123\r\nContent-Disposition: form-data; name=\"x\0y\"\r\n\r\nv\r\n--XyZ123--", 400],
            'no colon' => [self::CT, "--XyZ123\r\n$cd\r\nBogus header\r\n\r\nv\r\n--XyZ123--", 400],
            'missing disposition' => [self::CT, "--XyZ123\r\nContent-Type: text/plain\r\n\r\nv\r\n--XyZ123--", 400],
            'duplicate disposition' => [self::CT, "--XyZ123\r\n$cd\r\n$cd\r\n\r\nv\r\n--XyZ123--", 400],
            'attachment disposition' => [self::CT, "--XyZ123\r\nContent-Disposition: attachment; name=\"x\"\r\n\r\nv\r\n--XyZ123--", 400],
            'no name' => [self::CT, "--XyZ123\r\nContent-Disposition: form-data; filename=\"a\"\r\n\r\nv\r\n--XyZ123--", 400],
            'empty name' => [self::CT, "--XyZ123\r\nContent-Disposition: form-data; name=\"\"\r\n\r\nv\r\n--XyZ123--", 400],
            'odd name' => [self::CT, "--XyZ123\r\nContent-Disposition: form-data; name=\"<script>\"\r\n\r\nv\r\n--XyZ123--", 400],
            'duplicate param' => [self::CT, "--XyZ123\r\nContent-Disposition: form-data; name=\"x\"; name=\"y\"\r\n\r\nv\r\n--XyZ123--", 400],
            'unbalanced quote' => [self::CT, "--XyZ123\r\nContent-Disposition: form-data; name=\"x\r\n\r\nv\r\n--XyZ123--", 400],
            'duplicate name' => [self::CT, $ok . $ok . "--XyZ123--", 400],
            'nested multipart' => [self::CT, "--XyZ123\r\n$cd\r\nContent-Type: multipart/mixed; boundary=inner\r\n\r\n--inner\r\n\r\nx\r\n--inner--\r\n--XyZ123--", 415],
            'base64 transfer encoding' => [self::CT, "--XyZ123\r\n$cd\r\nContent-Transfer-Encoding: base64\r\n\r\ndg==\r\n--XyZ123--", 415],
        ];
    }

    #[DataProvider('hostile')]
    public function testHostileBodiesAreRefused(string $ct, string $body, int $status): void
    {
        $this->expectProblem($status, fn () => Multipart::parse($ct, $body));
    }

    public function testTooManyPartsIsRefusedBeforeTheyAreRead(): void
    {
        $body = '';
        for ($i = 0; $i < Multipart::MAX_PARTS; $i++) {
            $body .= self::part('Content-Disposition: form-data; name="f' . $i . '"', 'v');
        }
        $this->assertCount(Multipart::MAX_PARTS, Multipart::parse(self::CT, $body . self::close()));
        $p = $this->expectProblem(400, fn () => Multipart::parse(self::CT, $body . self::part('Content-Disposition: form-data; name="f9"', 'v') . self::close()));
        $this->assertStringContainsString((string) Multipart::MAX_PARTS, (string) $p->detail);
    }

    public function testHugePartWithoutHeaderTerminatorIsBounded(): void
    {
        $body = "--XyZ123\r\nContent-Disposition: form-data; name=\"x\"" . str_repeat('A', 2_000_000) . "\r\n--XyZ123--";
        $this->expectProblem(400, fn () => Multipart::parse(self::CT, $body));
    }

    public function testNeverEchoesClientText(): void
    {
        $p = $this->expectProblem(400, fn () => Multipart::parse(self::CT, "--XyZ123\r\nContent-Disposition: form-data; name=\"<img src=x>\"\r\n\r\nv\r\n--XyZ123--"));
        $this->assertStringNotContainsString('<img', (string) $p->detail);
        $this->assertSame([], $p->errors);
    }

    public function testRandomMutationsOnlyEverRaiseProblems(): void
    {
        $base = self::part('Content-Disposition: form-data; name="a"', 'one')
            . self::part("Content-Disposition: form-data; name=\"file\"; filename=\"x\"\r\nContent-Type: image/png", random_bytes(64))
            . self::close();
        mt_srand(7303);
        for ($i = 0; $i < 3000; $i++) {
            $m = $base;
            $n = mt_rand(1, 4);
            for ($j = 0; $j < $n; $j++) {
                $pos = mt_rand(0, strlen($m) - 1);
                switch (mt_rand(0, 3)) {
                    case 0:
                        $m[$pos] = chr(mt_rand(0, 255));
                        break;
                    case 1:
                        $m = substr($m, 0, $pos) . substr($m, $pos + 1);
                        break;
                    case 2:
                        $m = substr($m, 0, $pos) . ["\r", "\n", "\r\n", '--', '"', ';', "\0"][mt_rand(0, 6)] . substr($m, $pos);
                        break;
                    default:
                        $m = substr($m, 0, $pos);
                }
                if ($m === '') {
                    $m = '-';
                }
            }
            try {
                $parts = Multipart::parse(self::CT, $m);
                $this->assertLessThanOrEqual(Multipart::MAX_PARTS, count($parts));
                foreach ($parts as $p) {
                    $this->assertMatchesRegularExpression(Multipart::NAME_PATTERN, $p['name']);
                }
            } catch (Problem $p) {
                $this->assertContains($p->status, [400, 415]);
            }
        }
    }
}
