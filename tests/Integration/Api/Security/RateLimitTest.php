<?php

declare(strict_types=1);

use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Response;
use Ork\Api\RateLimit\Limiter;
use Ork\Api\RateLimit\Limits;
use Ork\Api\RateLimit\Semaphore;
use Ork\Api\RateLimit\Store;

/**
 * H-05: limits and lockout, measured through the real kernel (overview 6.4, 5.3).
 *
 * Every test builds the kernel on its own ArrayStore (ApiTestCase) and uses its own random client addresses and
 * freshly seeded keys, so nothing is shared with other agents and no memcached key is touched. Counters that
 * would take thousands of calls to fill (the daily caps, the 5,000 per-IP key day) are seeded straight into the
 * store; the per-minute limits that matter most (anonymous 60, login 10 per IP, 5 per username, failed
 * authentication 30) are filled by real requests and the index of the first refusal is asserted.
 */
final class RateLimitTest extends ApiTestCase
{
    private ?ApiFactsFixture $fx = null;
    /** @var list<int> */
    private array $players = [];
    /** @var list<string> */
    private array $credentialKeys = [];

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach ($this->players as $id) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'session WHERE mundane_id = ?')->execute([$id]);
            }
            foreach ($this->credentialKeys as $k) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'credential WHERE `key` = ?')->execute([$k]);
            }
        }
        $this->fx?->cleanup();
        $this->fx = null;
        parent::tearDown();
    }

    // ---- helpers ------------------------------------------------------------------------

    /** A private-range address no other test (or agent) uses. */
    private function ip(): string
    {
        return sprintf('10.%d.%d.%d', random_int(1, 254), random_int(1, 254), random_int(1, 254));
    }

    /** Keeps a test off the edge of a minute window: counters seeded for "this minute" must still be this minute. */
    private function settleMinute(): void
    {
        $left = 60 - (time() % 60);
        if ($left <= 3) {
            sleep($left + 1);
        }
    }

    private function settleHour(): void
    {
        $left = 3600 - (time() % 3600);
        if ($left <= 8) {
            sleep($left + 1);
        }
    }

    private function minuteKey(string $bucket, string $id): string
    {
        return 'rl:' . $bucket . ':' . $id . ':' . intdiv(time(), 60);
    }

    private function dayKey(string $bucket, string $id): string
    {
        return 'rl:' . $bucket . ':' . $id . ':d' . gmdate('Ymd');
    }

    private function ping(string $ip, array $opts = []): Response
    {
        return $this->call('GET', '/v2/ping', ['ip' => $ip] + $opts);
    }

    /** @return array{0:int,1:string} player id, username; the password is set so a correct one authenticates */
    private function player(string $password): array
    {
        $this->fx ??= new ApiFactsFixture($this->pdo);
        $id = $this->fx->player();
        $this->players[] = $id;
        $user = (string) $this->pdo->query('SELECT username FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $id)->fetchColumn();
        $salt = bin2hex(random_bytes(8));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET password_salt = ? WHERE mundane_id = ?')->execute([$salt, $id]);
        $plain = strtoupper($user) . $password;
        Authorization::SaltPassword($salt, $plain, date('Y-m-d H:i:s', time() + 86400));
        $this->credentialKeys[] = Authorization::CryptStrip512(trim($salt) . trim($plain), $salt);
        return [$id, $user];
    }

    private function login(string $user, string $password, string $ip, string|array $key = ['scopes' => ['account']]): Response
    {
        return $this->call('POST', '/v2/sessions', ['key' => $key, 'ip' => $ip, 'body' => ['username' => $user, 'password' => $password]]);
    }

    private function assertRateHeaders(Response $r, int $limit): void
    {
        $this->assertSame((string) $limit, $this->header($r, 'RateLimit-Limit'), 'RateLimit-Limit');
        $this->assertMatchesRegularExpression('/^\d+$/', $this->header($r, 'RateLimit-Remaining'));
        $reset = (int) $this->header($r, 'RateLimit-Reset');
        $this->assertGreaterThanOrEqual(0, $reset);
    }

    private function assertLimited(Response $r, string $code = 'rate_limited'): void
    {
        $this->assertProblem($r, 429, $code);
        $this->assertGreaterThanOrEqual(1, (int) $this->header($r, 'Retry-After'), 'Retry-After');
    }

    // ---- anonymous per IP ---------------------------------------------------------------

    public function testAnonymousPerIpMinuteLimitRefusesTheSixtyFirstRequest(): void
    {
        $this->settleMinute();
        $ip = $this->ip();
        $first = null;
        for ($i = 1; $i <= Limits::ANON_PER_MINUTE; $i++) {
            $r = $this->ping($ip);
            $this->assertSame(200, $r->status, "request $i");
            $first ??= $r;
        }
        $this->assertSame((string) Limits::ANON_PER_MINUTE, $this->header($first, 'RateLimit-Limit'));
        $this->assertSame((string) (Limits::ANON_PER_MINUTE - 1), $this->header($first, 'RateLimit-Remaining'));
        $this->assertSame('0', $this->header($r, 'RateLimit-Remaining'), 'the 60th request leaves nothing');

        $refused = $this->ping($ip);
        $this->assertLimited($refused);
        $this->assertSame('60', $this->header($refused, 'RateLimit-Limit'));
        $this->assertSame('0', $this->header($refused, 'RateLimit-Remaining'));
        $this->assertLessThanOrEqual(60, (int) $this->header($refused, 'Retry-After'));
        $this->assertSame($this->header($refused, 'Retry-After'), $this->header($refused, 'RateLimit-Reset'));

        $this->assertSame(200, $this->ping($this->ip())->status, 'another address is untouched');
        $this->assertSame(60, (int) $this->store->get($this->minuteKey('anon', $ip)), 'a refusal is refunded, not counted');
    }

    public function testAnonymousDailyCapOf2000(): void
    {
        $this->settleMinute();
        $ip = $this->ip();
        $this->store->set($this->dayKey('anon', $ip), Limits::ANON_PER_DAY - 1, 3600);
        $this->assertSame(200, $this->ping($ip)->status, 'the 2000th call of the day');
        $r = $this->ping($ip);
        $this->assertLimited($r);
        $this->assertSame('2000', $this->header($r, 'RateLimit-Limit'));
        $this->assertLessThanOrEqual(86400, (int) $this->header($r, 'Retry-After'));
        $this->assertSame(Limits::ANON_PER_DAY, (int) $this->store->get($this->dayKey('anon', $ip)));
        $this->assertSame(1, (int) $this->store->get($this->minuteKey('anon', $ip)), 'the refused call was refunded from the minute bucket');
    }

    public function testIpv6AddressesInOneSlash64ShareTheBucket(): void
    {
        $this->settleMinute();
        $net = sprintf('2001:db8:%x:%x', random_int(1, 0xfffe), random_int(1, 0xfffe));
        $a = $net . '::1';
        $b = $net . ':ffff:ffff:ffff:ffff';
        $other = sprintf('2001:db8:%x:%x::1', random_int(1, 0xfffe), random_int(1, 0xfffe));
        $this->assertNotSame(Limiter::ipBucketId($a), Limiter::ipBucketId($other));
        $this->store->set($this->minuteKey('anon', Limiter::ipBucketId($a)), Limits::ANON_PER_MINUTE, 120);

        $this->assertLimited($this->ping($a));
        $this->assertLimited($this->ping($b), 'rate_limited');
        $this->assertSame(200, $this->ping($other)->status, 'a different /64 is a different client');
    }

    // ---- keys ---------------------------------------------------------------------------

    public function testTierDefaultsAreAdvertisedInHeaders(): void
    {
        $secret = $this->seedKey(['key_type' => 'secret', 'scopes' => ['players:read']]);
        $publishable = $this->seedKey(['key_type' => 'publishable', 'scopes' => ['players:read']]);
        $this->assertRateHeaders($this->ping($this->ip(), ['key' => $secret['key']]), Limits::SECRET_PER_MINUTE);
        $this->assertSame('600', $this->header($this->ping($this->ip(), ['key' => $secret['key']]), 'RateLimit-Limit'));
        $this->assertSame('300', $this->header($this->ping($this->ip(), ['key' => $publishable['key']]), 'RateLimit-Limit'));
        $override = $this->seedKey(['key_type' => 'secret', 'rate_per_minute' => 7, 'scopes' => ['players:read']]);
        $this->assertSame('7', $this->header($this->ping($this->ip(), ['key' => $override['key']]), 'RateLimit-Limit'), 'a per-key override replaces the tier default');
    }

    public function testPerKeyMinuteLimitForBothTiers(): void
    {
        $this->settleMinute();
        foreach (['secret' => Limits::SECRET_PER_MINUTE, 'publishable' => Limits::PUBLISHABLE_PER_MINUTE] as $type => $limit) {
            $k = $this->seedKey(['key_type' => $type, 'scopes' => ['players:read']]);
            $id = (string) $k['row']['api_key_id'];
            $this->store->set($this->minuteKey('key', $id), $limit - 1, 120);
            $this->assertSame(200, $this->ping($this->ip(), ['key' => $k['key']])->status, "$type: call number $limit");
            $r = $this->ping($this->ip(), ['key' => $k['key']]);
            $this->assertLimited($r);
            $this->assertSame((string) $limit, $this->header($r, 'RateLimit-Limit'), $type);
            $this->assertSame($limit, (int) $this->store->get($this->minuteKey('key', $id)), "$type: refusal refunded");
        }
    }

    public function testASecondKeyDoesNotShareTheFirstKeysBucketOrTheAnonymousOne(): void
    {
        $this->settleMinute();
        $a = $this->seedKey(['key_type' => 'secret', 'rate_per_minute' => 1, 'scopes' => ['players:read']]);
        $b = $this->seedKey(['key_type' => 'secret', 'scopes' => ['players:read']]);
        $ip = $this->ip();
        $this->assertSame(200, $this->ping($ip, ['key' => $a['key']])->status);
        $this->assertLimited($this->ping($ip, ['key' => $a['key']]));
        $this->assertSame(200, $this->ping($ip, ['key' => $b['key']])->status);
        $this->assertSame(200, $this->ping($ip)->status, 'keyless on the same address');
    }

    public function testPublishableKeyPerIpSubLimitInsideTheKeyBucket(): void
    {
        $this->settleMinute();
        $k = $this->seedKey(['key_type' => 'publishable', 'scopes' => ['players:read']]);
        $id = (string) $k['row']['api_key_id'];
        $a = $this->ip();
        $b = $this->ip();
        $this->store->set($this->minuteKey('keyip', $id . ':' . $a), Limits::PUBLISHABLE_IP_PER_MINUTE - 1, 120);

        $this->assertSame(200, $this->ping($a, ['key' => $k['key']])->status, 'the 120th from this address');
        $this->assertLimited($this->ping($a, ['key' => $k['key']]));
        $this->assertSame(200, $this->ping($b, ['key' => $k['key']])->status, 'another address under the same key');
        // 1 + 1 (a, a-refused refunded) + 1 (b): the refused call must not drain the shared key bucket
        $this->assertSame(2, (int) $this->store->get($this->minuteKey('key', $id)), 'the shared key bucket was refunded');
    }

    public function testPublishableKeyPerIpDailyCapOf5000(): void
    {
        $this->settleMinute();
        $k = $this->seedKey(['key_type' => 'publishable', 'scopes' => ['players:read']]);
        $id = (string) $k['row']['api_key_id'];
        $ip = $this->ip();
        $this->store->set($this->dayKey('keyip', $id . ':' . $ip), Limits::PUBLISHABLE_IP_PER_DAY - 1, 3600);
        $this->assertSame(200, $this->ping($ip, ['key' => $k['key']])->status);
        $this->assertLimited($this->ping($ip, ['key' => $k['key']]));
        $this->assertSame(200, $this->ping($this->ip(), ['key' => $k['key']])->status);
    }

    public function testDailyQuotaRefusesWithQuotaExceededOnceTheCachedCountExpires(): void
    {
        $this->settleMinute();
        $k = $this->seedKey(['key_type' => 'secret', 'quota_per_day' => 2, 'scopes' => ['players:read']]);
        $id = (int) $k['row']['api_key_id'];
        $ip = $this->ip();
        $this->assertSame(200, $this->ping($ip, ['key' => $k['key']])->status);
        $this->assertSame(200, $this->ping($ip, ['key' => $k['key']])->status);
        // Measured behaviour: the day's call count is cached for QUOTA_CACHE_TTL seconds, so enforcement lags that long.
        $cacheKey = 'rl:quota:' . $id . ':' . gmdate('Ymd');
        $this->assertSame(0, (int) $this->store->get($cacheKey), 'the first call cached a count of zero');
        $this->store->delete($cacheKey); // what the 60 s expiry does
        $r = $this->ping($ip, ['key' => $k['key']]);
        $this->assertLimited($r, 'quota_exceeded');
        $this->assertSame('2', $this->header($r, 'RateLimit-Limit'));
        $this->assertSame('0', $this->header($r, 'RateLimit-Remaining'));
        $this->assertLessThanOrEqual(86400, (int) $this->header($r, 'Retry-After'));
    }

    // ---- cost classes -------------------------------------------------------------------

    public function testCostClassesAreChargedToTheBucket(): void
    {
        $this->settleMinute();
        $k = $this->seedKey(['key_type' => 'secret', 'scopes' => ['players:read']]);
        $id = (string) $k['row']['api_key_id'];
        $ip = $this->ip();
        // cost 25: charged before scope and policy, so a key without admin:read still pays
        $r = $this->call('GET', '/v2/admin/dashboard-stats', ['key' => $k['key'], 'ip' => $ip]);
        $this->assertProblem($r, 403, 'insufficient_scope');
        $this->assertSame(25, (int) $this->store->get($this->minuteKey('key', $id)), 'one cost-25 call consumes 25');
        // cost 5, then cost 1
        $this->call('GET', '/v2/reports/top-parks', ['key' => $k['key'], 'ip' => $ip]);
        $this->assertSame(30, (int) $this->store->get($this->minuteKey('key', $id)));
        $this->ping($ip, ['key' => $k['key']]);
        $this->assertSame(31, (int) $this->store->get($this->minuteKey('key', $id)));
    }

    public function testACostTwentyFiveCallThatDoesNotFitIsRefusedWholeAndRefunded(): void
    {
        $this->settleMinute();
        $k = $this->seedKey(['key_type' => 'secret', 'scopes' => ['admin:read']]);
        $id = (string) $k['row']['api_key_id'];
        $this->store->set($this->minuteKey('key', $id), Limits::SECRET_PER_MINUTE - 24, 120); // room for 24
        $r = $this->call('GET', '/v2/admin/dashboard-stats', ['key' => $k['key'], 'ip' => $this->ip()]);
        $this->assertLimited($r);
        $this->assertSame(Limits::SECRET_PER_MINUTE - 24, (int) $this->store->get($this->minuteKey('key', $id)), 'nothing was consumed');
        $this->assertSame(200, $this->ping($this->ip(), ['key' => $k['key']])->status, 'a cost-1 call still fits');
    }

    public function testAnonymousCostFiveRouteConsumesFive(): void
    {
        $this->settleMinute();
        $ip = $this->ip();
        $r = $this->call('GET', '/v2/reports/top-parks', ['ip' => $ip]);
        $this->assertNotSame(429, $r->status);
        $this->assertSame(5, (int) $this->store->get($this->minuteKey('anon', Limiter::ipBucketId($ip))));
        $this->assertSame(5, (int) $this->store->get($this->dayKey('anon', Limiter::ipBucketId($ip))));
    }

    // ---- failed authentication ----------------------------------------------------------

    public function testFailedAuthenticationBucketRefusesTheThirtyFirstBadKeyBeforeAnyLookup(): void
    {
        $this->settleMinute();
        $ip = $this->ip();
        $bad = 'ork_sk_' . str_repeat('a', 12) . '_' . str_repeat('b', 40);
        for ($i = 1; $i <= Limits::AUTH_FAIL_PER_MINUTE; $i++) {
            $r = $this->ping($ip, ['key' => $bad]);
            $this->assertSame(401, $r->status, "bad key $i");
        }
        $this->assertLimited($this->ping($ip, ['key' => $bad]));
        // checked before key lookup: even a VALID key from this address is refused now
        $valid = $this->seedKey(['key_type' => 'secret', 'scopes' => ['players:read']]);
        $this->assertLimited($this->ping($ip, ['key' => $valid['key']]));
        $this->assertSame(200, $this->ping($this->ip(), ['key' => $valid['key']])->status, 'another address is fine');
        $this->assertSame(200, $this->ping($ip)->status, 'a keyless request carries no credential and is not gated by it');
    }

    // ---- login: per IP, per username, lockout -------------------------------------------

    public function testLoginPerIpLimitRefusesTheEleventhAttempt(): void
    {
        $this->settleMinute();
        $ip = $this->ip();
        $key = $this->seedKey(['scopes' => ['account']]);
        for ($i = 1; $i <= Limits::LOGIN_IP_PER_MINUTE; $i++) {
            $r = $this->login('nobody-' . bin2hex(random_bytes(5)), 'x', $ip, $key['key']);
            $this->assertProblem($r, 401, 'invalid_credentials');
        }
        $r = $this->login('nobody-' . bin2hex(random_bytes(5)), 'x', $ip, $key['key']);
        $this->assertLimited($r);
        $this->assertSame('10', $this->header($r, 'RateLimit-Limit'));
        $this->assertProblem($this->login('nobody-' . bin2hex(random_bytes(5)), 'x', $this->ip(), $key['key']), 401, 'invalid_credentials');
    }

    public function testLoginPerIpBucketIsSharedAcrossAnIpv6Slash64(): void
    {
        $this->settleMinute();
        $net = sprintf('2001:db8:%x:%x', random_int(1, 0xfffe), random_int(1, 0xfffe));
        $this->store->set($this->minuteKey('login', Limiter::ipBucketId($net . '::1')), Limits::LOGIN_IP_PER_MINUTE, 120);
        $r = $this->login('nobody-' . bin2hex(random_bytes(5)), 'x', $net . ':dead:beef:0:1');
        $this->assertLimited($r);
        $this->assertProblem($this->login('nobody-' . bin2hex(random_bytes(5)), 'x', sprintf('2001:db8:%x:%x::1', random_int(1, 0xfffe), random_int(1, 0xfffe))), 401, 'invalid_credentials');
    }

    public function testUsernameLockoutAfterFiveFailuresRefusesEvenTheCorrectPassword(): void
    {
        $this->settleMinute();
        [$id, $user] = $this->player('Correct horse 1');
        $key = $this->seedKey(['scopes' => ['account']]);
        for ($i = 1; $i <= Limits::LOGIN_USER_FAILURES; $i++) {
            // a fresh address each time: the lockout is per username, independent of the address
            $this->assertProblem($this->login($user, 'wrong-' . $i, $this->ip(), $key['key']), 401, 'invalid_credentials');
        }
        $locked = $this->login($user, 'Correct horse 1', $this->ip(), $key['key']);
        $this->assertLimited($locked);
        $this->assertLessThanOrEqual(Limits::LOGIN_USER_WINDOW, (int) $this->header($locked, 'Retry-After'), 'lockout is capped at 15 minutes');
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $id)->fetchColumn(), 'no session was minted during the lockout');
        // flat until the window ends: more refused attempts do not extend or deepen it
        $again = $this->login($user, 'Correct horse 1', $this->ip(), $key['key']);
        $this->assertLimited($again);
        $this->assertLessThanOrEqual((int) $this->header($locked, 'Retry-After'), (int) $this->header($again, 'Retry-After'));
        // another username is untouched
        $this->assertProblem($this->login('someone-else-' . bin2hex(random_bytes(4)), 'x', $this->ip(), $key['key']), 401, 'invalid_credentials');
    }

    public function testCaseAccentAndTrailingSpaceVariantsOfAUsernameShareOneBucket(): void
    {
        $this->settleMinute();
        [, $user] = $this->player('Correct horse 1');
        $key = $this->seedKey(['scopes' => ['account']]);
        $variants = [
            $user,
            strtolower($user),
            str_replace('A', "\u{00C1}", $user) . '  ',
            ucfirst(strtolower($user)),
            strtoupper($user) . ' ',
        ];
        foreach ($variants as $i => $name) {
            $this->assertProblem($this->login($name, 'wrong', $this->ip(), $key['key']), 401, 'invalid_credentials');
        }
        // the sixth attempt, under yet another spelling, is the locked one
        $this->assertLimited($this->login(' ' . strtolower($user) . ' ', 'Correct horse 1', $this->ip(), $key['key']));
        $this->assertLimited($this->login(str_replace('A', "\u{00C0}", $user), 'Correct horse 1', $this->ip(), $key['key']));
    }

    public function testUnknownUsernamesAreThrottledLikeKnownOnes(): void
    {
        $this->settleMinute();
        $key = $this->seedKey(['scopes' => ['account']]);
        $name = 'ghost-' . bin2hex(random_bytes(5));
        for ($i = 1; $i <= Limits::LOGIN_USER_FAILURES; $i++) {
            $this->assertProblem($this->login($name, 'x', $this->ip(), $key['key']), 401, 'invalid_credentials');
        }
        $this->assertLimited($this->login(strtoupper($name), 'x', $this->ip(), $key['key']));
    }

    public function testASuccessfulLoginClearsTheUsernameCounter(): void
    {
        $this->settleMinute();
        [, $user] = $this->player('Correct horse 1');
        $key = $this->seedKey(['scopes' => ['account']]);
        for ($i = 0; $i < Limits::LOGIN_USER_FAILURES - 1; $i++) {
            $this->assertProblem($this->login($user, 'wrong', $this->ip(), $key['key']), 401, 'invalid_credentials');
        }
        $this->assertSame(201, $this->login($user, 'Correct horse 1', $this->ip(), $key['key'])->status);
        for ($i = 0; $i < Limits::LOGIN_USER_FAILURES; $i++) {
            $this->assertProblem($this->login($user, 'wrong', $this->ip(), $key['key']), 401, 'invalid_credentials');
        }
        $this->assertLimited($this->login($user, 'wrong', $this->ip(), $key['key']));
    }

    // ---- login failure counters and alerts ----------------------------------------------

    public function testPerKeyAndSiteWideLoginFailureCountersRaiseTheirAlertOnce(): void
    {
        $this->settleHour();
        $limiter = new Limiter($this->store);
        $hour = gmdate('YmdH');
        $this->store->set('rl:login_key:77:' . $hour, Limits::LOGIN_KEY_FAILURES_PER_HOUR - 1, 7200);
        $this->store->set('rl:login_site:' . $hour, Limits::LOGIN_SITE_FAILURES_PER_HOUR - 1, 7200);
        $this->assertSame(['key_threshold' => true, 'site_threshold' => true], $limiter->loginFailed('b', 77), 'the 200th and the 2000th');
        $this->assertSame(['key_threshold' => false, 'site_threshold' => false], $limiter->loginFailed('b', 77), 'fires once, as the line is crossed');
        $this->assertSame(['key_threshold' => false, 'site_threshold' => false], (new Limiter($this->store))->loginFailed('b', 78));
        $this->assertSame(200, Limits::LOGIN_KEY_FAILURES_PER_HOUR);
    }

    public function testARealFailedLoginCrossesTheKeyAndSiteThresholds(): void
    {
        $this->settleHour();
        $this->settleMinute();
        $key = $this->seedKey(['scopes' => ['account']]);
        $keyId = (int) $key['row']['api_key_id'];
        $this->store->set('rl:login_key:' . $keyId . ':' . gmdate('YmdH'), Limits::LOGIN_KEY_FAILURES_PER_HOUR - 1, 7200);
        $this->store->set('rl:login_site:' . gmdate('YmdH'), Limits::LOGIN_SITE_FAILURES_PER_HOUR - 1, 7200);
        $r = $this->login('ghost-' . bin2hex(random_bytes(5)), 'x', $this->ip(), $key['key']);
        $this->assertProblem($r, 401, 'invalid_credentials');
        $this->assertSame(Limits::LOGIN_KEY_FAILURES_PER_HOUR, (int) $this->store->get('rl:login_key:' . $keyId . ':' . gmdate('YmdH')));
        $this->assertSame(Limits::LOGIN_SITE_FAILURES_PER_HOUR, (int) $this->store->get('rl:login_site:' . gmdate('YmdH')));
        // The alerts themselves are `auth.login_failed` burst events: ApiAudit aggregates those in memcached, and the
        // host-side Memcached stub (tests/bootstrap.php) swallows them, so this test proves the crossing (counters at
        // exactly the thresholds, and a failed login's 401 unchanged by it), not the audit row.
    }

    // ---- self-registration and username availability ------------------------------------

    public function testSelfRegistrationIsFivePerHourPerIp(): void
    {
        $this->settleHour();
        $limiter = new Limiter($this->store);
        $ip = $this->ip();
        for ($i = 1; $i <= Limits::REGISTER_IP_PER_HOUR; $i++) {
            $limiter->registerGate($ip);
        }
        $this->expectProblem(fn () => $limiter->registerGate($ip), 429, 'rate_limited');
        $limiter->registerGate($this->ip());
        $this->expectProblem(fn () => $limiter->registerGate($ip), 429, 'rate_limited');
    }

    public function testUsernameAvailabilityHasItsOwnIpBucketAndAnActorBucket(): void
    {
        $this->settleHour();
        $limiter = new Limiter($this->store);
        $ip = $this->ip();
        for ($i = 1; $i <= Limits::USERNAME_AVAILABILITY_IP_PER_HOUR; $i++) {
            $limiter->usernameAvailabilityGate($ip, 0);
        }
        $this->expectProblem(fn () => $limiter->usernameAvailabilityGate($ip, 0), 429, 'rate_limited');
        $limiter->registerGate($ip); // a name probe never spends the registration allowance

        // 30/hour per actor, from many addresses (each within its own 5)
        $actor = random_int(900000000, 999999999);
        for ($i = 1; $i <= Limits::USERNAME_AVAILABILITY_ACTOR_PER_HOUR; $i++) {
            $limiter->usernameAvailabilityGate($this->ip(), $actor);
        }
        $fresh = $this->ip();
        $this->expectProblem(fn () => $limiter->usernameAvailabilityGate($fresh, $actor), 429, 'rate_limited');
        $this->assertSame(0, (int) $this->store->get('rl:username_avail_ip:' . $fresh . ':h' . gmdate('YmdH')), 'the address spend was refunded');
    }

    // ---- site-wide upstream caps and semaphores -----------------------------------------

    public function testSiteWideUpstreamCapsStopAtTheConfiguredNumber(): void
    {
        $limiter = new Limiter($this->store);
        foreach (['geocode', 'weather_archive'] as $upstream) {
            $cap = Limits::upstreamDailyCap($upstream);
            $this->assertGreaterThan(0, $cap);
            $this->store->set($this->dayKey('upstream', $upstream), $cap - 1, 3600);
            $this->assertTrue($limiter->consumeUpstream($upstream), "$upstream: the last permitted call");
            $this->assertFalse($limiter->consumeUpstream($upstream), "$upstream: spent for the day");
            $this->assertSame($cap, (int) $this->store->get($this->dayKey('upstream', $upstream)), 'a refusal is refunded');
        }
        $this->assertSame(500, Limits::upstreamDailyCap('geocode'), 'defaults when the deployment constants are absent');
    }

    public function testReportSemaphoreAnswers503BusyBeyondFourRunningQueries(): void
    {
        for ($i = 0; $i < Limits::REPORT_CONCURRENCY; $i++) {
            $this->assertTrue($this->store->add('sem:report:' . $i, 'held', 30));
        }
        $params = ['from' => date('Y-m-d', strtotime('-60 days')), 'to' => date('Y-m-d')];
        $r = $this->call('GET', '/v2/reports/top-parks', ['ip' => $this->ip(), 'query' => $params]);
        $this->assertProblem($r, 503, 'busy');
        $this->assertSame('5', $this->header($r, 'Retry-After'));
        $this->store->delete('sem:report:2');
        $this->assertNotSame(503, $this->call('GET', '/v2/reports/top-parks', ['ip' => $this->ip(), 'query' => $params])->status, 'a freed slot is usable');
        $this->assertNull($this->store->get('sem:report:2'), 'the slot the call took was released');
    }

    public function testExplorerSemaphoreHoldsFourSlotsAndAFifthIsBusy(): void
    {
        $sem = new Semaphore($this->store);
        $tokens = [];
        for ($i = 0; $i < Limits::EXPLORER_CONCURRENCY; $i++) {
            $t = $sem->acquire('explorer', Limits::EXPLORER_CONCURRENCY, Limits::EXPLORER_LEASE);
            $this->assertNotNull($t);
            $tokens[] = $t;
        }
        $this->assertNull($sem->acquire('explorer', Limits::EXPLORER_CONCURRENCY, Limits::EXPLORER_LEASE));
        $this->expectProblem(fn () => $sem->guard('explorer', Limits::EXPLORER_CONCURRENCY, fn () => 1, Limits::EXPLORER_LEASE), 503, 'busy');
        $sem->release($tokens[1]);
        $this->assertSame('ran', $sem->guard('explorer', Limits::EXPLORER_CONCURRENCY, fn () => 'ran', Limits::EXPLORER_LEASE));
        $this->assertSame(45, Limits::EXPLORER_LEASE);
        $this->assertSame(4, Limits::REPORT_CONCURRENCY);
    }

    public function testSemaphoreSlotIsReleasedWhenTheWorkThrows(): void
    {
        $sem = new Semaphore($this->store);
        try {
            $sem->guard('report', 1, static function (): void {
                throw new RuntimeException('boom');
            });
            $this->fail('expected the exception');
        } catch (RuntimeException) {
        }
        $this->assertSame('ok', $sem->guard('report', 1, fn () => 'ok'));
    }

    // ---- headers ------------------------------------------------------------------------

    public function testRateLimitHeadersOnSuccessAndOnRefusal(): void
    {
        $this->settleMinute();
        $ip = $this->ip();
        $ok = $this->ping($ip);
        $this->assertRateHeaders($ok, 60);
        $this->assertSame('', $this->header($ok, 'Retry-After'), 'Retry-After only on 429');
        $this->assertLessThanOrEqual(60, (int) $this->header($ok, 'RateLimit-Reset'));
        $this->assertGreaterThan(0, (int) $this->header($ok, 'RateLimit-Reset'));

        $this->store->set($this->minuteKey('anon', $ip), 60, 120);
        $no = $this->ping($ip);
        $this->assertLimited($no);
        $this->assertRateHeaders($no, 60);
        $this->assertNotSame('', $this->header($no, 'X-Request-Id'));
    }

    // ---- store failure ------------------------------------------------------------------

    public function testStoreFailureFailsOpenAndLogsForOrdinaryBuckets(): void
    {
        $log = [];
        $this->kernelOverrides['store'] = new RateLimitTestThrowingStore();
        $this->kernelOverrides['logger'] = static function (string $line) use (&$log): void {
            $log[] = $line;
        };
        $k = $this->seedKey(['scopes' => ['players:read']]);
        $this->assertSame(200, $this->ping($this->ip())->status, 'anonymous');
        $this->assertSame(200, $this->ping($this->ip(), ['key' => $k['key']])->status, 'keyed');
        $this->assertNotSame([], $log, 'the failure is logged');
        $this->assertStringContainsString('failing open', $log[0]);
    }

    public function testStoreFailureFailsClosedWith503OnLogin(): void
    {
        $this->kernelOverrides['store'] = new RateLimitTestThrowingStore();
        $this->kernelOverrides['logger'] = static function (string $line): void {
        };
        $r = $this->login('ghost-' . bin2hex(random_bytes(4)), 'x', $this->ip());
        $this->assertProblem($r, 503, 'unavailable');
        $this->assertSame('5', $this->header($r, 'Retry-After'));
    }

    public function testStoreFailureFailsClosedForRegistrationAndUsernameAvailability(): void
    {
        $limiter = new Limiter(new RateLimitTestThrowingStore(), null, null, static function (string $line): void {
        });
        $this->expectProblem(fn () => $limiter->registerGate($this->ip()), 503, 'unavailable');
        $this->expectProblem(fn () => $limiter->usernameAvailabilityGate($this->ip(), 0), 503, 'unavailable');
        $this->expectProblem(fn () => $limiter->usernameAvailabilityGate($this->ip(), 5), 503, 'unavailable');
        $this->assertSame(['login', 'login_user', 'register', 'username_avail', 'username_avail_ip', 'qual_open'], Limits::FAIL_CLOSED);
    }

    public function testFailedAuthenticationBucketFailsOpenWhenTheStoreIsDown(): void
    {
        $this->kernelOverrides['store'] = new RateLimitTestThrowingStore();
        $this->kernelOverrides['logger'] = static function (string $line): void {
        };
        $bad = 'ork_sk_' . str_repeat('c', 12) . '_' . str_repeat('d', 40);
        $r = $this->ping($this->ip(), ['key' => $bad]);
        $this->assertSame(401, $r->status, 'a bad key is a 401 (authentication fails closed), never a 503 or a pass');
        $this->assertNotSame(503, $r->status);
    }

    public function testAuthenticationItselfStillFailsClosedWhenTheStoreIsDown(): void
    {
        $this->kernelOverrides['store'] = new RateLimitTestThrowingStore();
        $this->kernelOverrides['logger'] = static function (string $line): void {
        };
        $r = $this->call('GET', '/v2/me', ['ip' => $this->ip()]);
        $this->assertSame(401, $r->status, 'no credential, no data');
    }

    // ---- values against overview 6.4 ----------------------------------------------------

    public function testLimitsMatchOverviewSection64(): void
    {
        $this->assertSame([60, 2000], [Limits::ANON_PER_MINUTE, Limits::ANON_PER_DAY]);
        $this->assertSame([300, 100000, 120, 5000], [Limits::PUBLISHABLE_PER_MINUTE, Limits::PUBLISHABLE_PER_DAY, Limits::PUBLISHABLE_IP_PER_MINUTE, Limits::PUBLISHABLE_IP_PER_DAY]);
        $this->assertSame([600, 250000], [Limits::SECRET_PER_MINUTE, Limits::SECRET_PER_DAY]);
        $this->assertSame([10, 5, 900, 200], [Limits::LOGIN_IP_PER_MINUTE, Limits::LOGIN_USER_FAILURES, Limits::LOGIN_USER_WINDOW, Limits::LOGIN_KEY_FAILURES_PER_HOUR]);
        $this->assertSame([5, 5, 30, 30], [Limits::REGISTER_IP_PER_HOUR, Limits::USERNAME_AVAILABILITY_IP_PER_HOUR, Limits::USERNAME_AVAILABILITY_ACTOR_PER_HOUR, Limits::AUTH_FAIL_PER_MINUTE]);
        $this->assertSame([4, 4], [Limits::REPORT_CONCURRENCY, Limits::EXPLORER_CONCURRENCY]);
        $this->assertSame(['minute' => 600, 'day' => 250000], Limits::forKeyType('secret'));
        $this->assertSame(['minute' => 300, 'day' => 100000], Limits::forKeyType('publishable'));
    }

    // ---- helpers continued --------------------------------------------------------------

    private function expectProblem(callable $fn, int $status, string $code): void
    {
        try {
            $fn();
        } catch (Problem $p) {
            $this->assertSame($status, $p->status);
            $this->assertSame($code, $p->errorCode);
            return;
        }
        $this->fail("expected a $status $code problem");
    }
}

/** A limiter store whose backend is unreachable: every call throws, as MemcachedStore does. */
final class RateLimitTestThrowingStore implements Store
{
    public function increment(string $key, int $by, int $ttl): int
    {
        throw new RuntimeException('memcached down');
    }

    public function decrement(string $key, int $by): void
    {
        throw new RuntimeException('memcached down');
    }

    public function add(string $key, int|string $value, int $ttl): bool
    {
        throw new RuntimeException('memcached down');
    }

    public function set(string $key, int|string $value, int $ttl): void
    {
        throw new RuntimeException('memcached down');
    }

    public function get(string $key): int|string|null
    {
        throw new RuntimeException('memcached down');
    }

    public function delete(string $key): void
    {
        throw new RuntimeException('memcached down');
    }
}
