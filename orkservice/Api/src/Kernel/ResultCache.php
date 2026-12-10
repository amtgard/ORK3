<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

use Ork\Api\RateLimit\Store;

/**
 * Server-side cache for report and admin results that do NOT depend on the viewer (P2-01b, P2-34): the domain
 * call takes no viewer input and the Presenter applies the tiers to the cached payload afterwards. Never cache
 * a value that differs by caller. JSON in the rate-limit Store (memcached in production, ArrayStore in tests).
 *
 * Fails open: a store failure, a corrupt value or an oversized payload is a miss (get) or a no-op (set), so a
 * cache outage costs speed and never correctness.
 */
final class ResultCache
{
    /** Memcached's item limit is 1 MB; anything over this is not stored. */
    public const MAX_BYTES = 900 * 1024;

    public function __construct(private readonly Store $store, private readonly ?\Closure $logger = null)
    {
    }

    /** @param array<mixed> $normalisedParams the request parameters that shape the result (order does not matter) */
    public function get(string $opId, array $normalisedParams): ?array
    {
        try {
            $raw = $this->store->get($this->key($opId, $normalisedParams));
            if (!is_string($raw)) {
                return null;
            }
            $data = json_decode($raw, true);
            return is_array($data) ? $data : null;
        } catch (\Throwable $e) {
            $this->log('get ' . $opId . ': ' . $e->getMessage());
            return null;
        }
    }

    /** @param array<mixed> $normalisedParams @param array<mixed> $data */
    public function set(string $opId, array $normalisedParams, array $data, int $ttl): void
    {
        if ($ttl <= 0) {
            return;
        }
        try {
            $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (strlen($json) > self::MAX_BYTES) {
                return;
            }
            $this->store->set($this->key($opId, $normalisedParams), $json, $ttl);
        } catch (\Throwable $e) {
            $this->log('set ' . $opId . ': ' . $e->getMessage());
        }
    }

    /** @param array<mixed> $params @throws \JsonException on a value that cannot be encoded (never a shared key) */
    private function key(string $opId, array $params): string
    {
        $sort = static function (array $a) use (&$sort): array {
            foreach ($a as $k => $v) {
                if (is_array($v)) {
                    $a[$k] = $sort($v);
                }
            }
            if (!array_is_list($a)) {
                ksort($a);
            }
            return $a;
        };
        return 'rc:' . $opId . ':' . sha1(json_encode($sort($params), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function log(string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)('result cache ' . $message);
        }
    }
}
