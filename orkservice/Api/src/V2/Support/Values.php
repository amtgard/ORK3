<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

/**
 * The one set of input normalisers for v2 resources and mappers (wave 2B review K-1, ruling J-7). Legacy columns hold
 * '' / 0 / '0000-00-00' for "none"; every method here turns that into null and anything usable into its canonical
 * form. Pure functions: no I/O, no Context.
 *
 * Where the copies that existed before disagreed, this class chose as follows:
 *
 *   id()       Positive integer only. Numeric strings count ("12", 12, 12.0); anything non-numeric, zero or negative is
 *              null. The Calendar copy cast with (int), which turned "3abc" into 3; is_numeric rejects it.
 *   text()     TRIMMED, '' / whitespace-only / null / non-scalar / bool is null. Nine copies returned the untrimmed
 *              string while testing the trimmed one; that leaks padding into output (R16-2). Trimmed everywhere.
 *   date()     `Y-m-d`, a real calendar date. A datetime's date part is accepted. Zero dates ('0000-00-00'), malformed
 *              or impossible dates (2026-02-30) and non-strings are null. Taken from RecapResource (checkdate); the
 *              others only tested for a '0000' prefix and returned malformed strings as-is.
 *   dateTime() `Y-m-d\TH:i:s` (local-date-time, no offset), from 'Y-m-d H:i:s' or the 'T' form; the time must be valid.
 *              Zero, malformed and non-string values are null.
 *   utc()      The same instant with `Z` (date-time), for columns the database clock wrote (NOW(), CURRENT_TIMESTAMP): that
 *              clock is UTC, while the Presenter reads a bare time as PHP's zone, the one date() writes in.
 */
final class Values
{
    public static function id(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v > 0 ? $v : null;
        }
        if ((!is_string($v) && !is_float($v)) || !is_numeric($v) || (int) $v < 1) {
            return null;
        }
        return (int) $v;
    }

    public static function text(mixed $v): ?string
    {
        if (!is_string($v) && !is_int($v) && !is_float($v)) {
            return null;
        }
        $s = trim((string) $v);
        return $s === '' ? null : $s;
    }

    public static function date(mixed $v): ?string
    {
        if (!is_string($v) || preg_match('/^\s*(\d{4})-(\d{2})-(\d{2})(?!\d)/', $v, $m) !== 1) {
            return null;
        }
        if ((int) $m[1] < 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        return $m[1] . '-' . $m[2] . '-' . $m[3];
    }

    public static function dateTime(mixed $v): ?string
    {
        if (!is_string($v) || preg_match('/^\s*(\d{4}-\d{2}-\d{2})[ T](\d{2}):(\d{2}):(\d{2})(?!\d)/', $v, $m) !== 1) {
            return null;
        }
        if (self::date($m[1]) === null || (int) $m[2] > 23 || (int) $m[3] > 59 || (int) $m[4] > 59) {
            return null;
        }
        return $m[1] . 'T' . $m[2] . ':' . $m[3] . ':' . $m[4];
    }

    public static function utc(mixed $v): ?string
    {
        $t = self::dateTime($v);
        return $t === null ? null : $t . 'Z';
    }
}
