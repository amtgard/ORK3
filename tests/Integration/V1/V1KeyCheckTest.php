<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Support/V1Harness.php';

/** Bridge-callable probe for the key tests; never touches data. */
final class V1KeyProbe
{
    public static int $ran = 0;

    public function Ok($request = [])
    {
        self::$ran++;
        return ['Answer' => 42];
    }
}

/**
 * V-03: v1 honours an in-app key (ork_...) when one is presented, and leaves
 * every other call exactly as it was.
 */
final class V1KeyCheckTest extends TestCase
{
    private ApiKeyFixture $kf;
    private string $client;
    private array $opts;
    private $db;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        global $DB;
        $this->db = $DB;
        $this->kf = ApiKeyFixture::create();
        $this->client = 'v1k' . bin2hex(random_bytes(6));
        $this->opts = ['whitelist' => [...V1Harness::whitelist(), 'V1KeyProbe']];
        V1KeyProbe::$ran = 0;
        V1Hooks::setHooks(null);
        V1Hooks::resetContext();
        V1KeyCheck::resetLimiter();
    }

    protected function tearDown(): void
    {
        V1Hooks::setHooks(null);
        V1Hooks::resetContext();
        V1KeyCheck::resetLimiter();
        unset($_SERVER['HTTP_X_ORK_KEY']);
        if (isset($this->kf)) {
            $this->db->Clear();
            $this->db->c = $this->client;
            $this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'api_usage WHERE client = :c');
            $this->db->Clear();
            $this->db->c = $this->client;
            $this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'api_tally WHERE client = :c');
            $this->kf->cleanup();
        }
    }

    private function call(?string $key): array
    {
        $server = ['HTTP_X_ORK_CLIENT' => $this->client];
        if ($key !== null) {
            $server['HTTP_X_ORK_KEY'] = $key;
        }
        return V1Harness::bridge(['call' => 'V1KeyProbe/Ok'], ['server' => $server] + $this->opts);
    }

    private function assertRefused(array $r, int $classCode, string $message): void
    {
        $this->assertNull($r['threw']);
        $this->assertSame(0, V1KeyProbe::$ran, 'the call must not run');
        $this->assertFalse($r['json']['Status']);
        $this->assertSame(Errors::CLASS_ERROR, $r['json']['Code']);
        $this->assertSame($classCode, $r['json']['ClassCode']);
        $this->assertSame($message, $r['json']['ErrorMessage']);
        $this->assertNull($r['json']['Result']);
    }

    /** @return array{calls:int,key:int} usage rows for this client */
    private function usage(int $keyId): array
    {
        $this->db->Clear();
        $this->db->c = $this->client;
        $this->db->k = $keyId;
        $rs = $this->db->DataSet('SELECT COALESCE(SUM(calls),0) AS calls, COALESCE(SUM(errors_4xx),0) AS e4 FROM '
            . DB_PREFIX . 'api_usage WHERE client = :c AND api_version = 1 AND api_key_id = :k');
        $this->assertTrue($rs->Next());
        return ['calls' => (int)$rs->calls, 'key' => (int)$rs->e4];
    }

    public function testNoKeyIsUnchanged(): void
    {
        $r = $this->call(null);
        $this->assertSame(1, V1KeyProbe::$ran);
        $this->assertSame(42, $r['json']['Result']['Answer']);
        $this->assertSame(1, $this->usage(0)['calls']);
    }

    public function testLegacyEdgeKeyIsIgnored(): void
    {
        foreach (['edge-9f8e7d6c5b4a', 'ORK_pk_live_x', 'xork_foo', ''] as $legacy) {
            V1KeyProbe::$ran = 0;
            $r = $this->call($legacy);
            $this->assertSame(1, V1KeyProbe::$ran, $legacy);
            $this->assertSame(42, $r['json']['Result']['Answer']);
        }
    }

    public function testValidKeyRunsTheCallAndAttributesUsage(): void
    {
        $k = $this->kf->seedApiKey();
        $id = $k['row']['api_key_id'];
        $r = $this->call($k['key']);
        $this->assertSame(1, V1KeyProbe::$ran);
        $this->assertSame(42, $r['json']['Result']['Answer']);
        $this->assertSame(1, $this->usage($id)['calls']);
        $this->assertSame(0, $this->usage(0)['calls']);
        $this->assertStringNotContainsString($k['key'], $r['body']);
    }

    public function testMalformedAndUnknownKeysAreRefused(): void
    {
        $k = $this->kf->seedApiKey();
        $wrongSecret = substr($k['key'], 0, -1) . (substr($k['key'], -1) === 'a' ? 'b' : 'a');
        foreach (['ork_', 'ork_garbage', $wrongSecret, 'ork_sk_live_AAAAAAAAAAAA_' . str_repeat('A', 32)] as $bad) {
            V1KeyProbe::$ran = 0;
            $r = $this->call($bad);
            $this->assertRefused($r, 7, 'Invalid API key');
            $this->assertSame(401, http_response_code());
            http_response_code(200);
            $this->assertStringNotContainsString($bad, $r['body']);
        }
        // A refused call is not attributed to any key.
        $this->assertSame(0, $this->usage($k['row']['api_key_id'])['calls']);
    }

    public function testRevokedSuspendedExpiredAndPendingKeysAreRefusedAlike(): void
    {
        $cases = [
            ['status' => 'revoked'],
            ['status' => 'suspended'],
            ['status' => 'active', 'expires_at' => gmdate('Y-m-d H:i:s', time() - 3600)],
            ['status' => 'pending', 'secret_hash' => ''],
        ];
        foreach ($cases as $o) {
            $k = $this->kf->seedApiKey($o);
            V1KeyProbe::$ran = 0;
            $r = $this->call($k['key']);
            $this->assertRefused($r, 7, 'Invalid API key');
            $this->assertSame(0, $this->usage($k['row']['api_key_id'])['calls'], json_encode($o));
        }
    }

    public function testRefusedCallStillCountsAsAClientErrorUnderKeyZero(): void
    {
        $this->call('ork_garbage');
        $u = $this->usage(0);
        $this->assertSame(1, $u['calls']);
        $this->assertSame(1, $u['key']);
    }

    public function testPerMinuteLimitAppliesPerKey(): void
    {
        $limited = $this->kf->seedApiKey(['rate_per_minute' => 2]);
        $other = $this->kf->seedApiKey(['rate_per_minute' => 2]);
        $this->assertSame(42, $this->call($limited['key'])['json']['Result']['Answer']);
        $this->assertSame(42, $this->call($limited['key'])['json']['Result']['Answer']);
        V1KeyProbe::$ran = 0;
        $r = $this->call($limited['key']);
        $this->assertRefused($r, 8, 'API key rate limit exceeded');
        $this->assertSame(429, http_response_code());
        http_response_code(200);
        // Isolation: another key, and unkeyed calls, are unaffected.
        $this->assertSame(42, $this->call($other['key'])['json']['Result']['Answer']);
        $this->assertSame(42, $this->call(null)['json']['Result']['Answer']);
    }

    /** V-12: a rate-limited call is a 429 under its key in ork_api_usage, as on v2, not a 400 under key 0. */
    public function testRateLimitedCallIsRecordedAs429UnderTheKey(): void
    {
        $limited = $this->kf->seedApiKey(['rate_per_minute' => 1]);
        $id = (int)$limited['row']['api_key_id'];
        $this->assertSame(42, $this->call($limited['key'])['json']['Result']['Answer']);
        V1KeyProbe::$ran = 0;
        $this->assertRefused($this->call($limited['key']), 8, 'API key rate limit exceeded');
        http_response_code(200);
        $this->db->Clear();
        $this->db->c = $this->client;
        $this->db->k = $id;
        $rs = $this->db->DataSet('SELECT COALESCE(SUM(calls),0) AS calls, COALESCE(SUM(limited_429),0) AS l, COALESCE(SUM(errors_4xx),0) AS e4 FROM '
            . DB_PREFIX . 'api_usage WHERE client = :c AND api_version = 1 AND api_key_id = :k');
        $this->assertTrue($rs->Next());
        $this->assertSame(2, (int)$rs->calls);
        $this->assertSame(1, (int)$rs->l, 'the refusal counts as limited (429)');
        $this->assertSame(0, (int)$rs->e4);
    }

    /** V-12: a JSONService call refused by the key check is recorded, as the bridge's refusal is. */
    public function testJsonServiceRefusalIsRecorded(): void
    {
        $_SERVER['HTTP_X_ORK_KEY'] = 'ork_garbage';
        $_SERVER['HTTP_X_ORK_CLIENT'] = $this->client;
        V1Harness::service('Search', ['Action' => 'Search/Kingdom', 'name' => 'x', 'Token' => '']);
        unset($_SERVER['HTTP_X_ORK_CLIENT']);
        $this->db->Clear();
        $this->db->c = $this->client;
        $rs = $this->db->DataSet('SELECT COALESCE(SUM(calls),0) AS calls, COALESCE(SUM(errors_4xx),0) AS e4 FROM '
            . DB_PREFIX . "api_usage WHERE client = :c AND api_version = 1 AND api_key_id = 0 AND endpoint = 'Search/Kingdom'");
        $this->assertTrue($rs->Next());
        $this->assertSame(1, (int)$rs->calls);
        $this->assertSame(1, (int)$rs->e4);
    }

    public function testJsonServiceGetsAJsonErrorAndNoPayload(): void
    {
        $_SERVER['HTTP_X_ORK_KEY'] = 'ork_garbage';
        $r = V1Harness::service('Search', ['Action' => 'Search/Kingdom', 'name' => 'x', 'Token' => '']);
        $this->assertNull($r['threw']);
        $this->assertSame(false, $r['json']['Success']);
        $this->assertSame('Invalid API key', $r['json']['Detail']);
        $this->assertSame(7, $r['json']['ClassCode']);
        $this->assertSame(1, substr_count($r['body'], '{'), 'one document only: the payload must not run');
    }

    public function testValidKeyDoesNotChangeAJsonServiceResponse(): void
    {
        $k = $this->kf->seedApiKey();
        $plain = V1Harness::service('Search', ['Action' => 'Search/Kingdom', 'name' => 'zzz-no-such', 'Token' => '']);
        $_SERVER['HTTP_X_ORK_KEY'] = $k['key'];
        $keyed = V1Harness::service('Search', ['Action' => 'Search/Kingdom', 'name' => 'zzz-no-such', 'Token' => '']);
        $this->assertSame($plain['body'], $keyed['body']);
    }

    public function testHookIsRegisteredBeforeUsageAndNeverStoresTheKey(): void
    {
        $hooks = V1Hooks::hooks();
        $names = array_map('get_class', $hooks);
        $this->assertLessThan(array_search('V1UsageHook', $names, true), array_search('V1KeyCheck', $names, true));
        $k = $this->kf->seedApiKey();
        $this->call($k['key']);
        $this->assertSame($k['row']['api_key_id'], V1Hooks::context('key_id'));
    }

    private function callFrom(?string $key, string $ip): array
    {
        $server = ['HTTP_X_ORK_CLIENT' => $this->client, 'REMOTE_ADDR' => $ip];
        if ($key !== null) {
            $server['HTTP_X_ORK_KEY'] = $key;
        }
        return V1Harness::bridge(['call' => 'V1KeyProbe/Ok'], ['server' => $server] + $this->opts);
    }

    /**
     * H-13 F-3: v1 honoured a key from any address, so a leaked IP-restricted key still worked (and could spend the real
     * integration's minute bucket) from anywhere. Outside its allow-list it is refused like any invalid key.
     */
    public function testKeyIsRefusedOutsideItsIpAllowList(): void
    {
        $k = $this->kf->seedApiKey(['allowed_ips' => ['10.0.0.0/24']]);
        $r = $this->callFrom($k['key'], '203.0.113.5');
        $this->assertRefused($r, 7, 'Invalid API key');
        $this->assertSame(401, http_response_code());
        http_response_code(200);
        $this->assertSame(0, $this->usage($k['row']['api_key_id'])['calls']);

        V1KeyProbe::$ran = 0;
        $ok = $this->callFrom($k['key'], '10.0.0.7');
        $this->assertSame(1, V1KeyProbe::$ran);
        $this->assertSame(42, $ok['json']['Result']['Answer']);
    }

    /** The key's origin rules are v2's: another site cannot spend a publishable key, and a secret key never works in a browser. */
    public function testKeyIsRefusedFromAnOriginItDoesNotAllow(): void
    {
        $call = fn (string $key, string $origin): array => V1Harness::bridge(['call' => 'V1KeyProbe/Ok'], ['server' => ['HTTP_X_ORK_KEY' => $key, 'HTTP_X_ORK_CLIENT' => $this->client, 'HTTP_ORIGIN' => $origin]] + $this->opts);
        $pub = $this->kf->seedApiKey(['key_type' => 'publishable', 'allowed_origins' => ['https://kingdom.example']]);
        $secret = $this->kf->seedApiKey();
        foreach ([[$pub, 'https://evil.example'], [$secret, 'https://kingdom.example']] as [$k, $origin]) {
            $this->assertRefused($call($k['key'], $origin), 7, 'Invalid API key');
            $this->assertSame(0, $this->usage($k['row']['api_key_id'])['calls']);
        }
        http_response_code(200);
        $ok = $call($pub['key'], 'https://kingdom.example');
        $this->assertSame(42, $ok['json']['Result']['Answer']);
    }

    /**
     * H-13 F-3: v1 charged only the key-wide minute bucket, so one address holding a publishable key (public by design)
     * could take the whole bucket, which v2 shares, and lock the key's real users out. v1 now applies the same limits as
     * v2: the per-address sub-limit inside a publishable key, with the refund.
     */
    public function testPublishableKeyPerAddressSubLimitAppliesOnV1(): void
    {
        $k = $this->kf->seedApiKey(['key_type' => 'publishable', 'rate_per_minute' => 1000]);
        $id = (int)$k['row']['api_key_id'];
        $store = new \Ork\Api\RateLimit\ArrayStore();
        $limiter = new \Ork\Api\RateLimit\Limiter($store);
        $check = new V1KeyCheck(null, $limiter);
        $_SERVER['HTTP_X_ORK_KEY'] = $k['key'];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.5';
        try {
            for ($i = 0; $i < \Ork\Api\RateLimit\Limits::PUBLISHABLE_IP_PER_MINUTE; $i++) {
                $this->assertNull($check->before_dispatch('Kingdom', 'GetKingdoms'), 'call ' . $i);
            }
            $refused = $check->before_dispatch('Kingdom', 'GetKingdoms');
            $this->assertIsArray($refused, 'the address is over its sub-limit');
            $this->assertSame(8, $refused['ClassCode']);
            http_response_code(200);
            // Another address on the same key is unaffected.
            $_SERVER['REMOTE_ADDR'] = '198.51.100.9';
            $this->assertNull($check->before_dispatch('Kingdom', 'GetKingdoms'));
        } finally {
            unset($_SERVER['REMOTE_ADDR']);
        }
        $this->assertGreaterThan(0, $id);
    }

    /** H-13 F-3: v1 never checked the daily quota (its calls count toward it, but it never refused on it). */
    public function testDailyQuotaAppliesOnV1(): void
    {
        $k = $this->kf->seedApiKey(['quota_per_day' => 1]);
        $id = (int)$k['row']['api_key_id'];
        (new ApiUsage())->record_call(2, $id, $this->client, 'h13QuotaProbe', 200, 1);
        $r = $this->call($k['key']);
        $this->assertRefused($r, 8, 'API key rate limit exceeded');
        $this->assertSame(429, http_response_code());
        http_response_code(200);
    }

    public function testVerificationFailureFailsOpenAsAnUnkeyedCall(): void
    {
        V1Hooks::setHooks([new V1KeyCheck(static function (string $k): ?array {
            throw new RuntimeException('db down');
        })]);
        $r = $this->call('ork_sk_live_AAAAAAAAAAAA_' . str_repeat('A', 32));
        $this->assertSame(1, V1KeyProbe::$ran);
        $this->assertSame(42, $r['json']['Result']['Answer']);
    }
}
