<?php

declare(strict_types=1);

/** F-24.1: /v2, /v2/ping and /v2/openapi.json through the real kernel. */
final class MetaTest extends ApiTestCase
{
    private ?ApiFactsFixture $fx = null;

    protected function tearDown(): void
    {
        if ($this->fx !== null) {
            $this->fx->cleanup();
            $this->fx = null;
        }
        parent::tearDown();
    }

    private function player(): int
    {
        $this->fx ??= new ApiFactsFixture($this->pdo);
        return $this->fx->player();
    }

    public function testRootIsPublicAndCacheable(): void
    {
        $r = $this->call('GET', '/v2');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'));
        $this->assertMatchesSchema($r, 'ApiRoot');
        $this->assertSame('/api/v2/openapi.json', $this->json($r)['data']['openapi_url']);
        $this->assertNotSame('', $this->header($r, 'ETag'));
        $this->assertSame(304, $this->call('GET', '/v2', ['headers' => ['If-None-Match' => $this->header($r, 'ETag')]])->status);
        $this->assertSame(404, $this->call('GET', '/v2/')->status, 'a trailing slash is a different path');
    }

    public function testPingIsPublicNeverCachedAndTouchesNoActor(): void
    {
        $r = $this->call('GET', '/v2/ping');
        $this->assertSame(200, $r->status);
        $this->assertSame('no-store', $this->header($r, 'Cache-Control'));
        $this->assertSame('ok', $this->json($r)['data']['status']);
        $this->assertMatchesSchema($r, 'Ping');
        // a key helps nothing and hurts nothing
        $this->assertSame(200, $this->call('GET', '/v2/ping', ['key' => []])->status);
    }

    public function testOpenApiNeedsKeyAndBearer(): void
    {
        $this->assertProblem($this->call('GET', '/v2/openapi.json'), 401, 'key_required');
        $this->assertProblem($this->call('GET', '/v2/openapi.json', ['key' => ['scopes' => ['account']]]), 401, 'actor_required');
    }

    public function testOpenApiWrongScope(): void
    {
        $this->assertProblem($this->call('GET', '/v2/openapi.json', ['key' => ['scopes' => ['players:read']], 'actor' => $this->player()]), 403, 'insufficient_scope');
    }

    public function testOpenApiStreamsTheCommittedFileWithEtagAndNoindex(): void
    {
        $file = dirname(__DIR__, 4) . '/orkservice/Api/spec/openapi.v2.json';
        if (!is_file($file)) {
            $this->markTestSkipped('spec not built (php tools/api-spec/build.php)');
        }
        $opts = ['key' => ['scopes' => ['account']], 'actor' => $this->player()];
        $r = $this->call('GET', '/v2/openapi.json', $opts);
        $this->assertSame(200, $r->status);
        $this->assertSame('noindex', $this->header($r, 'X-Robots-Tag'));
        $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
        $this->assertStringNotContainsString('public', $this->header($r, 'Cache-Control'));
        $this->assertSame('application/vnd.oai.openapi+json', $this->header($r, 'Content-Type'));
        ob_start();
        ($r->emit)();
        $this->assertSame(file_get_contents($file), ob_get_clean());
        $etag = $this->header($r, 'ETag');
        $this->assertMatchesRegularExpression('/^"[0-9a-f]{64}"$/', $etag);

        $again = $this->call('GET', '/v2/openapi.json', $opts + ['headers' => ['If-None-Match' => $etag]]);
        $this->assertSame(304, $again->status);
        $this->assertSame($etag, $this->header($again, 'ETag'));
    }
}
