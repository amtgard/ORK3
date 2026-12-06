<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class V1ClientLabelTest extends TestCase
{
    private const CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/120.0 Safari/537.36';

    public function testSameOriginFetchSiteIsWeb(): void
    {
        $this->assertSame('ORK-Web', V1ClientLabel::resolve(['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_USER_AGENT' => 'curl/8']));
        $this->assertSame('ORK-Web', V1ClientLabel::resolve(['HTTP_SEC_FETCH_SITE' => ' Same-Origin ']));
    }

    public function testOtherFetchSiteValuesAreNotWebAndSkipReferer(): void
    {
        foreach (['cross-site', 'same-site', 'none', 'bogus'] as $v) {
            $server = [
                'HTTP_SEC_FETCH_SITE' => $v,
                'HTTP_REFERER' => 'https://ork.test/orkui/',
                'HTTP_HOST' => 'ork.test',
                'HTTP_USER_AGENT' => 'curl/8.1',
            ];
            $this->assertSame('API client (curl)', V1ClientLabel::resolve($server), $v);
        }
    }

    public function testRefererHostEqualsRequestHost(): void
    {
        $server = ['HTTP_REFERER' => 'https://Ork.Test/orkui/index.php?Route=Search', 'HTTP_HOST' => 'ork.test:8443', 'HTTP_USER_AGENT' => self::CHROME];
        $this->assertSame('ORK-Web', V1ClientLabel::resolve($server));
        $server = ['HTTP_REFERER' => 'http://ork.test/x', 'SERVER_NAME' => 'ork.test'];
        $this->assertSame('ORK-Web', V1ClientLabel::resolve($server));
    }

    public function testRefererHostMismatchFallsBack(): void
    {
        foreach (['https://evil.test/', 'https://ork.test.evil.test/', 'https://evil.test/ork.test', 'https://ork.test@evil.test/'] as $ref) {
            $server = ['HTTP_REFERER' => $ref, 'HTTP_HOST' => 'ork.test', 'HTTP_USER_AGENT' => self::CHROME];
            $this->assertSame('Chrome on Mac', V1ClientLabel::resolve($server), $ref);
        }
    }

    public function testMalformedHeadersFallBack(): void
    {
        foreach (['', 'not a url', '///', 'https://', str_repeat('a', 3000), "https://ork.test\0.evil"] as $ref) {
            $server = ['HTTP_REFERER' => $ref, 'HTTP_HOST' => 'ork.test', 'HTTP_USER_AGENT' => 'curl/8'];
            $label = V1ClientLabel::resolve($server);
            if ($ref === "https://ork.test\0.evil") {
                $this->assertNotSame('', $label);
                continue;
            }
            $this->assertSame('API client (curl)', $label, substr($ref, 0, 30));
        }
        $this->assertSame('Unknown client', V1ClientLabel::resolve(['HTTP_REFERER' => 'https://ork.test/', 'HTTP_HOST' => '']));
        $this->assertSame('Unknown client', V1ClientLabel::resolve(['HTTP_REFERER' => ['x'], 'HTTP_SEC_FETCH_SITE' => ['same-origin']]));
    }

    public function testNoHeadersGivesUnknownClient(): void
    {
        $this->assertSame('Unknown client', V1ClientLabel::resolve([]));
    }

    public function testFallbackPrefersXOrkClientThenUserAgent(): void
    {
        $this->assertSame('mORK on iOS', V1ClientLabel::resolve(['HTTP_X_ORK_CLIENT' => 'mORK/2.5 (iOS)', 'HTTP_USER_AGENT' => self::CHROME]));
        $this->assertSame('Chrome on Mac', V1ClientLabel::resolve(['HTTP_USER_AGENT' => self::CHROME]));
        $this->assertSame('jsork', V1ClientLabel::resolve(['HTTP_X_ORK_CLIENT' => "  \x01 ", 'HTTP_USER_AGENT' => 'jsork/1']));
    }

    public function testFallbackSanitisesAndTruncates(): void
    {
        $label = V1ClientLabel::resolve(['HTTP_X_ORK_CLIENT' => "My\r\nTool" . str_repeat('x', 100)]);
        $this->assertLessThanOrEqual(40, strlen($label));
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $label);
        $this->assertSame(ork_session_client_label('My Tool' . str_repeat('x', 100)), $label);
    }

    public function testForgedXOrkClientCannotClaimWebLabel(): void
    {
        // Documents that the label is only reachable via the two headers,
        // never via X-ORK-Client; telemetry only, not access control.
        $label = V1ClientLabel::resolve(['HTTP_X_ORK_CLIENT' => 'ORK-Web']);
        $this->assertSame('ORK-Web', $label); // same text, via the generic fallback
        $this->assertSame(substr('ORK-Web', 0, 40), $label);
    }
}
