<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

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
}
