<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Support/V1Harness.php';

/**
 * V-05: the Deprecation and Link headers on real v1 responses (php-cgi), with
 * ORK_API_V1_DEPRECATION_DATE set and empty. The body is never altered, and no
 * response ever carries Sunset.
 */
final class V1DeprecationHeadersTest extends TestCase
{
    private const SET = ['ORK_API_V1_DEPRECATION_DATE' => '1800000000'];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('ork_test database not available.');
        }
        if (!V1Harness::cgiAvailable()) {
            $this->markTestSkipped('php-cgi is not available (set V1_PHP_CGI).');
        }
    }

    /** @return array<string,array{0:string,1:string}> */
    private function calls(): array
    {
        return [
            'bridge' => ['orkservice/Json/index.php', 'call=Attendance/GetClasses'],
            'jsonservice' => ['orkservice/Search/SearchService.php', 'Action=Search/Kingdom&name=V5NoSuchKingdomName'],
        ];
    }

    public function testHeadersPresentWhenSet(): void
    {
        foreach ($this->calls() as $name => [$entry, $query]) {
            $r = V1Harness::http($entry, $query, 'GET', '', self::SET);
            $this->assertSame('@1800000000', $r['headers']['deprecation'] ?? null, $name);
            $this->assertStringContainsString('rel="deprecation"; type="text/html"', $r['headers']['link'] ?? '', $name);
            $this->assertStringContainsString('Route=ApiDocs/migration>', $r['headers']['link'], $name);
            $this->assertArrayNotHasKey('sunset', $r['headers'], $name);
        }
    }

    public function testBridgeCarriesSuccessorLink(): void
    {
        [$entry, $query] = $this->calls()['bridge'];
        $r = V1Harness::http($entry, $query, 'GET', '', self::SET);
        $this->assertStringContainsString('rel="successor-version"', $r['headers']['link'] ?? '');
    }

    public function testBodyAndStatusAreIdenticalWithAndWithoutTheConstant(): void
    {
        foreach ($this->calls() as $name => [$entry, $query]) {
            $off = V1Harness::http($entry, $query, 'GET', '', ['ORK_API_V1_DEPRECATION_DATE' => '']);
            $on = V1Harness::http($entry, $query, 'GET', '', self::SET);
            $this->assertSame($off['body'], $on['body'], $name);
            $this->assertSame($off['status'], $on['status'], $name);
            $this->assertNotSame('', $on['body'], $name);
        }
    }

    public function testNothingChangesWhenEmpty(): void
    {
        foreach ($this->calls() as $name => [$entry, $query]) {
            $r = V1Harness::http($entry, $query, 'GET', '', ['ORK_API_V1_DEPRECATION_DATE' => '']);
            $this->assertArrayNotHasKey('deprecation', $r['headers'], $name);
            $this->assertArrayNotHasKey('link', $r['headers'], $name);
            $this->assertArrayNotHasKey('sunset', $r['headers'], $name);
            $this->assertArrayNotHasKey('access-control-expose-headers', $r['headers'], $name);
        }
    }

    /**
     * V-12: a cross-origin browser client (mORK's WebView) can read a response
     * header only when the response names it in Access-Control-Expose-Headers.
     * nginx adds CORS headers to preflights only, so the hook sends it.
     */
    public function testBrowserClientsMayReadTheHeaders(): void
    {
        foreach ($this->calls() as $name => [$entry, $query]) {
            $r = V1Harness::http($entry, $query, 'GET', '', self::SET);
            $this->assertSame('Deprecation, Link', $r['headers']['access-control-expose-headers'] ?? null, $name);
        }
    }

    /** V-12: a call refused by a hook (invalid ork_ key) is still a v1 response and carries the headers. */
    public function testRefusedCallCarriesTheHeaders(): void
    {
        foreach ($this->calls() as $name => [$entry, $query]) {
            $r = V1Harness::http($entry, $query, 'GET', '', self::SET + ['HTTP_X_ORK_KEY' => 'ork_garbage', 'V1_OUTPUT_BUFFERING' => '0']);
            $this->assertSame(401, $r['status'], $name);
            $this->assertSame('@1800000000', $r['headers']['deprecation'] ?? null, $name);
            $this->assertArrayNotHasKey('sunset', $r['headers'], $name);
        }
    }
}
