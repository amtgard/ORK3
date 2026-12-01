<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\RateLimit\Limits;

/**
 * Shared plumbing of the R-13 report routes (P2-21, P2-35): scope validation, the guarded and cached run, and the
 * row mappers. Reports are shared by every caller, so nothing here reads the viewer: the policy runs first (in the
 * route or `$ctx->authorize`), then `run()` serves the server cache or computes under the report semaphore.
 */
final class ReportSupport
{
    /** Most rows one report response holds; `meta.truncated` says when more existed (documented on every route). */
    public const MAX_ROWS = 2000;

    /**
     * kingdom_id and park_id, each 0 when absent. Naming both is a 422 (the legacy methods silently let the park win).
     *
     * @param array<string,mixed> $q
     * @return array{0:int,1:int}
     */
    public static function scope(array $q): array
    {
        $k = isset($q['kingdom_id']) ? (int) $q['kingdom_id'] : 0;
        $p = isset($q['park_id']) ? (int) $q['park_id'] : 0;
        if ($k > 0 && $p > 0) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Invalid scope', null, [
                ['field' => 'query.park_id', 'code' => 'conflict', 'message' => 'Give kingdom_id or park_id, not both.'],
            ]);
        }

        return [$k, $p];
    }

    /** A 422 on one query field. */
    public static function invalid(string $field, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
            ['field' => 'query.' . $field, 'code' => 'invalid', 'message' => $message],
        ]);
    }

    /**
     * The server-cached, semaphore-guarded run. $fetch returns the mapped rows; they are capped here, before they
     * are cached. Returns ['rows' => list, 'truncated' => bool].
     *
     * @param array<string,mixed> $params every validated request value that shapes the result
     * @param callable():array<int,array<string,mixed>> $fetch
     * @return array{rows:array<int,array<string,mixed>>,truncated:bool}
     */
    public static function run(Context $ctx, array $params, int $ttl, callable $fetch): array
    {
        return $ctx->cached($params, $ttl, static function () use ($ctx, $fetch): array {
            $rows = $ctx->semaphore()->guard('report', Limits::REPORT_CONCURRENCY, $fetch);
            $truncated = count($rows) > self::MAX_ROWS;

            return ['rows' => array_values($truncated ? array_slice($rows, 0, self::MAX_ROWS) : $rows), 'truncated' => $truncated];
        });
    }

    /** Same as run() for a report whose answer is one object. @param callable():array<string,mixed> $fetch @return array<string,mixed> */
    public static function runObject(Context $ctx, array $params, int $ttl, callable $fetch): array
    {
        return $ctx->cached($params, $ttl, static fn (): array => (array) $ctx->semaphore()->guard('report', Limits::REPORT_CONCURRENCY, $fetch));
    }

    /**
     * The rows of a legacy `['Status' => ..., '<Key>' => [...]]` report. The legacy methods answer an invalid-parameter
     * status for an empty result (and for a failed query, which they cannot tell apart), so a missing key is an empty
     * list here, never an error and never the legacy text (P2-21).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function legacyRows(mixed $result, string $key): array
    {
        return is_array($result) && is_array($result[$key] ?? null) ? array_values($result[$key]) : [];
    }

    /** Ids the legacy code stores as 0 or null map to null. */
    public static function id(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    public static function text(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' ? null : $s;
    }

    /** A date (or datetime) as Y-m-d; zero and empty dates are null. */
    public static function date(mixed $v): ?string
    {
        $s = is_string($v) ? substr(trim($v), 0, 10) : '';

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) === 1 && $s !== '0000-00-00' ? $s : null;
    }

    public static function truncationMeta(): array
    {
        return ['truncated' => ['type' => 'boolean', 'description' => 'True when the report held more rows than the 2000-row cap and was cut; narrow it with kingdom_id or park_id.', 'example' => false]];
    }
}
