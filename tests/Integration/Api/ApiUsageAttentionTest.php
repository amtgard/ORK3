<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * H-07: ApiUsage::attention_items(), one fixture-backed case per rule. Only fixture key and
 * player ids are asserted on, since the shared sandbox holds other agents' rows.
 */
final class ApiUsageAttentionTest extends TestCase
{
    use ApiReleasesConnections;

    private ApiKeyFixture $keys;
    private ApiFactsFixture $fx;
    private PDO $pdo;
    private int $now;
    private string $tag;
    /** @var list<int> */
    private array $actors = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->keys = ApiKeyFixture::create();
        $this->fx = ApiFactsFixture::create();
        $this->pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->now = time();
        $this->tag = 'h07' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_audit WHERE request_id = ?')->execute([$this->tag]);
        foreach ($this->actors as $a) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'api_audit WHERE actor_mundane_id = ' . (int)$a);
        }
        $this->keys->cleanup();
        $this->fx->cleanup();
    }

    private function utc(int $offset): string
    {
        return gmdate('Y-m-d H:i:s', $this->now + $offset);
    }

    private function usage(int $keyId, int $calls, int $e4 = 0, int $e5 = 0): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'api_usage (day, api_version, api_key_id, client, endpoint, calls, errors_4xx, errors_5xx) VALUES (?, 2, ?, ?, ?, ?, ?, ?)')
            ->execute([gmdate('Y-m-d', $this->now), $keyId, $this->tag, '/v2/h07', $calls, $e4, $e5]);
    }

    private function audit(string $event, int $keyId, int $actor, string $at, array $detail = []): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'api_audit (created_at, event, api_key_id, actor_mundane_id, request_id, detail) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$at, $event, $keyId, $actor, $this->tag, json_encode((object)$detail)]);
    }

    private function key(array $o = []): int
    {
        return (int)$this->keys->seedApiKey($o)['row']['api_key_id'];
    }

    /** @return array<int,array> items for the rule that concern the key or actor (0 = ignore) */
    private function items(string $rule, int $keyId = 0, int $actor = 0, array $deps = []): array
    {
        $out = [];
        foreach ((new ApiUsage())->attention_items($this->now, $deps) as $i) {
            if ($i['rule'] === $rule && ($keyId === 0 || $i['key_id'] === $keyId) && ($actor === 0 || $i['actor_id'] === $actor)) {
                $out[] = $i;
            }
        }
        return $out;
    }

    private function actor(): int
    {
        $p = $this->fx->player();
        $this->actors[] = $p;
        return $p;
    }

    public function testErrorRates(): void
    {
        $a = $this->key();
        $b = $this->key();
        $c = $this->key();
        $this->usage($a, 100, 0, 3);   // 3% 5xx
        $this->usage($b, 100, 31, 0);  // 31% 4xx
        $this->usage($c, 100, 30, 2);  // exactly 30% and 2%: not over
        $this->assertCount(1, $this->items('error_rate_5xx', $a));
        $this->assertCount(0, $this->items('error_rate_4xx', $a));
        $this->assertCount(1, $this->items('error_rate_4xx', $b));
        $this->assertCount(0, $this->items('error_rate_5xx', $c));
        $this->assertCount(0, $this->items('error_rate_4xx', $c));
        $this->assertSame('high', $this->items('error_rate_5xx', $a)[0]['severity']);
    }

    public function testErrorRateIgnoresTinyVolume(): void
    {
        $a = $this->key();
        $this->usage($a, 5, 5, 0);
        $this->assertCount(0, $this->items('error_rate_4xx', $a));
    }

    public function testQuotaWithinTenPercent(): void
    {
        $near = $this->key(['quota_per_day' => 1000]);
        $far = $this->key(['quota_per_day' => 1000]);
        $this->usage($near, 900);
        $this->usage($far, 899);
        $this->assertCount(1, $this->items('quota_near', $near));
        $this->assertCount(0, $this->items('quota_near', $far));
    }

    public function testExpiringWithinFourteenDays(): void
    {
        $soon = $this->key(['expires_at' => $this->utc(13 * 86400)]);
        $later = $this->key(['expires_at' => $this->utc(15 * 86400)]);
        $past = $this->key(['expires_at' => $this->utc(-3600)]);
        $this->assertCount(1, $this->items('expiring', $soon));
        $this->assertCount(0, $this->items('expiring', $later));
        $this->assertCount(0, $this->items('expiring', $past));
    }

    public function testUnusedNinetyDays(): void
    {
        $old = $this->key(['last_used_at' => $this->utc(-91 * 86400), 'created_at' => $this->utc(-200 * 86400)]);
        $recent = $this->key(['last_used_at' => $this->utc(-89 * 86400), 'created_at' => $this->utc(-200 * 86400)]);
        $neverOld = $this->key(['last_used_at' => null, 'created_at' => $this->utc(-100 * 86400)]);
        $neverNew = $this->key(['last_used_at' => null, 'created_at' => $this->utc(-10 * 86400)]);
        $this->assertCount(1, $this->items('unused', $old));
        $this->assertCount(0, $this->items('unused', $recent));
        $this->assertCount(1, $this->items('unused', $neverOld));
        $this->assertCount(0, $this->items('unused', $neverNew));
    }

    public function testOriginDenialsInLastDay(): void
    {
        $hit = $this->key(['key_type' => 'publishable']);
        $old = $this->key(['key_type' => 'publishable']);
        $this->audit('origin.denied', $hit, 0, $this->utc(-3600), ['count' => 4]);
        $this->audit('origin.denied', $old, 0, $this->utc(-2 * 86400));
        $items = $this->items('origin_denied', $hit);
        $this->assertCount(1, $items);
        $this->assertStringContainsString('4 call(s)', $items[0]['message']);
        $this->assertCount(0, $this->items('origin_denied', $old));
    }

    public function testActingKeyOwnerRestrictedOrNotAdmin(): void
    {
        $owner = $this->fx->player();
        $restricted = $this->key(['acts_as_owner' => 1, 'owner_mundane_id' => $owner]);
        $okOwner = $this->fx->player();
        $fine = $this->key(['acts_as_owner' => 1, 'owner_mundane_id' => $okOwner]);
        $adminOwner = $this->fx->player();
        $demoted = $this->key(['acts_as_owner' => 1, 'owner_mundane_id' => $adminOwner, 'scopes' => ['admin:read']]);
        $this->fx->updatePlayer($owner, ['penalty_box' => 1]);
        $deps = ['is_admin' => fn (int $p) => false];
        $this->assertCount(1, $this->items('owner_lost_authority', $restricted, 0, $deps));
        $this->assertCount(0, $this->items('owner_lost_authority', $fine, 0, $deps));
        $this->assertCount(1, $this->items('owner_lost_authority', $demoted, 0, $deps));
        $this->assertCount(0, $this->items('owner_lost_authority', $demoted, 0, ['is_admin' => fn (int $p) => true]));
    }

    public function testActingRequestPendingOverThreeDays(): void
    {
        $late = $this->key(['acts_as_owner' => 1, 'status' => 'pending', 'secret_hash' => '', 'created_at' => $this->utc(-4 * 86400)]);
        $fresh = $this->key(['acts_as_owner' => 1, 'status' => 'pending', 'secret_hash' => '', 'created_at' => $this->utc(-2 * 86400)]);
        $this->assertCount(1, $this->items('acting_pending', $late));
        $this->assertCount(0, $this->items('acting_pending', $fresh));
    }

    public function testRotationGraceEndingWithin48Hours(): void
    {
        $old = $this->key(['expires_at' => $this->utc(36 * 3600)]);
        $this->key(['rotated_from_id' => $old]);
        $plain = $this->key(['expires_at' => $this->utc(36 * 3600)]);
        $far = $this->key(['expires_at' => $this->utc(5 * 86400)]);
        $this->key(['rotated_from_id' => $far]);
        $this->assertCount(1, $this->items('rotation_grace_ending', $old));
        $this->assertCount(0, $this->items('expiring', $old), 'a key in grace is reported once');
        $this->assertCount(0, $this->items('rotation_grace_ending', $plain));
        $this->assertCount(0, $this->items('rotation_grace_ending', $far));
    }

    public function testSecretInBrowserUntilRotated(): void
    {
        $leaked = $this->key();
        $rotated = $this->key();
        $this->audit('key.secret_in_browser', $leaked, 0, $this->utc(-3600));
        $this->audit('key.secret_in_browser', $rotated, 0, $this->utc(-3600));
        $this->key(['rotated_from_id' => $rotated]);
        $this->assertCount(1, $this->items('secret_in_browser', $leaked));
        $this->assertCount(0, $this->items('secret_in_browser', $rotated));
    }

    public function testLoginFailureAlerts(): void
    {
        $k = $this->key();
        $this->audit('auth.login_failed', $k, 0, $this->utc(-600), ['bucket' => 'key:' . $k, 'threshold' => 'key', 'limit' => 200]);
        $this->audit('auth.login_failed', $k, 0, $this->utc(-500), ['bucket' => 'u1', 'count' => 3]);
        $this->audit('auth.login_failed', 0, 0, $this->utc(-400), ['bucket' => 'site', 'threshold' => 'site', 'limit' => 2000]);
        $this->assertCount(1, $this->items('login_failures_key', $k));
        $this->assertGreaterThanOrEqual(1, count($this->items('login_failures_site')));
    }

    public function testDeniedBurstOverTwentyInAnHour(): void
    {
        $bad = $this->actor();
        $ok = $this->actor();
        // Two flushed minute rows of the same hour: 15 + 10 = 25 (inside the last 24h, mid-hour so both share an hour)
        $hour = gmdate('Y-m-d H:00:00', $this->now - 7200);
        $this->audit('authz.denied_burst', 0, $bad, $hour, ['count' => 15]);
        $this->audit('authz.denied_burst', 0, $bad, gmdate('Y-m-d H:i:s', strtotime($hour . ' UTC') + 600), ['count' => 10]);
        $this->audit('authz.denied_burst', 0, $ok, $hour, ['count' => 20]);
        $this->assertCount(1, $this->items('denied_burst', 0, $bad));
        $this->assertCount(0, $this->items('denied_burst', 0, $ok));
    }

    /** Burst events wait in memcached until something flushes them; the panel must not depend on the daily job for that. */
    public function testBurstsStillInTheCacheAreCounted(): void
    {
        $cache = Ork3::$Lib->ghettocache;
        $was = $cache->memcache ?? null;
        $cache->memcache = new class () {
            private array $v = [];

            public function get(string $k): mixed
            {
                return $this->v[$k] ?? false;
            }

            public function set(string $k, mixed $v, int $ttl = 0): bool
            {
                $this->v[$k] = $v;
                return true;
            }

            public function add(string $k, mixed $v, int $ttl = 0): bool
            {
                return !isset($this->v[$k]) && $this->set($k, $v);
            }

            public function increment(string $k, int $by = 1): int|false
            {
                return isset($this->v[$k]) ? $this->v[$k] += $by : false;
            }

            public function delete(string $k): bool
            {
                unset($this->v[$k]);
                return true;
            }
        };
        try {
            $k = $this->key();
            $audit = new ApiAudit(null, static fn (): int => time() - 120);
            for ($i = 0; $i < 3; $i++) {
                $audit->write_event('origin.denied', ['api_key_id' => $k, 'request_id' => $this->tag, 'detail' => ['origin' => 'https://evil.example']]);
            }
            $this->assertNotSame([], $this->items('origin_denied', $k));
        } finally {
            $cache->memcache = $was;
        }
    }

    public function testSensitiveReadsTenTimesMedian(): void
    {
        $spike = $this->actor();
        $steady = $this->actor();
        // 5 prior days of 3 reads each (median 3) -> line is 30
        foreach ([$spike, $steady] as $a) {
            for ($d = 2; $d <= 6; $d++) {
                for ($i = 0; $i < 3; $i++) {
                    $this->audit('request.read_sensitive', 1, $a, $this->utc(-$d * 86400 - $i * 60));
                }
            }
        }
        for ($i = 0; $i < 31; $i++) {
            $this->audit('request.read_sensitive', 1, $spike, $this->utc(-3600 - $i * 10));
        }
        for ($i = 0; $i < 30; $i++) {
            $this->audit('request.read_sensitive', 1, $steady, $this->utc(-3600 - $i * 10));
        }
        $items = $this->items('sensitive_reads', 0, $spike);
        $this->assertCount(1, $items);
        $this->assertStringContainsString('median is 3', $items[0]['message']);
        $this->assertCount(0, $this->items('sensitive_reads', 0, $steady));
    }

    public function testUpstreamAtEightyPercentOfCap(): void
    {
        $day = gmdate('Ymd', $this->now);
        $cap = \Ork\Api\RateLimit\Limits::upstreamDailyCap('geocode');
        $capW = \Ork\Api\RateLimit\Limits::upstreamDailyCap('weather_archive');
        $store = new class ([
            'rl:upstream:geocode:d' . $day => (int)ceil($cap * 0.8),
            'rl:upstream:weather_archive:d' . $day => (int)floor($capW * 0.79),
        ]) {
            public function __construct(private array $v)
            {
            }

            public function get(string $k)
            {
                return $this->v[$k] ?? false;
            }
        };
        $all = (new ApiUsage())->attention_items($this->now, ['store' => $store]);
        $up = array_values(array_filter($all, fn ($i) => $i['rule'] === 'upstream_cap'));
        $this->assertCount(1, $up);
        $this->assertStringContainsString('geocoding', $up[0]['message']);
    }
}
