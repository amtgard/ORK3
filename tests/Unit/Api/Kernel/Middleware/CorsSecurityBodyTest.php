<?php

declare(strict_types=1);

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Middleware\BodyCap;
use Ork\Api\Kernel\Middleware\BodyLimits;
use Ork\Api\Kernel\Middleware\Cors;
use Ork\Api\Kernel\Middleware\SecurityHeaders;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use PHPUnit\Framework\TestCase;

final class CorsSecurityBodyTest extends TestCase
{
    private function req(array $headers = [], string $body = '', ?Principal $p = null, array $files = [], string $method = 'POST'): Request
    {
        $r = new Request($method, '/v2/x', [], $headers, $body, $files, '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
        $r->principal = $p;
        return $r;
    }

    private function principal(?array $key): Principal
    {
        return new Principal($key, 0, 'none', null, []);
    }

    private function through(object $mw, Request $r, ?Response $resp = null): Response
    {
        $resp ??= new Response(200, [], '{}');
        return $mw->handle($r, static fn () => $resp);
    }

    private function header(Response $r, string $name): ?string
    {
        foreach ($r->headers as $k => $v) {
            if (strcasecmp((string) $k, $name) === 0) {
                return (string) $v;
            }
        }
        return null;
    }

    private function noCredentials(Response $r): void
    {
        $this->assertNull($this->header($r, 'Access-Control-Allow-Credentials'));
    }

    public function testKeylessWildcard(): void
    {
        $r = $this->through(new Cors(), $this->req(['origin' => 'https://a.example'], '', $this->principal(null), [], 'GET'));
        $this->assertSame('*', $this->header($r, 'Access-Control-Allow-Origin'));
        $this->assertNotNull($this->header($r, 'Access-Control-Expose-Headers'));
        $this->noCredentials($r);
    }

    public function testPublishableMatchingOriginEchoed(): void
    {
        $key = ['key_type' => 'publishable', 'allowed_origins' => '["https://a.example","https://b.example"]'];
        $r = $this->through(new Cors(), $this->req(['origin' => 'https://b.example'], '', $this->principal($key)));
        $this->assertSame('https://b.example', $this->header($r, 'Access-Control-Allow-Origin'));
        $this->assertStringContainsString('Origin', (string) $this->header($r, 'Vary'));
        $this->noCredentials($r);
    }

    public function testPublishableNonMatchingOriginGetsNoHeader(): void
    {
        $key = ['key_type' => 'publishable', 'allowed_origins' => ['https://a.example']];
        $r = $this->through(new Cors(), $this->req(['origin' => 'https://evil.example'], '', $this->principal($key)));
        $this->assertNull($this->header($r, 'Access-Control-Allow-Origin'));
        $this->noCredentials($r);
    }

    public function testPublishableWithoutAllowListIsWildcard(): void
    {
        $key = ['key_type' => 'publishable', 'allowed_origins' => '[]'];
        $r = $this->through(new Cors(), $this->req(['origin' => 'https://x.example'], '', $this->principal($key)));
        $this->assertSame('*', $this->header($r, 'Access-Control-Allow-Origin'));
    }

    public function testSecretKeyGetsNoHeader(): void
    {
        $key = ['key_type' => 'secret', 'allowed_origins' => '[]'];
        $r = $this->through(new Cors(), $this->req(['origin' => 'https://a.example'], '', $this->principal($key)));
        $this->assertNull($this->header($r, 'Access-Control-Allow-Origin'));
        $this->noCredentials($r);
    }

    public function testCredentialedRequestWithoutPrincipalGetsNoHeader(): void
    {
        $r = $this->through(new Cors(), $this->req(['x-ork-key' => 'ork_sk_x']));
        $this->assertNull($this->header($r, 'Access-Control-Allow-Origin'));
        $r = $this->through(new Cors(), $this->req());
        $this->assertSame('*', $this->header($r, 'Access-Control-Allow-Origin'));
    }

    public function testHeadersOnProblemResponseAndHsts(): void
    {
        $problem = new Response(404, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store'], '{}');
        $mw = new SecurityHeaders();
        $r = $this->through($mw, $this->req(), $problem);
        $this->assertSame('max-age=31536000', $this->header($r, 'Strict-Transport-Security'));
        $this->assertSame('nosniff', $this->header($r, 'X-Content-Type-Options'));
        $this->assertSame('no-referrer', $this->header($r, 'Referrer-Policy'));
        $this->assertSame("default-src 'none'; frame-ancestors 'none'", $this->header($r, 'Content-Security-Policy'));
        $this->assertSame('no-store', $this->header($r, 'Cache-Control'));

        // Stacked as in 3.10: SecurityHeaders outside Cors, over a problem.
        $stack = static fn (Request $q) => (new SecurityHeaders())->handle($q, static fn (Request $q2) => (new Cors())->handle($q2, static fn () => new Response(403, [], '{}')));
        $r = $stack($this->req(['origin' => 'https://a.example'], '', $this->principal(['key_type' => 'secret'])));
        $this->assertSame('max-age=31536000', $this->header($r, 'Strict-Transport-Security'));
        $this->assertNull($this->header($r, 'Access-Control-Allow-Origin'));
        $this->noCredentials($r);
    }

    public function testPreflight(): void
    {
        $p = Cors::preflightResponse();
        $this->assertSame(204, $p['status']);
        $this->assertSame('*', $p['headers']['Access-Control-Allow-Origin']);
        $this->assertSame('GET, POST, PUT, PATCH, DELETE, OPTIONS', $p['headers']['Access-Control-Allow-Methods']);
        $this->assertStringContainsString('Idempotency-Key', $p['headers']['Access-Control-Allow-Headers']);
        $this->assertArrayNotHasKey('Access-Control-Allow-Credentials', $p['headers']);
    }

    public function testPreflightRunsWithOnlyAutoloadLoaded(): void
    {
        $script = tempnam(sys_get_temp_dir(), 'pf') . '.php';
        file_put_contents($script, '<?php
require ' . var_export(ORK3_ROOT . '/orkservice/Api/autoload.php', true) . ';
Ork\Api\Kernel\Middleware\Cors::preflight();
$bad = [];
foreach (get_included_files() as $f) {
    if (preg_match("#/(startup|bootstrap)\.php$#", $f)) { $bad[] = $f; }
}
echo json_encode(["code" => http_response_code(), "bad" => $bad, "ork3" => class_exists("Ork3", false)]);
');
        $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1');
        @unlink($script);
        $this->assertSame('{"code":204,"bad":[],"ork3":false}', trim((string) $out));
    }

    public function testSevenMiBBodyIs413BeforeRouting(): void
    {
        $reached = false;
        $r = $this->req(['content-type' => 'application/json'], str_repeat('a', 7 * 1024 * 1024));
        try {
            (new BodyCap())->handle($r, static function () use (&$reached) {
                $reached = true;
                return new Response(200);
            });
            $this->fail('expected Problem');
        } catch (Problem $e) {
            $this->assertSame(413, $e->status);
            $this->assertSame('payload_too_large', $e->errorCode);
        }
        $this->assertFalse($reached);
    }

    public function testBodyCapContentTypes(): void
    {
        $cap = new BodyCap();
        $ok = static fn () => new Response(200);
        $this->assertSame(200, $cap->handle($this->req(['content-type' => 'application/json; charset=utf-8'], '{}'), $ok)->status);
        $this->assertSame(200, $cap->handle($this->req(['content-type' => 'multipart/form-data; boundary=x'], '', null, ['f' => ['name' => 'a']]), $ok)->status);
        $this->assertSame(200, $cap->handle($this->req([], '', null, [], 'GET'), $ok)->status);
        foreach (['text/plain', 'application/x-www-form-urlencoded', ''] as $type) {
            try {
                $cap->handle($this->req($type === '' ? [] : ['content-type' => $type], 'x=1'), $ok);
                $this->fail('expected 415 for ' . $type);
            } catch (Problem $e) {
                $this->assertSame(415, $e->status);
            }
        }
    }

    private function route(int $max = 65536, array $types = ['application/json']): array
    {
        return ['max_body' => $max, 'body_types' => $types];
    }

    private function limits(Request $r): Request
    {
        $seen = null;
        (new BodyLimits())->handle($r, static function (Request $q) use (&$seen) {
            $seen = $q;
            return new Response(200);
        });
        return $seen;
    }

    public function test70KiBBodyOn64KiBRouteIs413(): void
    {
        $r = $this->req(['content-type' => 'application/json'], '"' . str_repeat('a', 70 * 1024) . '"');
        $r->route = $this->route();
        $this->expectException(Problem::class);
        $this->expectExceptionMessage('Payload too large');
        $this->limits($r);
    }

    public function testRoutePolicyOverridesMax(): void
    {
        $r = $this->req(['content-type' => 'application/json'], '"' . str_repeat('a', 70 * 1024) . '"');
        $r->route = $this->route(128 * 1024);
        $this->assertIsString($this->limits($r)->body);
    }

    public function testJsonParsedAndMalformedIs400(): void
    {
        $r = $this->req(['content-type' => 'application/json'], '{"a":[1,2],"b":{"c":"d"}}');
        $r->route = $this->route();
        $this->assertSame(['a' => [1, 2], 'b' => ['c' => 'd']], $this->limits($r)->body);

        foreach (['{bad', str_repeat('[', 40) . str_repeat(']', 40)] as $raw) {
            $r = $this->req(['content-type' => 'application/json'], $raw);
            $r->route = $this->route();
            try {
                $this->limits($r);
                $this->fail('expected 400');
            } catch (Problem $e) {
                $this->assertSame(400, $e->status);
                $this->assertSame('bad_request', $e->errorCode);
            }
        }
    }

    public function testMultipartPostWithoutFilesIsStillABody(): void
    {
        // PHP parsed the POST, so rawBody is '': fields alone, or a zero-part body, must still meet the route's types
        $mp = ['content-type' => 'multipart/form-data; boundary=x'];
        $fieldsOnly = new Request('POST', '/v2/x', [], $mp, '', [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ', ['a' => '1']);
        $zeroParts = new Request('POST', '/v2/x', [], $mp + ['content-length' => '7'], '', [], '127.0.0.1', '01HZZZZZZZZZZZZZZZZZZZZZZZ');
        foreach (['fields only' => $fieldsOnly, 'zero parts' => $zeroParts] as $what => $r) {
            $r->route = $this->route();
            try {
                $this->limits($r);
                $this->fail('expected 415 for ' . $what);
            } catch (Problem $e) {
                $this->assertSame(415, $e->status, $what);
            }
        }
        // the same requests pass a route that declares multipart
        $fieldsOnly->route = $this->route(65536, ['multipart/form-data']);
        $this->assertSame(['a' => '1'], $this->limits($fieldsOnly)->form);
    }

    public function testBodyTypesEnforcedAndMultipartOnlyWhereDeclared(): void
    {
        $files = ['avatar' => ['name' => 'a.png', 'tmp_name' => '/tmp/x', 'size' => 3, 'error' => 0, 'type' => 'image/png']];
        $mp = ['content-type' => 'multipart/form-data; boundary=x'];

        $r = $this->req($mp, '', null, $files);
        $r->route = $this->route(2097152, ['multipart/form-data']);
        $this->assertSame($files, $this->limits($r)->files);

        $r = $this->req($mp, '', null, $files);
        $r->route = $this->route();
        try {
            $this->limits($r);
            $this->fail('expected 415');
        } catch (Problem $e) {
            $this->assertSame(415, $e->status);
        }

        $r = $this->req(['content-type' => 'application/json'], '{}');
        $r->route = $this->route(65536, []);
        try {
            $this->limits($r);
            $this->fail('expected 415');
        } catch (Problem $e) {
            $this->assertSame(415, $e->status);
        }

        $r = $this->req([], '', null, [], 'GET');
        $r->route = $this->route(65536, []);
        $this->assertNull($this->limits($r)->body);
    }
}
