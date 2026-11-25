<?php

declare(strict_types=1);

namespace Ork\Api\RateLimit;

/**
 * Store over the shared Memcached instance (Ork3::$Lib->ghettocache->memcache).
 * increment() uses memcached's atomic increment; a missing key is created with add().
 */
final class MemcachedStore implements Store
{
    public function __construct(private readonly \Memcached $memcached)
    {
    }

    public function increment(string $key, int $by, int $ttl): int
    {
        $value = $this->memcached->increment($key, $by);
        if ($value !== false) {
            return (int) $value;
        }
        if ($this->memcached->add($key, $by, $ttl)) {
            return $by;
        }
        // Lost the creation race (or the server is down): one more increment decides.
        $value = $this->memcached->increment($key, $by);
        if ($value === false) {
            throw new \RuntimeException('rate limit store unavailable');
        }
        return (int) $value;
    }

    public function decrement(string $key, int $by): void
    {
        $this->memcached->decrement($key, $by);
    }

    public function add(string $key, int|string $value, int $ttl): bool
    {
        if ($this->memcached->add($key, $value, $ttl)) {
            return true;
        }
        // add() is false for both "exists" and "server down"; a get tells them apart.
        if ($this->memcached->get($key) === false && $this->memcached->getResultCode() !== \Memcached::RES_NOTFOUND) {
            throw new \RuntimeException('rate limit store unavailable');
        }
        return false;
    }

    public function set(string $key, int|string $value, int $ttl): void
    {
        if (!$this->memcached->set($key, $value, $ttl)) {
            throw new \RuntimeException('rate limit store unavailable');
        }
    }

    public function get(string $key): int|string|null
    {
        $value = $this->memcached->get($key);
        if ($value === false) {
            if ($this->memcached->getResultCode() === \Memcached::RES_NOTFOUND) {
                return null;
            }
            throw new \RuntimeException('rate limit store unavailable');
        }
        return is_numeric($value) && (string) (int) $value === (string) $value ? (int) $value : (string) $value;
    }

    public function delete(string $key): void
    {
        $this->memcached->delete($key);
    }
}
