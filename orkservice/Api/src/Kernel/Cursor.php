<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

final class Cursor
{
    private const MAC_BYTES = 16;

    /** Test seam: when non-null, replaces the ORK_API_CURSOR_SECRET constant. */
    private static ?string $secretOverride = null;
    private static bool $logged = false;

    /** base64url(json) + HMAC over position, operation id and a hash of the normalised filters and sort. */
    public static function encode(array $position, string $operationId, array $filters): string
    {
        $secret = self::secret();
        $json = json_encode(
            ['p' => $position, 'o' => $operationId, 'f' => self::filterHash($filters)],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        $mac = substr(hash_hmac('sha256', $json, $secret, true), 0, self::MAC_BYTES);

        return self::b64($json . $mac);
    }

    /** Throws Problem 400 invalid_cursor on tamper or mismatch. */
    public static function decode(string $cursor, string $operationId, array $filters): array
    {
        $secret = self::secret();
        $raw = self::unb64($cursor);
        if ($raw === null || strlen($raw) <= self::MAC_BYTES) {
            throw self::invalid('Malformed cursor.');
        }
        $json = substr($raw, 0, -self::MAC_BYTES);
        $mac = substr($raw, -self::MAC_BYTES);
        $expected = substr(hash_hmac('sha256', $json, $secret, true), 0, self::MAC_BYTES);
        if (!hash_equals($expected, $mac)) {
            throw self::invalid('Cursor signature mismatch.');
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['o'], $data['f']) || !is_array($data['p'] ?? null)) {
            throw self::invalid('Malformed cursor.');
        }
        if (!hash_equals((string) $data['o'], $operationId) || !hash_equals((string) $data['f'], self::filterHash($filters))) {
            throw self::invalid('Cursor does not match this request.');
        }

        return $data['p'];
    }

    private static function invalid(string $detail): Problem
    {
        return new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', $detail);
    }

    private static function secret(): string
    {
        $secret = self::$secretOverride ?? (defined('ORK_API_CURSOR_SECRET') ? (string) ORK_API_CURSOR_SECRET : '');
        $lenient = Env::isDevOrTest();
        $isDev = defined('ORK_API_DEV_CURSOR_SECRET') && hash_equals((string) ORK_API_DEV_CURSOR_SECRET, $secret);
        if (!$lenient && ($secret === '' || strlen($secret) < 32 || $isDev)) {
            if (!self::$logged) {
                self::$logged = true;
                error_log('ORK API: ORK_API_CURSOR_SECRET is empty, shorter than 32 bytes or the development default; cursors are refused.');
            }
            throw self::invalid('Cursors are unavailable.');
        }
        if ($secret === '') {
            throw self::invalid('Cursors are unavailable.');
        }

        return $secret;
    }

    private static function filterHash(array $filters): string
    {
        return hash('sha256', json_encode(self::normalise($filters), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private static function normalise(mixed $v): mixed
    {
        if (is_array($v)) {
            $out = array_map([self::class, 'normalise'], $v);
            if (!array_is_list($v)) {
                ksort($out, SORT_STRING);
            }

            return $out;
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }

        return $v === null ? null : (string) $v;
    }

    private static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function unb64(string $s): ?string
    {
        if ($s === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $s)) {
            return null;
        }
        $d = base64_decode(strtr($s, '-_', '+/'), true);

        if ($d === false) {
            return null;
        }
        // Reject non-canonical encodings: base64_decode ignores unused trailing bits, so a cursor's last
        // character could be swapped for a twin that decodes to the same bytes.
        return self::b64($d) === $s ? $d : null;
    }
}
