<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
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

    /** `attendance_type` values the domain takes. */
    public const TYPES = ['all', 'in_person', 'online'];

    /** Longest date window a report accepts, in inclusive days (`from` and `to` both count). */
    public const MAX_DAYS = 366;

    /** A 422 on one query field (`$field` is the bare name; `query.` is prefixed here). The one `invalid()` of every report route. */
    public static function invalid(string $field, string $message, string $code = 'invalid'): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
            ['field' => 'query.' . $field, 'code' => $code, 'message' => $message],
        ]);
    }

    /** The `attendance_type` query value, 'all' when absent. @param array<string,mixed> $query */
    public static function type(array $query): string
    {
        $t = (string) ($query['attendance_type'] ?? 'all');

        return in_array($t, self::TYPES, true) ? $t : 'all';
    }

    /** An id the schema bounds, as int (0 when absent). @param array<string,mixed> $query */
    public static function queryId(array $query, string $name): int
    {
        return (int) ($query[$name] ?? 0);
    }

    /**
     * The validated `from` and `to` as Y-m-d strings. $required: both must be present; otherwise a missing end
     * defaults to today and a missing start to 365 days before the end. The window may cover at most MAX_DAYS
     * inclusive days (422 `range` on `query.to`), the one window rule of every report.
     *
     * @param array<string,mixed> $query
     * @return array{0:string,1:string}
     */
    public static function range(array $query, bool $required): array
    {
        $from = isset($query['from']) ? (string) $query['from'] : null;
        $to = isset($query['to']) ? (string) $query['to'] : null;
        if ($required) {
            foreach (['from' => $from, 'to' => $to] as $name => $v) {
                if ($v === null) {
                    throw self::invalid($name, "`$name` is required (YYYY-MM-DD).", 'required');
                }
            }
        }
        $to ??= gmdate('Y-m-d');
        foreach (['from' => $from, 'to' => $to] as $name => $v) {
            if ($v !== null && (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1 || gmdate('Y-m-d', (int) strtotime($v)) !== $v)) {
                throw self::invalid($name, "`$name` must be a real date (YYYY-MM-DD).", 'format');
            }
        }
        $from ??= gmdate('Y-m-d', strtotime($to . ' -365 days'));
        if ($from > $to) {
            throw self::invalid('from', '`from` must not be after `to`.', 'range');
        }
        if (self::days($from, $to) > self::MAX_DAYS) {
            throw self::invalid('to', 'The window from `from` to `to` may cover at most ' . self::MAX_DAYS . ' days.', 'range');
        }

        return [$from, $to];
    }

    /** Days a [from, to] window covers, both ends included (what the domain's `Periods` counts back from `to`). */
    public static function days(string $from, string $to): int
    {
        return (int) ((strtotime($to) - strtotime($from)) / 86400) + 1;
    }

    /** At most one of the named scope ids may be present (422 `conflict` on the second). @param array<string,int> $ids name => id (0 when absent) */
    public static function atMostOne(array $ids): void
    {
        $given = array_keys(array_filter($ids, static fn (int $v): bool => $v > 0));
        if (count($given) > 1) {
            throw self::invalid($given[1], 'Give only one of ' . self::names($ids) . '.', 'conflict');
        }
    }

    /** Exactly one of the named scope ids must be present (422 `one_of` on the first named). @param array<string,int> $ids name => id (0 when absent) */
    public static function exactlyOne(array $ids): void
    {
        if (count(array_filter($ids, static fn (int $v): bool => $v > 0)) !== 1) {
            throw self::invalid((string) array_key_first($ids), 'Give exactly one of ' . self::names($ids) . '.', 'one_of');
        }
    }

    /** @param array<string,int> $ids */
    private static function names(array $ids): string
    {
        return implode(', ', array_map(static fn (string $n): string => "`$n`", array_keys($ids)));
    }

    /**
     * The payload of a report method that answers `['Status' => ['Status' => 0, ...], ...]`. Any other status is an
     * internal error with a generic detail: the method's text can hold SQL or the request, and is never shown.
     *
     * @return array<string,mixed>
     */
    public static function payload(mixed $domainAnswer): array
    {
        $r = DomainResult::nested($domainAnswer);
        if (!$r->isOk()) {
            error_log('ORK API report: a domain method answered a non-success status');
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return (array) $r->payload();
    }

    /** A date-time as `Y-m-d\TH:i:s`, null for an empty or zero value. */
    public static function dateTime(mixed $v): ?string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/', trim((string) $v), $m) !== 1 || $m[1] === '0000-00-00') {
            return null;
        }

        return $m[1] . 'T' . $m[2];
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
        try {
            return $ctx->cached($params, $ttl, static function () use ($ctx, $fetch): array {
                $rows = $ctx->semaphore()->guard('report', Limits::REPORT_CONCURRENCY, $fetch);
                $truncated = count($rows) > self::MAX_ROWS;

                return ['rows' => array_values($truncated ? array_slice($rows, 0, self::MAX_ROWS) : $rows), 'truncated' => $truncated];
            });
        } catch (NotCacheable) {
            return ['rows' => [], 'truncated' => false];
        }
    }

    /** Same as run() for a report whose answer is one object, or a list the route caps itself (no 2000-row cut). @param callable():array<string,mixed> $fetch @return array<string,mixed> */
    public static function runObject(Context $ctx, array $params, int $ttl, callable $fetch): array
    {
        try {
            return $ctx->cached($params, $ttl, static fn (): array => (array) $ctx->semaphore()->guard('report', Limits::REPORT_CONCURRENCY, $fetch));
        } catch (NotCacheable $e) {
            return $e->value;
        }
    }

    /**
     * The rows of a legacy `['Status' => ..., '<Key>' => [...]]` report. The legacy methods answer an invalid-parameter
     * status for an empty result (and for a failed query, which they cannot tell apart), so a missing key is an empty
     * list here, never an error and never the legacy text (P2-21). That empty answer is ambiguous, so it is returned
     * but never cached: this throws NotCacheable, which run() turns into an empty, uncached page.
     *
     * @throws NotCacheable when the key is missing
     *
     * @return array<int,array<string,mixed>>
     */
    public static function legacyRows(mixed $result, string $key): array
    {
        if (is_array($result) && is_array($result[$key] ?? null) && $result[$key] !== []) {
            return array_values($result[$key]);
        }

        throw new NotCacheable([]);
    }

    /** Answer with $value but do not store it (an ambiguous legacy empty). @param array<mixed> $value @throws NotCacheable */
    public static function uncached(array $value): never
    {
        throw new NotCacheable($value);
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
