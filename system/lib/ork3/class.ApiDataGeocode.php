<?php

/**
 * Geocoding for API v2 (W-23, P3-46e): the cache and the upstream call behind GET /v2/geocode. No SQL.
 *
 * - Map::Geocode is not used: it reads request keys literally named `$city`, `$state` and `$postal_code`, and returns
 *   the raw upstream answer. lookup() calls Common::Geocode($address, '', '', '') and keeps only the fields the route
 *   publishes.
 * - Answers are cached in memcached (through Ghettocache) by the normalised address: a place for 30 days, an address
 *   the geocoder could not place for a day. An upstream failure (an HTTP error, a quota answer, a refused key) is
 *   never cached, so a retry may succeed. The cache key is a digest, so no address text is a memcached key.
 * - The caller charges the caps BEFORE this class is asked: the per-actor daily allowance on every lookup, then the
 *   site-wide upstream allowance on a cache miss only (`Limiter::consumeUpstream('geocode')`). This class never
 *   counts anything.
 * - The upstream is injectable (use_upstream), so no test calls Google. Without an injected upstream and without a
 *   Maps key in the configuration, upstream_configured() is false and lookup_place() makes no call.
 */
class ApiDataGeocode extends Ork3
{
    /** A placed address is kept 30 days: the longest relative expiry memcached accepts (2592000 seconds). */
    public const PLACE_TTL = 2592000;
    /** An address the geocoder could not place is kept a day. */
    public const NO_PLACE_TTL = 86400;
    /** Longest address accepted, in characters (the route refuses longer ones before this class is asked). */
    public const MAX_ADDRESS = 200;

    private const CALL = 'ApiDataGeocode.lookup';

    /** @var callable|null fn(string $address): mixed, answering what Common::Geocode answers */
    private static $upstream = null;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Replaces the upstream call (tests; P3-46e "the upstream is injectable"). The callable gets the address and answers
     * what Common::Geocode answers: false, a list with a quota message, or its detail array. Null restores Common::Geocode.
     */
    public static function use_upstream(?callable $upstream): void
    {
        self::$upstream = $upstream;
    }

    /**
     * The cache's view of an address: trimmed, every run of white space one space, lower case. Two spellings that differ
     * only in case or spacing share one cache entry. Returns '' for an address with no visible characters.
     */
    public static function normalise_address(string $address): string
    {
        $one = preg_replace('/\s+/u', ' ', trim($address));
        if (!is_string($one)) {
            return '';
        }
        return mb_strtolower(trim($one), 'UTF-8');
    }

    /** False when lookup_place() would make no upstream call: no injected upstream and no Maps key configured. */
    public function upstream_configured(): bool
    {
        if (self::$upstream !== null) {
            return true;
        }
        return defined('GOOGLE_MAPS_ACCESS_API_KEY') && (string) GOOGLE_MAPS_ACCESS_API_KEY !== '';
    }

    /**
     * The cached answer for an address, without any upstream call.
     *
     * @return array{hit: bool, place: array<string,mixed>|null} hit false on a miss; a hit with place null is an
     *         address the geocoder could not place (cached for NO_PLACE_TTL)
     */
    public function cached_place(string $address): array
    {
        $cache = Ork3::$Lib->ghettocache;
        $v = $cache->get(self::CALL, self::key($address), self::PLACE_TTL);
        if (!is_array($v) || !array_key_exists('place', $v)) {
            return ['hit' => false, 'place' => null];
        }
        return ['hit' => true, 'place' => is_array($v['place']) ? $v['place'] : null];
    }

    /**
     * Asks the upstream once and caches the outcome. Call it only after cached_place() missed and the caps were charged.
     *
     * @return array{outcome: string, place: array<string,mixed>|null} outcome `place` (found, cached 30 days), `no_place`
     *         (the geocoder found nothing, cached a day) or `failed` (upstream unavailable or refused; not cached)
     */
    public function lookup_place(string $address): array
    {
        if (!$this->upstream_configured()) {
            return ['outcome' => 'failed', 'place' => null];
        }
        try {
            $raw = self::$upstream !== null ? (self::$upstream)($address) : Common::Geocode($address, '', '', '');
        } catch (\Throwable $e) {
            return ['outcome' => 'failed', 'place' => null];
        }
        $parsed = self::parse($raw);
        if ($parsed['outcome'] === 'failed') {
            return $parsed;
        }
        $cache = Ork3::$Lib->ghettocache;
        $key = self::key($address);
        // Ghettocache takes the lifetime from the get() that preceded the set for the same key.
        $cache->get(self::CALL, $key, $parsed['outcome'] === 'place' ? self::PLACE_TTL : self::NO_PLACE_TTL);
        $cache->cache(self::CALL, $key, ['place' => $parsed['place']]);
        return $parsed;
    }

    /** Ghettocache key: a digest of the normalised address, so no address text is a memcached key. */
    private static function key(string $address): string
    {
        return hash('sha256', self::normalise_address($address));
    }

    /**
     * Reads what Common::Geocode answered: false on an HTTP failure, a list holding a quota message when its own
     * per-address limit is spent, otherwise its detail array, whose `Geocode` is the upstream JSON text. Only the
     * upstream status OK with a first result that has coordinates is a place; ZERO_RESULTS is no place; anything else
     * (OVER_QUERY_LIMIT, REQUEST_DENIED, INVALID_REQUEST, UNKNOWN_ERROR, unreadable text) is a failure.
     *
     * @return array{outcome: string, place: array<string,mixed>|null}
     */
    private static function parse(mixed $raw): array
    {
        $failed = ['outcome' => 'failed', 'place' => null];
        if (!is_array($raw) || !isset($raw['Geocode']) || !is_string($raw['Geocode'])) {
            return $failed;
        }
        $json = json_decode($raw['Geocode'], true);
        if (!is_array($json)) {
            return $failed;
        }
        $status = (string) ($json['status'] ?? '');
        if ($status === 'ZERO_RESULTS') {
            return ['outcome' => 'no_place', 'place' => null];
        }
        $first = $json['results'][0] ?? null;
        $loc = is_array($first) ? ($first['geometry']['location'] ?? null) : null;
        if ($status !== 'OK' || !is_array($loc) || !is_numeric($loc['lat'] ?? null) || !is_numeric($loc['lng'] ?? null)) {
            return $failed;
        }
        $lat = (float) $loc['lat'];
        $lng = (float) $loc['lng'];
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return $failed;
        }
        $text = static function ($v): ?string {
            if (!is_string($v)) {
                return null;
            }
            $v = trim($v);
            return $v === '' ? null : mb_substr($v, 0, 255, 'UTF-8');
        };
        $type = $text($first['geometry']['location_type'] ?? null);
        return ['outcome' => 'place', 'place' => [
            'address' => $text($first['formatted_address'] ?? null),
            'latitude' => $lat,
            'longitude' => $lng,
            'location_type' => $type !== null ? strtolower($type) : null,
            'city' => $text($raw['City'] ?? null),
            'province' => $text($raw['Province'] ?? null),
            'postal_code' => $text($raw['PostalCode'] ?? null),
        ]];
    }
}
