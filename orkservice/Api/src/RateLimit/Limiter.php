<?php

declare(strict_types=1);

namespace Ork\Api\RateLimit;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * Fixed-window rate limiter (overview 6.4). Minute windows are keyed
 * rl:{bucket}:{id}:{minute}, day windows rl:{bucket}:{id}:d{Ymd} (UTC).
 * Store failures fail open (logged once a minute) except for the buckets in
 * Limits::FAIL_CLOSED, which answer 503 unavailable.
 */
final class Limiter
{
    private int $lastLogMinute = -1;

    /** @var callable */
    private $clock;
    /** @var callable|null fn(int $keyId): int */
    private $dailyCalls;
    /** @var callable|null fn(string): void */
    private $logger;

    public function __construct(
        private readonly Store $store,
        ?callable $dailyCalls = null,
        ?callable $clock = null,
        ?callable $logger = null
    ) {
        $this->dailyCalls = $dailyCalls;
        $this->clock = $clock ?? static fn (): int => time();
        $this->logger = $logger;
    }

    /** IPv4 as is, IPv6 truncated to its /64 (IPv4-mapped IPv6 counts as the IPv4 address). */
    public static function ipBucketId(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return $ip;
        }
        if (strlen($bin) === 4) {
            return $ip;
        }
        if (strncmp($bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff", 12) === 0) {
            return (string) inet_ntop(substr($bin, 12));
        }
        return bin2hex(substr($bin, 0, 8)) . '/64';
    }

    /**
     * Consumes $cost from a one-minute window.
     *
     * @return array{allowed: bool, limit: int, remaining: int, reset: int}
     */
    public function hitMinute(string $bucket, string $id, int $limit, int $cost = 1): array
    {
        $now = $this->now();
        $minute = intdiv($now, 60);
        return $this->hit('rl:' . $bucket . ':' . $id . ':' . $minute, $bucket, $limit, $cost, Limits::MINUTE_TTL, ($minute + 1) * 60 - $now);
    }

    /** Consumes $cost from the UTC day window. @return array{allowed: bool, limit: int, remaining: int, reset: int} */
    public function hitDay(string $bucket, string $id, int $limit, int $cost = 1): array
    {
        $now = $this->now();
        return $this->hit('rl:' . $bucket . ':' . $id . ':d' . gmdate('Ymd', $now), $bucket, $limit, $cost, Limits::DAY_TTL, $this->secondsToMidnight($now));
    }

    /** Consumes $cost from the UTC hour window. @return array{allowed: bool, limit: int, remaining: int, reset: int} */
    public function hitHour(string $bucket, string $id, int $limit, int $cost = 1): array
    {
        $now = $this->now();
        return $this->hit('rl:' . $bucket . ':' . $id . ':h' . gmdate('YmdH', $now), $bucket, $limit, $cost, 7200, 3600 - ($now % 3600));
    }

    /**
     * Self-registration: 5/hour per IP. Fails closed (503) when the store is down.
     *
     * @throws Problem 429 rate_limited, 503 unavailable
     */
    public function registerGate(string $ip): void
    {
        $this->refuseIf($this->hitHour('register', self::ipBucketId($ip), Limits::REGISTER_IP_PER_HOUR));
    }

    /**
     * Username availability: its own 5/hour per IP bucket (a name probe must not spend the
     * self-registration allowance of the same address) and 30/hour per actor when there is one.
     * Fails closed.
     *
     * @throws Problem 429 rate_limited, 503 unavailable
     */
    public function usernameAvailabilityGate(string $ip, int $actorId): void
    {
        $ipId = self::ipBucketId($ip);
        $ipHit = $this->hitHour('username_avail_ip', $ipId, Limits::USERNAME_AVAILABILITY_IP_PER_HOUR);
        $this->refuseIf($ipHit);
        if ($actorId > 0) {
            $actorHit = $this->hitHour('username_avail', (string) $actorId, Limits::USERNAME_AVAILABILITY_ACTOR_PER_HOUR);
            if (!$actorHit['allowed']) {
                $this->store->decrement('rl:username_avail_ip:' . $ipId . ':h' . gmdate('YmdH', $this->now()), 1);
                $this->refuseIf($actorHit);
            }
        }
    }

    /** Current count of a minute window without consuming. */
    public function peekMinute(string $bucket, string $id): int
    {
        try {
            return (int) $this->store->get('rl:' . $bucket . ':' . $id . ':' . intdiv($this->now(), 60));
        } catch (\Throwable $e) {
            $this->storeFailed($bucket, $e);
            return 0;
        }
    }

    /**
     * Applies every limit that belongs to the request's principal and returns the
     * RateLimit-* headers of its primary per-minute bucket.
     *
     * @return array<string, string>
     * @throws Problem 429 rate_limited / quota_exceeded, 503 unavailable
     */
    public function enforce(?Principal $principal, string $ip, int $cost = 1): array
    {
        $ipId = self::ipBucketId($ip);
        $cost = max(1, $cost);

        // Every consumed bucket key is remembered so that a refusal by a later bucket
        // refunds the earlier ones (one address at its sub-limit must not drain the shared bucket).
        $consumed = [];

        if ($principal === null || !$principal->hasKey()) {
            $minute = $this->take($this->hitMinute('anon', $ipId, Limits::ANON_PER_MINUTE, $cost), $consumed, $cost);
            $this->take($this->hitDay('anon', $ipId, Limits::ANON_PER_DAY, $cost), $consumed, $cost);
            return self::headers($minute);
        }

        $key = $principal->key ?? [];
        $keyId = $principal->keyId();
        $type = (string) ($key['key_type'] ?? 'publishable'); // unknown type gets the stricter tier
        $defaults = Limits::forKeyType($type);
        $perMinute = (int) ($key['rate_per_minute'] ?? 0) ?: $defaults['minute'];
        $perDay = (int) ($key['quota_per_day'] ?? 0) ?: $defaults['day'];

        $minute = $this->take($this->hitMinute('key', (string) $keyId, $perMinute, $cost), $consumed, $cost);

        if ($type === 'publishable') {
            $keyIp = $keyId . ':' . $ipId;
            $this->take($this->hitMinute('keyip', $keyIp, Limits::PUBLISHABLE_IP_PER_MINUTE, $cost), $consumed, $cost);
            $this->take($this->hitDay('keyip', $keyIp, Limits::PUBLISHABLE_IP_PER_DAY, $cost), $consumed, $cost);
        }

        $used = $this->callsToday($keyId);
        if ($used >= $perDay) {
            $this->refund($consumed, $cost);
            throw new Problem(
                429,
                ErrorCodes::QUOTA_EXCEEDED,
                'daily quota exceeded',
                'This key has used its daily quota of ' . $perDay . ' requests.',
                [],
                self::headers(['limit' => $perDay, 'remaining' => 0, 'reset' => $this->secondsToMidnight($this->now())])
                    + ['Retry-After' => (string) $this->secondsToMidnight($this->now())]
            );
        }
        return self::headers($minute);
    }

    // ---- failed authentication (3.10) -------------------------------------------------

    /**
     * Refuses when the IP already failed authentication 30 times this minute. Fails open
     * (overview 6.4) and only meant for requests that present a credential. Counted after
     * the 401, so a concurrent burst can overrun by the worker count (bounded, accepted).
     */
    public function authFailGate(string $ip): void
    {
        $ipId = self::ipBucketId($ip);
        $count = $this->peekCount('auth_fail', $ipId);
        if ($count >= Limits::AUTH_FAIL_PER_MINUTE) {
            $reset = 60 - ($this->now() % 60);
            throw new Problem(429, ErrorCodes::RATE_LIMITED, 'authentication failures', 'Too many failed authentication attempts.', [], [
                'Retry-After' => (string) $reset,
            ]);
        }
    }

    /** Counts one failed authentication for the IP. */
    public function authFailed(string $ip): void
    {
        $this->hitMinute('auth_fail', self::ipBucketId($ip), Limits::AUTH_FAIL_PER_MINUTE);
    }

    // ---- login (5.3) ------------------------------------------------------------------

    /**
     * Call BEFORE checking credentials. Atomically consumes one attempt from the
     * per-IP bucket (10/min) and from the per-username bucket (5 per 15 minutes; once
     * spent the username is refused until the window ends, at most 15 minutes), so
     * concurrent guesses cannot all pass before any failure is recorded.
     *
     * @param string $userId the username bucket id: any stable id that is the same for names the database treats as equal (F-24 uses the collation weight)
     * @throws Problem 429 rate_limited, 503 unavailable (store down: fails closed)
     */
    public function loginGate(string $ip, string $userId): void
    {
        $this->loginIpGate($ip);
        $this->loginUserGate($userId);
    }

    /** The per-IP half of loginGate (10/min); callers use it first so a refused address costs no lookup. @throws Problem */
    public function loginIpGate(string $ip): void
    {
        $this->refuseIf($this->hitMinute('login', self::ipBucketId($ip), Limits::LOGIN_IP_PER_MINUTE));
    }

    /** The per-username half of loginGate (5 per 15 minutes, flat until the window ends). @throws Problem */
    public function loginUserGate(string $userId): void
    {
        $now = $this->now();
        $window = intdiv($now, Limits::LOGIN_USER_WINDOW);
        $r = $this->hit(
            'rl:login_user:' . $userId . ':' . $window,
            'login_user',
            Limits::LOGIN_USER_FAILURES,
            1,
            Limits::LOGIN_USER_WINDOW * 2,
            ($window + 1) * Limits::LOGIN_USER_WINDOW - $now
        );
        $this->refuseIf($r);
    }

    /**
     * Records a failed login against the per-key (200/hour) and site-wide thresholds.
     * The username attempt was already counted by loginGate.
     *
     * @return array{key_threshold: bool, site_threshold: bool} true once, as the line is crossed
     */
    public function loginFailed(string $userId, int $keyId): array
    {
        $hour = gmdate('YmdH', $this->now());
        $keyHit = false;
        $siteHit = false;
        try {
            if ($keyId > 0) {
                $k = $this->store->increment('rl:login_key:' . $keyId . ':' . $hour, 1, 7200);
                $keyHit = $k === Limits::LOGIN_KEY_FAILURES_PER_HOUR;
            }
            $s = $this->store->increment('rl:login_site:' . $hour, 1, 7200);
            $siteHit = $s === Limits::LOGIN_SITE_FAILURES_PER_HOUR;
        } catch (\Throwable $e) {
            $this->storeFailed('login_counters', $e); // fail-open counters
        }
        return ['key_threshold' => $keyHit, 'site_threshold' => $siteHit];
    }

    /** Clears the username's attempt counter after a good login. */
    public function loginSucceeded(string $userId): void
    {
        try {
            $this->store->delete('rl:login_user:' . $userId . ':' . intdiv($this->now(), Limits::LOGIN_USER_WINDOW));
        } catch (\Throwable $e) {
            // best effort
        }
    }

    // ---- site-wide upstream caps ------------------------------------------------------

    /** Consumes one call of a paid upstream ('geocode' | 'weather_archive'). False once the site-wide daily cap is spent. */
    public function consumeUpstream(string $upstream): bool
    {
        $cap = Limits::upstreamDailyCap($upstream);
        return $this->hitDay('upstream', $upstream, $cap, 1)['allowed'];
    }

    // ---- internals --------------------------------------------------------------------

    /** @return array{allowed: bool, limit: int, remaining: int, reset: int} */
    private function hit(string $key, string $bucket, int $limit, int $cost, int $ttl, int $reset): array
    {
        try {
            $count = $this->store->increment($key, $cost, $ttl);
            if ($count > $limit) {
                // Refund, so a blocked client does not push its own window further out.
                $this->store->decrement($key, $cost);
                return ['allowed' => false, 'limit' => $limit, 'remaining' => 0, 'reset' => $reset, 'key' => null];
            }
            return ['allowed' => true, 'limit' => $limit, 'remaining' => $limit - $count, 'reset' => $reset, 'key' => $key];
        } catch (\Throwable $e) {
            $this->storeFailed($bucket, $e);
            return ['allowed' => true, 'limit' => $limit, 'remaining' => $limit, 'reset' => $reset, 'key' => null];
        }
    }

    /**
     * Records a consumed bucket, or on refusal refunds the earlier ones and throws 429.
     *
     * @param array{allowed: bool, limit: int, remaining: int, reset: int, key?: ?string} $r
     * @param string[] $consumed
     * @return array{allowed: bool, limit: int, remaining: int, reset: int}
     */
    private function take(array $r, array &$consumed, int $cost): array
    {
        if (!$r['allowed']) {
            $this->refund($consumed, $cost);
            $this->refuseIf($r);
        }
        if (($r['key'] ?? null) !== null) {
            $consumed[] = $r['key'];
        }
        return $r;
    }

    /** @param string[] $consumed */
    private function refund(array $consumed, int $cost): void
    {
        foreach ($consumed as $k) {
            try {
                $this->store->decrement($k, $cost);
            } catch (\Throwable $e) {
                // the counter expires on its own
            }
        }
    }

    private function peekCount(string $bucket, string $id): int
    {
        try {
            return (int) $this->store->get('rl:' . $bucket . ':' . $id . ':' . intdiv($this->now(), 60));
        } catch (\Throwable $e) {
            $this->storeFailed($bucket, $e);
            return 0;
        }
    }

    /**
     * Handles a store failure for a bucket: throws 503 for fail-closed buckets,
     * otherwise logs (once a minute) and returns so the caller allows the request.
     */
    private function storeFailed(string $bucket, \Throwable $e): void
    {
        if (in_array($bucket, Limits::FAIL_CLOSED, true)) {
            throw new Problem(503, ErrorCodes::UNAVAILABLE, 'rate limit store unavailable', 'The service is temporarily unavailable.', [], ['Retry-After' => '5']);
        }
        $minute = intdiv($this->now(), 60);
        if ($this->lastLogMinute !== $minute) {
            $this->lastLogMinute = $minute;
            $line = 'ork api rate limiter store failure (failing open): ' . $e->getMessage();
            $this->logger !== null ? ($this->logger)($line) : error_log($line);
        }
    }

    /** @param array{allowed: bool, limit: int, remaining: int, reset: int} $r */
    private function refuseIf(array $r): void
    {
        if (!$r['allowed']) {
            throw new Problem(429, ErrorCodes::RATE_LIMITED, 'rate limited', 'Too many requests; retry after ' . $r['reset'] . ' seconds.', [], self::headers($r) + [
                'Retry-After' => (string) max(1, $r['reset']),
            ]);
        }
    }

    /** @param array{limit: int, remaining: int, reset: int} $r @return array<string, string> */
    private static function headers(array $r): array
    {
        return [
            'RateLimit-Limit' => (string) $r['limit'],
            'RateLimit-Remaining' => (string) $r['remaining'],
            'RateLimit-Reset' => (string) $r['reset'],
        ];
    }

    private function callsToday(int $keyId): int
    {
        if ($this->dailyCalls === null || $keyId <= 0) {
            return 0;
        }
        $cacheKey = 'rl:quota:' . $keyId . ':' . gmdate('Ymd', $this->now());
        try {
            $cached = $this->store->get($cacheKey);
            if ($cached !== null) {
                return (int) $cached;
            }
        } catch (\Throwable $e) {
            $this->storeFailed('quota', $e);
        }
        try {
            $used = (int) ($this->dailyCalls)($keyId);
        } catch (\Throwable $e) {
            $this->logQuotaFailure($e);
            return 0;
        }
        try {
            $this->store->set($cacheKey, $used, Limits::QUOTA_CACHE_TTL);
        } catch (\Throwable $e) {
            // cache only
        }
        return $used;
    }

    private function logQuotaFailure(\Throwable $e): void
    {
        $line = 'ork api quota lookup failed (failing open): ' . $e->getMessage();
        $this->logger !== null ? ($this->logger)($line) : error_log($line);
    }

    private function secondsToMidnight(int $now): int
    {
        return 86400 - ($now % 86400);
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }
}
