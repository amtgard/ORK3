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

    /**
     * One AttendanceLink from a domain link row (`Attendance::GetAttendanceLinks` keys LinkId, Token, Credits, ExpiresAt, ParkId, ParkName,
     * Online; `ApiDataAttendance::link_row` returns the same keys). Moved out of AttendanceLinksResource by W-05.2 (P3-14). The secret is
     * emitted as `link_token`, only by routes whose policy admits the caller; it is never logged or copied anywhere else.
     *
     * @param array<string,mixed> $l
     * @return array<string,mixed>
     */
    public static function link(array $l): array
    {
        return [
            'attendance_link_id' => (int) $l['LinkId'],
            'link_token' => self::text($l['Token'] ?? null),
            'credits' => (float) ($l['Credits'] ?? 0),
            'expires_at' => self::utc($l['ExpiresAt'] ?? null),
            'park_id' => self::id($l['ParkId'] ?? null),
            'park_name' => self::text($l['ParkName'] ?? null),
            'online' => (int) ($l['Online'] ?? 0) === 1,
        ];
    }

    /**
     * The domain's link info for a token (moved verbatim out of AttendanceLinksResource by W-05.2, P3-14, so the sign-in write shares it).
     * Attendance::GetAttendanceLinkInfo answers FLAT status 4 for an unknown, malformed, expired or revoked link, with text that names
     * which; every one of them is the same generic 404 here, and no domain text is read.
     *
     * @return array<string,mixed>
     */
    public static function linkInfo(Context $ctx, string $token): array
    {
        $raw = $ctx->domain(\Attendance::class)->GetAttendanceLinkInfo(['LinkToken' => $token]);
        $status = is_array($raw) ? (int) ($raw['Status'] ?? 1) : 1;
        if ($status === 4) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Link not found');
        }
        if ($status !== 0 || !is_array($raw['Detail'] ?? null)) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return $raw['Detail'];
    }
}
