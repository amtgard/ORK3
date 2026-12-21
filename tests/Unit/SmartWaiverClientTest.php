<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'waiver/SmartWaiverClient.php';
require_once dirname(__DIR__) . '/Support/FakeWaiverTransport.php';

/** SmartWaiverClient against FakeWaiverTransport and the docs-derived fixtures; no sockets. */
final class SmartWaiverClientTest extends TestCase
{
    private const BASE = 'https://api.smartwaiver.com';
    private const KEY = 'sekret-key-123';

    protected function setUp(): void
    {
        SmartWaiverClient::resetThrottle();
    }

    private function client(FakeWaiverTransport $t, string $base = self::BASE): SmartWaiverClient
    {
        return new SmartWaiverClient(self::KEY, $t, $base);
    }

    public function testSendsBearerAndJsonHeaders(): void
    {
        $t = (new FakeWaiverTransport())->queueFixture('GET', self::BASE . '/v4/templates', 'templates.json');
        $templates = $this->client($t)->templates();
        $this->assertSame('sprswrvh2keeh', $templates[0]['templateId']);
        $h = $t->requests[0]['headers'];
        $this->assertContains('Authorization: Bearer ' . self::KEY, $h);
        $this->assertContains('Accept: application/json', $h);
        $this->assertContains('Content-Type: application/json', $h);
        $this->assertSame(self::BASE . '/v4/templates?published=true', $t->requests[0]['url']);
    }

    #[DataProvider('badBaseUrls')]
    public function testBaseUrlGuardRefuses(string $url): void
    {
        $this->assertFalse(SmartWaiverClient::isAllowedBaseUrl($url));
        $this->expectException(InvalidArgumentException::class);
        new SmartWaiverClient(self::KEY, new FakeWaiverTransport(), $url);
    }

    public static function badBaseUrls(): array
    {
        return [
            'http' => ['http://api.smartwaiver.com'],
            'other host' => ['https://evil.com'],
            'suffix trick' => ['https://smartwaiver.com.evil.com'],
            'prefix trick' => ['https://evilsmartwaiver.com'],
            'userinfo' => ['https://user:pw@api.smartwaiver.com'],
            'userinfo at' => ['https://api.smartwaiver.com@evil.com'],
            'port' => ['https://api.smartwaiver.com:8443'],
            'path' => ['https://api.smartwaiver.com/x'],
            'empty' => [''],
        ];
    }

    public function testBaseUrlGuardAllows(): void
    {
        $this->assertTrue(SmartWaiverClient::isAllowedBaseUrl('https://api.smartwaiver.com'));
        $this->assertTrue(SmartWaiverClient::isAllowedBaseUrl('https://smartwaiver.com/'));
        $this->assertTrue(SmartWaiverClient::isAllowedBaseUrl('https://API.SmartWaiver.com'));
    }

    public function testWaiverSendsPdfFalse(): void
    {
        $t = (new FakeWaiverTransport())->queueFixture('GET', self::BASE . '/v4/waivers/6jebdfxzvrdkd', 'waiver.json');
        $w = $this->client($t)->waiver('6jebdfxzvrdkd');
        $this->assertSame('6jebdfxzvrdkd', $w['waiverId']);
        $this->assertSame(self::BASE . '/v4/waivers/6jebdfxzvrdkd?pdf=false', $t->requests[0]['url']);
    }

    public function testQueryValuesAreEncoded(): void
    {
        $t = (new FakeWaiverTransport())->queueFixture('GET', self::BASE . '/v4/waivers?', 'waivers-list.json');
        $this->client($t)->waivers(['templateId' => 'abc123', 'fromDts' => '2026-12-01T10:00:00+00:00', 'limit' => 300, 'offset' => 2]);
        $this->assertSame(
            self::BASE . '/v4/waivers?templateId=abc123&fromDts=2026-12-01T10%3A00%3A00%2B00%3A00&limit=300&offset=2',
            $t->requests[0]['url']
        );
    }

    public function testUnsupportedQueryKeyAndBadExternalIdRefused(): void
    {
        $t = new FakeWaiverTransport();
        $c = $this->client($t);
        foreach ([['evil' => '1'], ['externalId' => 'a&b=c'], ['templateId' => '../x']] as $q) {
            try {
                $c->waivers($q);
                $this->fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame([], $t->requests);
    }

    public function test404RaisesWithType(): void
    {
        $t = (new FakeWaiverTransport())->queueFixture('GET', self::BASE . '/v4/waivers/', 'error-404.json', 404);
        try {
            $this->client($t)->waiver('missing1');
            $this->fail('expected exception');
        } catch (SmartWaiverException $e) {
            $this->assertSame(404, $e->httpStatus);
            $this->assertSame('error', $e->type);
            $this->assertNull($e->retryAfter);
            $this->assertStringContainsString('Route or Resource Id not found', $e->getMessage());
        }
    }

    public function test429SetsRetryAfter(): void
    {
        $t = (new FakeWaiverTransport())->queueFixture('GET', self::BASE . '/v4/settings', 'error-429.json', 429, ['Retry-After' => '17']);
        try {
            $this->client($t)->settings();
            $this->fail('expected exception');
        } catch (SmartWaiverException $e) {
            $this->assertSame(429, $e->httpStatus);
            $this->assertSame(17, $e->retryAfter);
        }
        // Having been told to stop, the client does not send another request for now.
        try {
            $this->client($t)->settings();
            $this->fail('expected local limit');
        } catch (SmartWaiverException $e) {
            $this->assertSame(429, $e->httpStatus);
            $this->assertSame(1, count($t->requests));
        }
    }

    public function testLocalWindowStopsBeforeTheProviderLimit(): void
    {
        $t = new FakeWaiverTransport();
        for ($i = 0; $i < SmartWaiverClient::LOCAL_LIMIT; $i++) {
            $t->queueFixture('GET', self::BASE . '/v4/settings', 'settings.json');
        }
        $c = $this->client($t);
        for ($i = 0; $i < SmartWaiverClient::LOCAL_LIMIT; $i++) {
            $c->settings();
        }
        try {
            $c->settings();
            $this->fail('expected local limit');
        } catch (SmartWaiverException $e) {
            $this->assertSame(429, $e->httpStatus);
            $this->assertGreaterThanOrEqual(1, $e->retryAfter);
            $this->assertSame(SmartWaiverClient::LOCAL_LIMIT, count($t->requests));
        }
    }

    public function testTransportFailureIsReportedWithoutTheKey(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE, 0, '', [], 'timeout talking to ' . self::KEY);
        try {
            $this->client($t)->templates();
            $this->fail('expected exception');
        } catch (SmartWaiverException $e) {
            $this->assertSame(0, $e->httpStatus);
            $this->assertSame('transport', $e->type);
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }

    public function testNonJsonBodyIsHandled(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE, 200, '<html>oops</html>');
        try {
            $this->client($t)->settings();
            $this->fail('expected exception');
        } catch (SmartWaiverException $e) {
            $this->assertSame('invalid_response', $e->type);
        }
        $t2 = (new FakeWaiverTransport())->queue('GET', self::BASE, 502, 'Bad Gateway');
        try {
            $this->client($t2)->settings();
            $this->fail('expected exception');
        } catch (SmartWaiverException $e) {
            $this->assertSame(502, $e->httpStatus);
        }
    }

    public function testMissingKeyInResponseIsInvalid(): void
    {
        $t = (new FakeWaiverTransport())->queue('GET', self::BASE, 200, '{"type":"templates"}');
        $this->expectException(SmartWaiverException::class);
        $this->client($t)->templates();
    }

    public function testInvalidIdsAreRefusedBeforeAnyRequest(): void
    {
        $t = new FakeWaiverTransport();
        $c = $this->client($t);
        foreach (['../etc', 'a b', '', str_repeat('a', 65), 'ab/cd'] as $bad) {
            try {
                $c->waiver($bad);
                $this->fail('expected exception for ' . $bad);
            } catch (InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
            try {
                $c->prefill($bad, []);
                $this->fail('expected exception for ' . $bad);
            } catch (InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame([], $t->requests);
    }

    public function testPrefillPostsJsonBody(): void
    {
        $t = (new FakeWaiverTransport())->queueFixture('POST', self::BASE . '/v4/templates/sprswrvh2keeh/prefill', 'prefill.json');
        $p = $this->client($t)->prefill('sprswrvh2keeh', ['expiration' => 86400, 'externalId' => 'ork_1_ab']);
        $this->assertSame('https://waiver.smartwaiver.com/p/a0256461ca244278b4/', $p['url']);
        $this->assertSame(['expiration' => 86400, 'externalId' => 'ork_1_ab'], json_decode((string) $t->requests[0]['body'], true));
    }
}
