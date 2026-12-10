<?php

declare(strict_types=1);

namespace Ork\Api\RateLimit;

/**
 * Counter store behind the limiter (memcached in production, ArrayStore in tests).
 * Every method throws \RuntimeException when the backend is unreachable; the
 * Limiter decides between fail-open and fail-closed.
 */
interface Store
{
    /** Adds $by to the counter, creating it with $ttl seconds when missing. Returns the new value. */
    public function increment(string $key, int $by, int $ttl): int;

    /** Subtracts $by (never below zero); a missing key is left alone. */
    public function decrement(string $key, int $by): void;

    /** Stores the value only when the key does not exist. True when it was stored. */
    public function add(string $key, int|string $value, int $ttl): bool;

    public function set(string $key, int|string $value, int $ttl): void;

    /** Null when the key is missing or expired. */
    public function get(string $key): int|string|null;

    public function delete(string $key): void;
}
