<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

/**
 * Output mapping shared by the Events resources (R-05): legacy values to schema values (P2-31). Pure functions.
 */
final class EventMapping
{
    /** A legacy id column: 0, '' and null mean "none". */
    public static function id(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    /** A legacy text column: '' (or only whitespace) means "none". */
    public static function text(mixed $v): ?string
    {
        if ($v === null || !is_scalar($v)) {
            return null;
        }
        $s = (string) $v;
        return trim($s) === '' ? null : $s;
    }

    /**
     * A stored wall-clock DATETIME ('Y-m-d H:i:s') as `local-date-time` ('Y-m-d\TH:i:s'), unconverted (it is local to
     * the event, not an instant). A zero or malformed value is null.
     */
    public static function localDateTime(mixed $v): ?string
    {
        if (!is_string($v) || preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?/', $v, $m) !== 1) {
            return null;
        }
        if ($m[1] === '0000' || $m[2] === '00' || $m[3] === '00') {
            return null;
        }
        return sprintf('%s-%s-%sT%s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6] ?? '00');
    }

    /** An EventSummary (shared schema) from an \ApiDataEvents summary row. */
    public static function summary(array $r): array
    {
        return [
            'event_id' => (int) $r['event_id'],
            'name' => (string) $r['name'],
            'kingdom_id' => self::id($r['kingdom_id'] ?? null),
            'kingdom_name' => self::text($r['kingdom_name'] ?? null),
            'park_id' => self::id($r['park_id'] ?? null),
            'park_name' => self::text($r['park_name'] ?? null),
        ];
    }
}
