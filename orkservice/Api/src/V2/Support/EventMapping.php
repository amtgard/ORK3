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

    /** An EventOccurrence from a GetEventDetail / GetEventDetails row (CalendarEventDetails[]). */
    public static function occurrence(array $d): array
    {
        $modified = self::text($d['Modified'] ?? null);
        return [
            'occurrence_id' => (int) $d['EventCalendarDetailId'],
            'event_id' => (int) $d['EventId'],
            'start' => self::localDateTime($d['EventStart'] ?? null),
            'end' => self::localDateTime($d['EventEnd'] ?? null),
            'current' => (int) ($d['Current'] ?? 0) === 1,
            'price' => (float) ($d['Price'] ?? 0),
            'description' => self::text($d['Description'] ?? null),
            'url' => self::text($d['Url'] ?? null),
            'url_name' => self::text($d['UrlName'] ?? null),
            'address' => self::text($d['Address'] ?? null),
            'city' => self::text($d['City'] ?? null),
            'province' => self::text($d['Province'] ?? null),
            'postal_code' => self::text($d['PostalCode'] ?? null),
            'country' => self::text($d['Country'] ?? null),
            'location' => self::text($d['Location'] ?? null),
            'map_url' => self::text($d['MapURL'] ?? null),
            'map_url_name' => self::text($d['MapUrlName'] ?? null),
            'at_park_id' => self::id($d['AtParkId'] ?? null),
            'modified' => $modified !== null && !str_starts_with($modified, '0000') ? $modified : null, // the Presenter converts to UTC
        ];
    }

    /** An EventScheduleItem from an EventPlanning ScheduleList row. */
    public static function scheduleItem(array $s): array
    {
        return [
            'schedule_item_id' => (int) $s['EventScheduleId'],
            'title' => (string) ($s['Title'] ?? ''),
            'start' => self::localDateTime($s['StartTime'] ?? null),
            'end' => self::localDateTime($s['EndTime'] ?? null),
            'location' => self::text($s['Location'] ?? null),
            'description' => self::text($s['Description'] ?? null),
            'category' => (string) ($s['Category'] ?? ''),
            'secondary_category' => self::text($s['SecondaryCategory'] ?? null),
            'menu' => self::text($s['Menu'] ?? null),
            'cost' => isset($s['Cost']) && is_numeric($s['Cost']) ? (float) $s['Cost'] : null,
            'dietary' => self::text($s['Dietary'] ?? null),
            'allergens' => self::text($s['Allergens'] ?? null),
            'leads' => array_map(static fn (array $l): array => [
                'player_id' => (int) $l['MundaneId'],
                'persona' => (string) ($l['Persona'] ?? ''),
                'auto' => !empty($l['Auto']),
            ], is_array($s['Leads'] ?? null) ? $s['Leads'] : []),
            'etag' => '"' . (string) ($s['Modified'] ?? '') . '"',
        ];
    }

    /** An EventStaffMember from an EventPlanning StaffList row (flags are `officer` in the schema). */
    public static function staff(array $s): array
    {
        return [
            'staff_id' => (int) $s['EventStaffId'],
            'player_id' => (int) $s['MundaneId'],
            'persona' => self::text($s['Persona'] ?? null),
            'role' => (string) ($s['RoleName'] ?? ''),
            'lead_categories' => array_values(array_map('strval', is_array($s['LeadCategories'] ?? null) ? $s['LeadCategories'] : [])),
            'can_manage' => (int) ($s['CanManage'] ?? 0) === 1,
            'can_attendance' => (int) ($s['CanAttendance'] ?? 0) === 1,
            'can_schedule' => (int) ($s['CanSchedule'] ?? 0) === 1,
            'can_feast' => (int) ($s['CanFeast'] ?? 0) === 1,
        ];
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
