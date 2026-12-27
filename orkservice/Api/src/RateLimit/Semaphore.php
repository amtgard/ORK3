<?php

declare(strict_types=1);

namespace Ork\Api\RateLimit;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * Site-wide concurrency slots (report queries, explorer runs): one memcached
 * key per slot taken with add() and a lease (30 s by default; a caller whose work can run longer passes its own), so a crashed request frees
 * its slot by itself. A store failure fails open (no slot is held).
 */
final class Semaphore
{
    public function __construct(private readonly Store $store, private readonly ?\Closure $logger = null)
    {
    }

    /** @return string|null token to release, '' when the store is down (fail open), null when no slot is free */
    public function acquire(string $name, int $slots, ?int $lease = null): ?string
    {
        $lease ??= Limits::SEMAPHORE_LEASE;
        $token = 'h' . bin2hex(random_bytes(8)); // never all digits: the store reads those back as an int
        try {
            for ($i = 0; $i < $slots; $i++) {
                if ($this->store->add($this->slotKey($name, $i), $token, $lease)) {
                    return $name . ':' . $i . ':' . $token;
                }
            }
        } catch (\Throwable $e) {
            if ($this->logger !== null) {
                ($this->logger)('semaphore ' . $name . ' store failure: ' . $e->getMessage());
            }
            return '';
        }
        return null;
    }

    public function release(string $token): void
    {
        $parts = explode(':', $token);
        if (count($parts) !== 3) {
            return;
        }
        try {
            $key = $this->slotKey($parts[0], (int) $parts[1]);
            if ($this->store->get($key) === $parts[2]) {
                $this->store->delete($key);
            }
        } catch (\Throwable $e) {
            // The lease expires on its own.
        }
    }

    /** Runs $work holding a slot for at most $lease seconds (default 30); 503 busy when none is free. */
    public function guard(string $name, int $slots, callable $work, ?int $lease = null): mixed
    {
        $token = $this->acquire($name, $slots, $lease);
        if ($token === null) {
            throw new Problem(503, ErrorCodes::BUSY, 'no free slot for ' . $name, 'The server is busy; retry shortly.', [], ['Retry-After' => '5']);
        }
        try {
            return $work();
        } finally {
            if ($token !== '') {
                $this->release($token);
            }
        }
    }

    private function slotKey(string $name, int $i): string
    {
        return 'sem:' . $name . ':' . $i;
    }
}
