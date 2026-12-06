<?php

declare(strict_types=1);

namespace Ork\Api\RateLimit;

/** Buckets and defaults from overview 6.4. */
final class Limits
{
    public const ANON_PER_MINUTE = 60;
    public const ANON_PER_DAY = 2000;
    public const PUBLISHABLE_PER_MINUTE = 300;
    public const PUBLISHABLE_PER_DAY = 100000;
    public const PUBLISHABLE_IP_PER_MINUTE = 120;
    public const PUBLISHABLE_IP_PER_DAY = 5000;
    public const SECRET_PER_MINUTE = 600;
    public const SECRET_PER_DAY = 250000;

    public const LOGIN_IP_PER_MINUTE = 10;
    public const LOGIN_USER_FAILURES = 5;
    public const LOGIN_USER_WINDOW = 900;
    public const LOGIN_KEY_FAILURES_PER_HOUR = 200;
    /** Site-wide circuit breaker; overview 5.3 gives no number, this is the starting value. */
    public const LOGIN_SITE_FAILURES_PER_HOUR = 2000;
    public const REGISTER_IP_PER_HOUR = 5;
    public const USERNAME_AVAILABILITY_IP_PER_HOUR = 5;
    public const USERNAME_AVAILABILITY_ACTOR_PER_HOUR = 30;
    public const AUTH_FAIL_PER_MINUTE = 30;

    public const REPORT_CONCURRENCY = 4;
    public const EXPLORER_CONCURRENCY = 4;
    /** Site-wide image decodes at once (H-13 F-6): GD's buffers sit outside memory_limit, about 10 bytes a pixel each. */
    public const UPLOAD_CONCURRENCY = 4;
    public const SEMAPHORE_LEASE = 30;
    /** An explorer run is up to three statements of 10 s each plus PHP time; the slot must outlive the worst case. */
    public const EXPLORER_LEASE = 45;

    /** Per-actor daily caps (cost units via Limiter::hitDay); tunable defaults, P2-01d. */
    public const EXPLORER_PER_ACTOR_DAY = 300; // population and awards explorers, query and export share it
    public const DISTANCE_MATRIX_PER_ACTOR_DAY = 50;
    public const WEATHER_ARCHIVE_PER_ACTOR_DAY = 50;
    /** `GET /geocode` lookups per actor per day (W-23, P3-08); the site-wide upstream cap is ORK_API_GEOCODE_DAILY_GLOBAL. */
    public const GEOCODE_PER_ACTOR_DAY = 20;

    public const MINUTE_TTL = 120;
    public const DAY_TTL = 172800;
    public const QUOTA_CACHE_TTL = 60;

    /** Buckets that answer 503 unavailable when the store is unreachable (overview 6.4). */
    public const FAIL_CLOSED = ['login', 'login_user', 'register', 'username_avail', 'username_avail_ip', 'qual_open'];

    /** @return array{minute: int, day: int} tier defaults for a key type */
    public static function forKeyType(string $type): array
    {
        return $type === 'publishable'
            ? ['minute' => self::PUBLISHABLE_PER_MINUTE, 'day' => self::PUBLISHABLE_PER_DAY]
            : ['minute' => self::SECRET_PER_MINUTE, 'day' => self::SECRET_PER_DAY];
    }

    public static function upstreamDailyCap(string $upstream): int
    {
        return match ($upstream) {
            'geocode' => (int) (defined('ORK_API_GEOCODE_DAILY_GLOBAL') ? ORK_API_GEOCODE_DAILY_GLOBAL : 500),
            'weather_archive' => (int) (defined('ORK_API_WEATHER_ARCHIVE_DAILY_GLOBAL') ? ORK_API_WEATHER_ARCHIVE_DAILY_GLOBAL : 1000),
            default => throw new \InvalidArgumentException('unknown upstream ' . $upstream),
        };
    }
}
