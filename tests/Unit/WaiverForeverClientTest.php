<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'waiver/WaiverForeverClient.php';
require_once dirname(__DIR__) . '/Support/FakeWaiverTransport.php';

/** WaiverForeverClient against FakeWaiverTransport and the docs-derived fixtures; no sockets. */
final class WaiverForeverClientTest extends TestCase
{
    private const BASE = 'https://api.waiverforever.com/openapi/v1/';
    private const KEY = 'sekret-key-123';

    protected function setUp(): void
    {
        WaiverForeverClient::resetThrottle();
    }

    private function fx(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/fixtures/waiverforever/' . $name);
    }

    private function client(FakeWaiverTransport $t, string $key = self::KEY, string $base = WaiverForeverClient::DEFAULT_BASE_URL): WaiverForeverClient
    {
        return new WaiverForeverClient($key, $t, $base);
    }

    public function testUserInfoRequestLineAndHeaders(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE . 'auth/userInfo', 200, $this->fx('userinfo.json'));
        $this->assertSame('demo@example.com', $this->client($t)->userInfo()['username']);
        $r = $t->requests[0];
        $this->assertSame('GET', $r['method']);
        $this->assertSame(self::BASE . 'auth/userInfo', $r['url']);
        $this->assertSame(['X-API-Key: ' . self::KEY, 'Accept: application/json'], $r['headers']);
        $this->assertNull($r['body']);
    }

    public function testTemplates(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE . 'templates', 200, $this->fx('templates.json'));
        $list = $this->client($t)->templates();
        $this->assertCount(2, $list);
        $this->assertSame('oBrbmWnp7X1446531274', $list[0]['id']);
        $this->assertTrue($list[1]['disabled']);
    }

    public function testRequestWaiverUrlOmitsPendingEnabled(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE . 'template/oBrbmWnp7X1446531274/requestWaiver', 200, $this->fx('request_waiver.json'));
        $d = $this->client($t)->requestWaiver('oBrbmWnp7X1446531274', 86400);
        $this->assertSame(self::BASE . 'template/oBrbmWnp7X1446531274/requestWaiver?ttl=86400', $t->requests[0]['url']);
        $this->assertSame('D6RkEV1yUK1512568456', $d['tracking_id']);
        $this->assertSame('https://app.waiverforever.com/pending/D6RkEV1yUK1512568456', $d['request_waiver_url']);
    }

    public function testWaiverAcceptsBareAndEnvelopedBodies(): void
    {
        $t = (new FakeWaiverTransport())
            ->queue('GET', self::BASE . 'waiver/zZ613txA741510127626', 200, $this->fx('waiver.json'))
            ->queue('GET', self::BASE . 'waiver/zZ613txA741510127626', 200, $this->fx('waiver_enveloped.json'));
        $c = $this->client($t);
        $bare = $c->waiver('zZ613txA741510127626');
        $env = $c->waiver('zZ613txA741510127626');
        $this->assertSame('zZ613txA741510127626', $bare['id']);
        $this->assertSame('approved', $bare['status']);
        $this->assertSame($bare['id'], $env['id']);
        $this->assertSame($bare['signed_at'], $env['signed_at']);
        $this->assertIsArray($env['data']);   // the bare waiver's own field list, not the envelope
    }

    public function testWaiverByTrackingNullCases(): void
    {
        $t = (new FakeWaiverTransport())
            ->queue('GET', self::BASE . 'waiver/tracking/', 404, '{"result":false,"msg":"not found"}')
            ->queue('GET', self::BASE . 'waiver/tracking/', 200, '{"result":false,"msg":"not signed yet"}')
            ->queue('GET', self::BASE . 'waiver/tracking/', 200, '{"result":true,"msg":"success","data":{}}')
            ->queue('GET', self::BASE . 'waiver/tracking/', 200, $this->fx('waiver.json'));
        $c = $this->client($t);
        $this->assertNull($c->waiverByTracking('trk1'));
        $this->assertNull($c->waiverByTracking('trk2'));
        $this->assertNull($c->waiverByTracking('trk3'));
        $w = $c->waiverByTracking('D6RkEV1yUK1512568456');
        $this->assertSame('zZ613txA741510127626', $w['id']);
        $this->assertSame(self::BASE . 'waiver/tracking/D6RkEV1yUK1512568456', $t->requests[3]['url']);
    }

    public function testWaiverByTracking500Throws(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE . 'waiver/tracking/', 500, '{}');
        $this->expectException(WaiverForeverException::class);
        $this->client($t)->waiverByTracking('abc');
    }

    public function testSearchPostsJsonAndReadsPaging(): void
    {
        $t = (new FakeWaiverTransport())->queue('POST', self::BASE . 'waiver/search', 200, $this->fx('search_page1.json'));
        $body = ['start_timestamp' => 1700000000, 'template_ids' => ['oBrbmWnp7X1446531274'], 'page' => 1, 'per_page' => 100];
        $r = $this->client($t)->search($body);
        $this->assertCount(2, $r['waivers']);
        $this->assertSame([100, 1, 150], [$r['per_page'], $r['page'], $r['total']]);
        $req = $t->requests[0];
        $this->assertSame($body, json_decode((string) $req['body'], true));
        $this->assertContains('Content-Type: application/json', $req['headers']);
    }

    public function testWebhookCalls(): void
    {
        $t = (new FakeWaiverTransport())
            ->queue('GET', self::BASE . 'webhooks/', 200, $this->fx('webhooks.json'))
            ->queue('POST', self::BASE . 'webhooks/', 200, $this->fx('subscribe_with_secret.json'))
            ->queue('DELETE', self::BASE . 'webhooks/sub_new_1/', 200, '{"result":true,"msg":"success"}');
        $c = $this->client($t);
        $this->assertCount(1, $c->webhooks());
        $s = $c->subscribe('new_waiver_accepted', 'https://ork.example.org/hook', 'oBrbmWnp7X1446531274');
        $this->assertSame('sub_new_1', $s['id']);
        $this->assertSame('whsec_exampleSecretKey123', $s['secret_key']);
        $this->assertSame(
            ['event' => 'new_waiver_accepted', 'target_url' => 'https://ork.example.org/hook', 'template_id' => 'oBrbmWnp7X1446531274'],
            json_decode((string) $t->requests[1]['body'], true)
        );
        $c->unsubscribe('sub_new_1');
        $this->assertSame('DELETE', $t->requests[2]['method']);
        $this->assertSame(0, $t->pending());
    }

    public function testErrorsAreFriendlyAndKeyFree(): void
    {
        $cases = [
            [403, '{"result":false,"msg":"bad key ' . self::KEY . '"}', 0, null, 403],
            [404, '{"result":false,"msg":"Template not found"}', 0, null, 404],
            [429, '{}', 0, 17, 429],
            [503, 'oops ' . self::KEY, 0, null, 503],
        ];
        foreach ($cases as [$status, $body, , $retry, $expect]) {
            $t = (new FakeWaiverTransport())->queue('GET', self::BASE, $status, $body, $retry !== null ? ['Retry-After' => (string) $retry] : []);
            try {
                $this->client($t, self::KEY . $status)->userInfo();
                $this->fail('expected an exception');
            } catch (WaiverForeverException $e) {
                $this->assertSame($expect, $e->httpStatus);
                $this->assertSame($retry, $e->retryAfter);
                $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            }
        }
    }

    public function testResultFalseOn200Throws(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE, 200, '{"result":false,"msg":"nope"}');
        $this->expectException(WaiverForeverException::class);
        $this->expectExceptionMessage('nope');
        $this->client($t)->templates();
    }

    public function testTransportErrorAndInvalidJson(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE, 0, '', [], 'Could not resolve host with ' . self::KEY);
        try {
            $this->client($t)->userInfo();
            $this->fail();
        } catch (WaiverForeverException $e) {
            $this->assertSame(0, $e->httpStatus);
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
        }
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE, 200, '<html>');
        $this->expectException(WaiverForeverException::class);
        $this->client($t)->userInfo();
    }

    public function testBaseUrlGuard(): void
    {
        foreach (['https://api.waiverforever.com', 'https://waiverforever.com', 'https://eu.waiverforever.com/'] as $ok) {
            $this->assertTrue(WaiverForeverClient::isAllowedBaseUrl($ok), $ok);
        }
        foreach (['http://api.waiverforever.com', 'https://evilwaiverforever.com', 'https://waiverforever.com.evil.test', 'https://api.waiverforever.com:8443',
            'https://u:p@api.waiverforever.com', 'https://api.waiverforever.com/x', 'https://api.waiverforever.com/?a=1', 'https://api.waiverforever.com/#f', '', 'ftp://waiverforever.com'] as $bad) {
            $this->assertFalse(WaiverForeverClient::isAllowedBaseUrl($bad), $bad);
        }
        $this->assertTrue(WaiverForeverClient::isWaiverForeverUrl('https://app.waiverforever.com/pending/abc'));
        $this->assertFalse(WaiverForeverClient::isWaiverForeverUrl('https://app.waiverforever.com.evil.test/pending/abc'));
        $this->assertFalse(WaiverForeverClient::isWaiverForeverUrl("https://app.waiverforever.com/a b"));
        $this->expectException(InvalidArgumentException::class);
        new WaiverForeverClient(self::KEY, new FakeWaiverTransport(), 'https://evil.test');
    }

    public function testIdGuardsRejectBeforeAnyRequest(): void
    {
        $t = new FakeWaiverTransport();
        $c = $this->client($t);
        foreach ([
            fn () => $c->waiver('../../etc'),
            fn () => $c->waiver(''),
            fn () => $c->requestWaiver('a/b', 60),
            fn () => $c->waiverByTracking('a b'),
            fn () => $c->unsubscribe('../x'),
            fn () => $c->subscribe('new_waiver_accepted', 'https://x.test', 'bad id'),
            fn () => $c->search(['template_ids' => ['bad id']]),
        ] as $call) {
            try {
                $call();
                $this->fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame([], $t->requests);
    }

    public function testLocalLimit(): void
    {
        $t = new FakeWaiverTransport();
        for ($i = 0; $i < WaiverForeverClient::LOCAL_LIMIT; $i++) {
            $t->queue('GET', self::BASE, 200, $this->fx('userinfo.json'));
        }
        $c = $this->client($t);
        for ($i = 0; $i < WaiverForeverClient::LOCAL_LIMIT; $i++) {
            $c->userInfo();
        }
        try {
            $c->userInfo();
            $this->fail('expected the local limit');
        } catch (WaiverForeverException $e) {
            $this->assertSame(429, $e->httpStatus);
            $this->assertGreaterThanOrEqual(1, $e->retryAfter);
            $this->assertCount(WaiverForeverClient::LOCAL_LIMIT, $t->requests);
        }
        // another key has its own window
        $t2 = (new FakeWaiverTransport())->queue('GET', self::BASE, 200, $this->fx('userinfo.json'));
        $this->assertArrayHasKey('username', $this->client($t2, 'other-key')->userInfo());
    }

    public function testReal429FillsTheWindow(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE, 429, '{}', ['Retry-After' => '30']);
        $c = $this->client($t);
        try {
            $c->userInfo();
        } catch (WaiverForeverException $e) {
            $this->assertSame(30, $e->retryAfter);
        }
        try {
            $c->userInfo();   // refused locally: nothing queued, so a real request would throw LogicException
            $this->fail();
        } catch (WaiverForeverException $e) {
            $this->assertSame(429, $e->httpStatus);
        }
        $this->assertCount(1, $t->requests);
    }
}
