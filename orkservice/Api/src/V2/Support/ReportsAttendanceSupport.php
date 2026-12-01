<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\RateLimit\Limits;

/**
 * Shared steps of the attendance report routes (R-12): input checks that return typed values only, the one way a
 * report is computed (report semaphore, then the server result cache) and the one way a domain answer is read.
 * A report method's own `Detail` and `Error` text is never copied into a response: some of them hold SQL and the
 * request (P2-21).
 */
final class ReportsAttendanceSupport
{
    /** Longest date window a report accepts, in days. */
    public const MAX_DAYS = 366;

    /** `attendance_type` values the domain takes. */
    public const TYPES = ['all', 'in_person', 'online'];

    /** The `attendance_type` query value, 'all' when absent. */
    public static function type(array $query): string
    {
        $t = (string) ($query['attendance_type'] ?? 'all');
        return in_array($t, self::TYPES, true) ? $t : 'all';
    }

    /**
     * The validated `from` and `to` of a request as Y-m-d strings. $required: both must be present; otherwise a
     * missing end defaults to today and a missing start to 365 days before the end.
     *
     * @return array{0:string,1:string}
     */
    public static function range(array $query, bool $required): array
    {
        $from = isset($query['from']) ? (string) $query['from'] : null;
        $to = isset($query['to']) ? (string) $query['to'] : null;
        if ($required) {
            foreach (['from' => $from, 'to' => $to] as $name => $v) {
                if ($v === null) {
                    throw self::invalid("query.$name", 'required', "`$name` is required (YYYY-MM-DD).");
                }
            }
        }
        $to ??= gmdate('Y-m-d');
        foreach (['from' => $from, 'to' => $to] as $name => $v) {
            if ($v !== null && (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1 || gmdate('Y-m-d', (int) strtotime($v)) !== $v)) {
                throw self::invalid("query.$name", 'format', "`$name` must be a real date (YYYY-MM-DD).");
            }
        }
        $from ??= gmdate('Y-m-d', strtotime($to . ' -365 days'));
        if ($from > $to) {
            throw self::invalid('query.from', 'range', '`from` must not be after `to`.');
        }
        if ((int) ((strtotime($to) - strtotime($from)) / 86400) >= self::MAX_DAYS) {
            throw self::invalid('query.to', 'range', 'The window from `from` to `to` may span at most ' . self::MAX_DAYS . ' days.');
        }
        return [$from, $to];
    }

    /** Days a [from, to] window covers, both ends included (what the domain's `Periods` counts back from `to`). */
    public static function days(string $from, string $to): int
    {
        return (int) ((strtotime($to) - strtotime($from)) / 86400) + 1;
    }

    /** At most one of the named scope ids may be present. @param array<string,int> $ids name => id (0 when absent) */
    public static function atMostOne(array $ids): void
    {
        $given = array_keys(array_filter($ids, static fn (int $v): bool => $v > 0));
        if (count($given) > 1) {
            throw self::invalid('query.' . $given[1], 'conflict', 'Give only one of ' . self::names($ids) . '.');
        }
    }

    /** @param array<string,int> $ids name => id (0 when absent) */
    public static function exactlyOne(array $ids): void
    {
        if (count(array_filter($ids, static fn (int $v): bool => $v > 0)) !== 1) {
            throw self::invalid('query.' . array_key_first($ids), 'required', 'Give exactly one of ' . self::names($ids) . '.');
        }
    }

    private static function names(array $ids): string
    {
        return implode(', ', array_map(static fn (string $n): string => "`$n`", array_keys($ids)));
    }

    public static function requireKingdom(Context $ctx, int $kingdomId): void
    {
        if ($kingdomId < 1 || $ctx->domain(\ApiFacts::class)->kingdom_scope($kingdomId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found');
        }
    }

    public static function requirePark(Context $ctx, int $parkId): void
    {
        if ($parkId < 1 || $ctx->domain(\ApiFacts::class)->park_scope($parkId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Park not found');
        }
    }

    /** A published event only (P2-28): a draft or unknown event is 404. */
    public static function requireEvent(Context $ctx, int $eventId): void
    {
        $scope = $eventId > 0 ? $ctx->domain(\ApiFacts::class)->event_scope($eventId) : null;
        if ($scope === null || (string) $scope['status'] !== 'published') {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Event not found');
        }
    }

    /**
     * Computes a report once for these validated parameters: the server result cache first (P2-35), and on a miss
     * one of the site's report slots (503 busy when none is free). $compute takes no viewer.
     *
     * @param array<mixed> $params every request value that shapes the result
     * @param callable():array<mixed> $compute
     * @return array<mixed>
     */
    public static function run(Context $ctx, array $params, int $ttl, callable $compute): array
    {
        return $ctx->cached($params, $ttl, static fn (): array => $ctx->semaphore()->guard('report', Limits::REPORT_CONCURRENCY, $compute));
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

    /** A date as `Y-m-d`, null for an empty or zero date. */
    public static function date(mixed $v): ?string
    {
        $s = substr(trim((string) $v), 0, 10);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) === 1 && $s !== '0000-00-00' ? $s : null;
    }

    /** A date-time as `Y-m-d\TH:i:s`, null for an empty or zero value. */
    public static function dateTime(mixed $v): ?string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/', trim((string) $v), $m) !== 1 || $m[1] === '0000-00-00') {
            return null;
        }
        return $m[1] . 'T' . $m[2];
    }

    public static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [['field' => $field, 'code' => $code, 'message' => $message]]);
    }

    /** An id the schema bounds, as int (0 when absent). */
    public static function id(array $query, string $name): int
    {
        return (int) ($query[$name] ?? 0);
    }
}
