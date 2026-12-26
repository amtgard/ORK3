<?php

declare(strict_types=1);

/**
 * Stand-in for the memcached extension, for hosts that do not have it.
 * startup.php constructs Ghettocache unconditionally, so CLI scripts and tests
 * need the class to exist. It stores nothing. Load it before startup.php, and
 * only when the real class is absent.
 */
class Memcached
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

    public function flush(int $delay = 0): bool
    {
        return true;
    }

    // Mirrors the extension's result code for add() on an existing key.
    public const RES_NOTSTORED = 14;

    /** Nothing is ever stored here, so a key never exists already. */
    public function add(string $key, mixed $value, int $expiration = 0): bool
    {
        return true;
    }

    /** No counters: false, as the extension answers for a missing key. */
    public function increment(string $key, int $offset = 1): int|false
    {
        return false;
    }

    public function getResultCode(): int
    {
        return 0;
    }

    /** @return array<string, array<string, int>> */
    public function getStats(): array
    {
        return ['localhost:11211' => ['time' => time()]];
    }
}
