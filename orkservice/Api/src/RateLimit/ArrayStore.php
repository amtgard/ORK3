<?php

declare(strict_types=1);

namespace Ork\Api\RateLimit;

/** In-process Store for unit tests and ENVIRONMENT=TEST; honours TTLs against an injectable clock. */
final class ArrayStore implements Store
{
    /** @var array<string, array{0: int|string, 1: int}> key => [value, expiresAt] */
    private array $data = [];
    /** @var callable */
    private $clock;

    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function increment(string $key, int $by, int $ttl): int
    {
        $current = $this->live($key);
        if ($current === null) {
            $this->data[$key] = [$by, $this->now() + $ttl];
            return $by;
        }
        $value = (int) $current + $by;
        $this->data[$key][0] = $value;
        return $value;
    }

    public function decrement(string $key, int $by): void
    {
        $current = $this->live($key);
        if ($current !== null) {
            $this->data[$key][0] = max(0, (int) $current - $by);
        }
    }

    public function add(string $key, int|string $value, int $ttl): bool
    {
        if ($this->live($key) !== null) {
            return false;
        }
        $this->data[$key] = [$value, $this->now() + $ttl];
        return true;
    }

    public function set(string $key, int|string $value, int $ttl): void
    {
        $this->data[$key] = [$value, $this->now() + $ttl];
    }

    public function get(string $key): int|string|null
    {
        return $this->live($key);
    }

    public function delete(string $key): void
    {
        unset($this->data[$key]);
    }

    private function live(string $key): int|string|null
    {
        if (!isset($this->data[$key])) {
            return null;
        }
        if ($this->data[$key][1] <= $this->now()) {
            unset($this->data[$key]);
            return null;
        }
        return $this->data[$key][0];
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }
}
