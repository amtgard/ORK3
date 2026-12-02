<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

/**
 * The shared rule for field names that carry a credential (CL-IDEM). Names are compared lowercased with `_` and
 * `-` removed.
 *
 * - `matches()` is the broad rule: the audit redaction list plus any name containing one of FRAGMENTS. It is used
 *   where over-matching costs nothing: the R-21 admin JSON redaction (AdminSupport) and the idempotency request
 *   hash, which replaces a matching value with a keyed digest that still tells two values apart.
 * - `isCredential()` is the narrow rule for data that must keep working when it matches: a response body that
 *   would be stored for replay. It skips the broad fragments that hit ordinary names (`pin` in `ping_url`,
 *   `otp` in `footprint`, `hash` in `has_heraldry`-like names, `session` and `authorization` in id fields).
 */
final class SensitiveName
{
    /** Name fragments that mark a credential. AdminSupport's list (R-21), moved here unchanged. */
    public const FRAGMENTS = ['token', 'secret', 'password', 'passwd', 'pwd', 'salt', 'hash', 'editkey', 'authkey', 'apikey', 'session', 'csrf', 'authorization', 'cookie', 'otp', 'pin'];

    /** Exact names from the audit list (`Dangeraudit::REDACTED_KEYS`) that no fragment covers. */
    public const EXACT = ['xorkkey', 'idempotencykey'];

    /** Fragments of the narrow rule: names that hold a secret value, never an id, count or flag about one. */
    public const CREDENTIAL_FRAGMENTS = ['password', 'passwd', 'secret', 'token', 'apikey', 'authkey', 'editkey', 'csrf', 'cookie', 'salt'];

    private function __construct()
    {
    }

    public static function normalise(string $name): string
    {
        return strtolower(str_replace(['_', '-'], '', $name));
    }

    /** The broad rule (see the class comment). */
    public static function matches(string $name): bool
    {
        $needle = self::normalise($name);
        if (in_array($needle, self::EXACT, true)) {
            return true;
        }
        foreach (self::FRAGMENTS as $fragment) {
            if (str_contains($needle, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /** The narrow rule (see the class comment). */
    public static function isCredential(string $name): bool
    {
        $needle = self::normalise($name);
        if (in_array($needle, self::EXACT, true)) {
            return true;
        }
        foreach (self::CREDENTIAL_FRAGMENTS as $fragment) {
            if (str_contains($needle, $fragment)) {
                return true;
            }
        }

        return false;
    }
}
