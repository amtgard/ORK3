<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Cursor;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * Shared plumbing of the R-21 admin read routes: key prefix lookups (a key is named by its public prefix, never
 * by its hash) and the redaction of credential-bearing JSON text.
 */
final class AdminSupport
{
    /** Longest JSON text a response carries for one audit field. */
    public const MAX_JSON = 8000;

    /** @var array<int,array{prefix:?string,name:?string}> */
    private static array $keys = [];

    /**
     * The key row a public prefix names, or 404. Only the fields v2 shows: no hash, no secret.
     *
     * @return array{api_key_id:int,key_prefix:string,name:string,key_type:string,environment:string,status:string}
     */
    public static function keyByPrefix(Context $ctx, string $prefix): array
    {
        $row = preg_match('/^[A-Za-z0-9]{12}$/', $prefix) === 1 ? $ctx->domain(\ApiKey::class)->find_by_prefix($prefix) : null;
        if ($row === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Key not found');
        }

        return [
            'api_key_id' => (int) $row['api_key_id'],
            'key_prefix' => (string) $row['key_prefix'],
            'name' => (string) $row['name'],
            'key_type' => (string) $row['key_type'],
            'environment' => (string) $row['environment'],
            'status' => (string) $row['status'],
        ];
    }

    /**
     * Prefix and name of a key id (null for id 0, a key that no longer exists). Memoised for the request.
     *
     * @return array{prefix:?string,name:?string}
     */
    public static function keyLabel(Context $ctx, int $keyId): array
    {
        if ($keyId < 1) {
            return ['prefix' => null, 'name' => null];
        }
        if (!isset(self::$keys[$keyId])) {
            $row = $ctx->domain(\ApiKey::class)->find_by_id($keyId);
            self::$keys[$keyId] = $row === null ? ['prefix' => null, 'name' => null] : ['prefix' => (string) $row['key_prefix'], 'name' => Values::text($row['name'])];
        }

        return self::$keys[$keyId];
    }

    /** Drops the per-request memo (tests run several requests in one process). */
    public static function reset(): void
    {
        self::$keys = [];
    }

    /**
     * JSON text with every credential-bearing key (exact audit list plus any name containing token, secret, password, salt,
     * hash, session, cookie and the like) and every key-shaped string value (ork_sk_/ork_pk_, long hex runs in URLs)
     * replaced by "[redacted]", cut at MAX_JSON characters. Best effort over legacy text. Null for empty, invalid or non-container JSON.
     */
    public static function redactedJson(mixed $json): ?string
    {
        $text = Values::text($json);
        if ($text === null) {
            return null;
        }
        $data = json_decode($text, true);
        if (!is_array($data) || $data === []) {
            return null;
        }
        $out = json_encode(self::scrub($data, 0), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($out === false) {
            return null;
        }

        return mb_strlen($out) > self::MAX_JSON ? mb_substr($out, 0, self::MAX_JSON) : $out;
    }

    /** Key-name fragments that mark a credential (matched on the lowercased name with `_` and `-` removed). */
    private const SENSITIVE = ['token', 'secret', 'password', 'passwd', 'pwd', 'salt', 'hash', 'editkey', 'authkey', 'apikey', 'session', 'csrf', 'authorization', 'cookie', 'otp', 'pin'];

    private static function sensitiveKey(string $key): bool
    {
        $needle = strtolower(str_replace(['_', '-'], '', $key));
        if (in_array($needle, \Dangeraudit::REDACTED_KEYS, true)) {
            return true;
        }
        foreach (self::SENSITIVE as $fragment) {
            if (str_contains($needle, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /** Redacts key and bearer-token shaped text inside a string value (best effort). */
    private static function scrubString(string $v): string
    {
        $v = (string) preg_replace('/ork_[sp]k_[A-Za-z0-9_]+/', '[redacted]', $v);
        if (preg_match('~://|[?&]\w+=~', $v) === 1) {
            $v = (string) preg_replace('/(?<![0-9A-Za-z])[0-9a-fA-F]{32,64}(?![0-9A-Za-z])/', '[redacted]', $v);
        }

        return $v;
    }

    private static function scrub(mixed $v, int $depth): mixed
    {
        if (is_string($v)) {
            return self::scrubString($v);
        }
        if (!is_array($v)) {
            return $v;
        }
        $clean = [];
        foreach ($v as $k => $x) {
            $clean[$k] = self::sensitiveKey((string) $k) ? '[redacted]' : ($depth > 8 ? '[deep]' : self::scrub($x, $depth + 1));
        }

        return $clean;
    }

    /** The id held in a keyset cursor, or 400. @param array<string,mixed> $filters */
    public static function cursorId(string $cursor, string $operationId, array $filters): int
    {
        $pos = Cursor::decode($cursor, $operationId, $filters);
        if (!is_int($pos['id'] ?? null) || array_keys($pos) !== ['id'] || $pos['id'] < 1) {
            throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Malformed cursor.');
        }

        return $pos['id'];
    }

    /** The offset held in a position cursor (a list that is paged by position), or 400. @param array<string,mixed> $filters */
    public static function cursorOffset(string $cursor, string $operationId, array $filters): int
    {
        $pos = Cursor::decode($cursor, $operationId, $filters);
        if (!is_int($pos['offset'] ?? null) || array_keys($pos) !== ['offset'] || $pos['offset'] < 1) {
            throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Malformed cursor.');
        }

        return $pos['offset'];
    }

    /** A UTC `Y-m-d H:i:s` stamp as `Y-m-d\TH:i:s\Z`; null when empty or zero. */
    public static function utc(mixed $v): ?string
    {
        $t = Values::dateTime($v);

        return $t === null ? null : $t . 'Z';
    }
}
