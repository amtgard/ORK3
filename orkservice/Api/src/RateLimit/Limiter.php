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
    private static int $lastLogMinute = -1;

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

        if ($principal === null || !$principal->hasKey()) {
            $minute = $this->hitMinute('anon', $ipId, Limits::ANON_PER_MINUTE, $cost);
            $this->refuseIf($minute);
            $this->refuseIf($this->hitDay('anon', $ipId, Limits::ANON_PER_DAY, $cost));
            return self::headers($minute);
        }

        $key = $principal->key ?? [];
        $keyId = $principal->keyId();
        $type = (string) ($key['key_type'] ?? 'secret');
        $defaults = Limits::forKeyType($type);
        $perMinute = (int) ($key['rate_per_minute'] ?? 0) ?: $defaults['minute'];
        $perDay = (int) ($key['quota_per_day'] ?? 0) ?: $defaults['day'];

        $minute = $this->hitMinute('key', (string) $keyId, $perMinute, $cost);
        $this->refuseIf($minute);

        if ($type === 'publishable') {
            $keyIp = $keyId . ':' . $ipId;
            $this->refuseIf($this->hitMinute('keyip', $keyIp, Limits::PUBLISHABLE_IP_PER_MINUTE, $cost));
            $this->refuseIf($this->hitDay('keyip', $keyIp, Limits::PUBLISHABLE_IP_PER_DAY, $cost));
        }

        $used = $this->callsToday($keyId);
        if ($used >= $perDay) {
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

    /** Refuses when the IP already failed authentication 30 times this minute. */
    public function authFailGate(string $ip): void
    {
        $ipId = self::ipBucketId($ip);
        $count = $this->peekFailClosed('auth_fail', $ipId);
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
     * Call before checking credentials: 10/min per IP, and the per-username lock.
     *
     * @param string $userId resolved player id as string, else UsernameFold::bucketId()
     * @throws Problem 429 rate_limited, 503 unavailable
     */
    public function loginGate(string $ip, string $userId): void
    {
        $this->refuseIf($this->hitMinute('login', self::ipBucketId($ip), Limits::LOGIN_IP_PER_MINUTE));
        try {
            $until = (int) $this->store->get('rl:login_lock:' . $userId);
        } catch (\Throwable $e) {
            $this->storeFailed('login_lock', $e);
            return;
        }
        $left = $until - $this->now();
        if ($left > 0) {
            throw new Problem(429, ErrorCodes::RATE_LIMITED, 'login locked', 'Too many failed sign-in attempts.', [], ['Retry-After' => (string) $left]);
        }
    }

    /**
     * Records a failed login. Past 5 failures in 15 minutes the username locks for
     * 30 s, doubling per further failure, capped at 15 minutes.
     *
     * @return array{locked_for: int, key_threshold: bool, site_threshold: bool}
     */
    public function loginFailed(string $userId, int $keyId): array
    {
        $now = $this->now();
        $lockedFor = 0;
        $keyHit = false;
        $siteHit = false;
        $window = intdiv($now, Limits::LOGIN_USER_WINDOW);
        $hour = gmdate('YmdH', $now);
        try {
            $n = $this->store->increment('rl:login_user:' . $userId . ':' . $window, 1, Limits::LOGIN_USER_WINDOW * 2);
            if ($n > Limits::LOGIN_USER_FAILURES) {
                $lockedFor = min(Limits::LOGIN_BACKOFF_CAP, Limits::LOGIN_BACKOFF_BASE * (2 ** min(10, $n - Limits::LOGIN_USER_FAILURES - 1)));
                $this->store->set('rl:login_lock:' . $userId, $now + $lockedFor, $lockedFor);
            }
        } catch (\Throwable $e) {
            $this->storeFailed('login_user', $e);
            return ['locked_for' => 0, 'key_threshold' => false, 'site_threshold' => false];
        }
        try {
            if ($keyId > 0) {
                $k = $this->store->increment('rl:login_key:' . $keyId . ':' . $hour, 1, 7200);
                $keyHit = $k === Limits::LOGIN_KEY_FAILURES_PER_HOUR; // fires once as the line is crossed
            }
            $s = $this->store->increment('rl:login_site:' . $hour, 1, 7200);
            $siteHit = $s === Limits::LOGIN_SITE_FAILURES_PER_HOUR;
        } catch (\Throwable $e) {
            $this->storeFailed('login_site', $e);
        }
        return ['locked_for' => $lockedFor, 'key_threshold' => $keyHit, 'site_threshold' => $siteHit];
    }

    /** Clears the username's failure window after a good login. */
    public function loginSucceeded(string $userId): void
    {
        try {
            $this->store->delete('rl:login_user:' . $userId . ':' . intdiv($this->now(), Limits::LOGIN_USER_WINDOW));
            $this->store->delete('rl:login_lock:' . $userId);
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
                return ['allowed' => false, 'limit' => $limit, 'remaining' => 0, 'reset' => $reset];
            }
            return ['allowed' => true, 'limit' => $limit, 'remaining' => $limit - $count, 'reset' => $reset];
        } catch (\Throwable $e) {
            $this->storeFailed($bucket, $e);
            return ['allowed' => true, 'limit' => $limit, 'remaining' => $limit, 'reset' => $reset];
        }
    }

    private function peekFailClosed(string $bucket, string $id): int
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
        if (self::$lastLogMinute !== $minute) {
            self::$lastLogMinute = $minute;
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
        $cacheKey = 'rl:quota:' . $keyId;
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
            $this->storeFailed('quota', $e);
            return 0;
        }
        try {
            $this->store->set($cacheKey, $used, Limits::QUOTA_CACHE_TTL);
        } catch (\Throwable $e) {
            // cache only
        }
        return $used;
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
