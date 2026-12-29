<?php

declare(strict_types=1);

/** Stands in for the memcached extension where it is not installed; stores nothing but its counters. */
class MemcachedStub
{
    public function addServer($host, $port): bool
    {
        return true;
    }

    public function get(string $key): mixed
    {
        return false;
    }

    public function set(string $key, mixed $value, int $expiration = 0): bool
    {
        return true;
    }

    public function delete(string $key): bool
    {
        return true;
    }

    public function flush(): bool
    {
        return true;
    }

    /** @var array<string, int|string> counters and add()-created keys (increment/decrement/add only) */
    private array $counters = [];

    /** Memcached semantics: false when the key is missing. */
    public function increment(string $key, int $offset = 1): int|false
    {
        if (!array_key_exists($key, $this->counters)) {
            return false;
        }
        return $this->counters[$key] = (int) $this->counters[$key] + $offset;
    }

    /** Memcached semantics: false when the key is missing; never below zero. */
    public function decrement(string $key, int $offset = 1): int|false
    {
        if (!array_key_exists($key, $this->counters)) {
            return false;
        }
        return $this->counters[$key] = max(0, (int) $this->counters[$key] - $offset);
    }

    /** Memcached semantics: false when the key already exists. */
    public function add(string $key, mixed $value, int $expiration = 0): bool
    {
        if (array_key_exists($key, $this->counters)) {
            $this->resultCode = self::RES_NOTSTORED;
            return false;
        }
        $this->resultCode = 0;
        $this->counters[$key] = $value;
        return true;
    }

    // Mirrors the extension's result code for add() on an existing key.
    public const RES_NOTSTORED = 14;

    private int $resultCode = 0;

    public function getResultCode(): int
    {
        return $this->resultCode;
    }

    /** @return array<string, array<string, int>> */
    public function getStats(): array
    {
        return ['localhost:11211' => ['time' => time()]];
    }
}
