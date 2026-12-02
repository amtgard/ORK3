<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/** Value mapping shared by the attendance resources (R-10): nullable ids, text and dates, and the status of the attendance reports. */
final class AttendanceMapping
{
    /**
     * The list of a NESTED-status attendance report: status 0 gives it, status 4 with no rows is an empty list (the
     * parent was confirmed to exist, P2-32), anything else is a generic failure. Domain `Detail` and `Error` are never read.
     *
     * @return list<array<string,mixed>>
     */
    public static function rowsOrEmpty(mixed $raw, string $key): array
    {
        $status = is_array($raw) ? (int) ($raw['Status']['Status'] ?? 1) : 1;
        if ($status === 0) {
            return array_values((array) ($raw[$key] ?? []));
        }
        if ($status === 4 && empty($raw[$key])) {
            return [];
        }
        throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
    }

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

    /** `Y-m-d` (or the date part of a datetime); a zero or missing date is null (P2-31). */
    public static function date(mixed $v): ?string
    {
        if (!is_string($v) || preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m) !== 1 || $m[1] < '1000-01-01') {
            return null;
        }

        return $m[1];
    }

    /**
     * One AttendanceEntry from a `Report::AttendanceForDate` row (R-10.1; moved verbatim out of AttendanceReadResource by
     * W-05.1, P3-14, so the write routes read back the same shape, J-7). `$showEvent` is false for a draft the caller may
     * not see (the event id, name and occurrence are then null).
     *
     * @param array<string,mixed> $x
     * @return array<string,mixed>
     */
    public static function entry(array $x, bool $showEvent): array
    {
        return [
            'attendance_id' => (int) $x['AttendanceId'],
            'player_id' => self::id($x['MundaneId'] ?? null),
            'persona' => self::text($x['Persona'] ?? null),
            'date' => self::date($x['Date'] ?? null),
            'class_id' => self::id($x['ClassId'] ?? null),
            'class_name' => self::text($x['ClassName'] ?? null),
            'flavor' => self::text($x['Flavor'] ?? null),
            'credits' => (float) ($x['Credits'] ?? 0),
            'online' => (int) ($x['Online'] ?? 0) === 1,
            'park_id' => self::id($x['ParkId'] ?? null),
            'park_name' => self::text($x['ParkName'] ?? null),
            'kingdom_id' => self::id($x['KingdomId'] ?? null),
            'kingdom_name' => self::text($x['KingdomName'] ?? null),
            'home_park_id' => self::id($x['FromParkId'] ?? null),
            'home_park_name' => self::text($x['FromParkName'] ?? null),
            'home_kingdom_id' => self::id($x['FromKingdomId'] ?? null),
            'home_kingdom_name' => self::text($x['FromKingdomName'] ?? null),
            'event_id' => $showEvent ? (int) ($x['EventId'] ?? 0) : null,
            'event_name' => $showEvent ? self::text($x['EventName'] ?? null) : null,
            'occurrence_id' => $showEvent ? self::id($x['EventCalendarDetailId'] ?? null) : null,
            'note' => self::text($x['Note'] ?? null),
            'entered_by_id' => self::id($x['EnteredById'] ?? null),
            'entered_by' => self::text($x['EnteredBy'] ?? null),
        ];
    }

    /** A stored UTC `Y-m-d H:i:s` as RFC 3339 UTC; a zero or unparseable value is null (P2-31). */
    public static function utc(mixed $v): ?string
    {
        if (!is_string($v) || preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/', $v, $m) !== 1 || $m[1] < '1000-01-01') {
            return null;
        }

        return $m[1] . 'T' . $m[2] . 'Z';
    }

    /** A 422 `validation_failed` with one field error (`field` is `body.<name>`). */
    public static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [['field' => $field, 'code' => $code, 'message' => $message]]);
    }

    /**
     * The class must be one of the active classes of the reference list (`GET /reference/attendance-classes`), else 422
     * on the field. Attendance::GetClasses is a NESTED-status read.
     */
    public static function requireActiveClass(Context $ctx, int $classId, string $field = 'body.class_id'): void
    {
        $raw = $ctx->domain(\Attendance::class)->GetClasses(['Active' => 1]);
        foreach ((array) ($raw['Classes'] ?? []) as $c) {
            if ((int) $c['ClassId'] === $classId) {
                return;
            }
        }
        throw self::invalid($field, 'invalid', 'Give the id of an active class from /v2/reference/attendance-classes.');
    }

    /** Credits are stored as double(4,2): at most two decimals (the schema bounds 0.01 to 99.99). */
    public static function requireCreditScale(float|int $credits): void
    {
        if (abs($credits * 100 - round($credits * 100)) > 1e-6) {
            throw self::invalid('body.credits', 'invalid', 'Credits take at most two decimal places.');
        }
    }
}
