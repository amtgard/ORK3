<?php

declare(strict_types=1);

namespace Ork\Api\Auth;

/**
 * The one origin-matching function (R-10). KeyAuth decides refusals with it and Cors
 * decides Access-Control-Allow-Origin with it, so the two can never disagree.
 * No I/O; usable with only autoload.php loaded.
 */
final class OriginMatcher
{
    /**
     * The decoded allowed_origins list of a key record (array, or a JSON string as stored).
     *
     * @return list<string>
     */
    public static function allowList(?array $key): array
    {
        $allowed = $key['allowed_origins'] ?? [];
        if (is_string($allowed)) {
            $decoded = json_decode($allowed, true);
            $allowed = is_array($decoded) ? $decoded : [];
        }
        $out = [];
        foreach ($allowed as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                $out[] = $candidate;
            }
        }
        return $out;
    }

    /**
     * Why a call with this Origin header may not use the key, as the audit event it is recorded under: a secret key in a
     * browser, or an origin the key's list leaves out. Null when it may (no Origin header means no browser).
     */
    public static function refusal(array $key, string $origin): ?string
    {
        if ($origin === '') {
            return null;
        }
        if (($key['key_type'] ?? '') !== 'publishable') {
            return 'key.secret_in_browser';
        }
        $allowed = self::allowList($key);
        return $allowed === [] || self::matches($origin, $allowed) ? null : 'origin.denied';
    }

    /** Case-insensitive match against the list, ignoring a trailing slash on a stored entry. */
    public static function matches(string $origin, array $allowed): bool
    {
        if ($origin === '') {
            return false;
        }
        foreach ($allowed as $candidate) {
            if (is_string($candidate) && strcasecmp(rtrim($candidate, '/'), $origin) === 0) {
                return true;
            }
        }
        return false;
    }
}
