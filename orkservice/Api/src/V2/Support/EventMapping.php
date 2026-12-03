<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * Output mapping shared by the Events resources (R-05, W-10): legacy values to schema values (P2-31). The row mappers are
 * pure; event(), occurrenceRow() and occurrenceDetail() read the stored row through the domain and are used by both the
 * GET handlers and the write handlers, so a write answers with exactly the body the matching GET gives (P3-14).
 * None of them decides visibility: the caller has already passed the draft rule or the write policy.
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

    /**
     * A `local-date-time` input ('Y-m-d\TH:i' or 'Y-m-d\TH:i:s', checked by the schema) as the domain's wall-clock
     * 'Y-m-d H:i:s', unconverted.
     */
    public static function domainDateTime(string $v): string
    {
        $v = str_replace('T', ' ', $v);
        return strlen($v) === 16 ? $v . ':00' : $v;
    }

    /**
     * User decision (2026-12-02), widened in fix round 3 (review R-1): events belong to a kingdom or a park. A legacy event owned by
     * a player or a unit has neither, and the API neither extends it nor records attendance credit at it, by ANY route: the one
     * place that rule lives is here. Every route that writes attendance, a sign-in link or an occurrence for an event calls one of
     * these three (by event id, by occurrence id, or by the link's event id): 409 telling the caller to manage it on the website,
     * before anything is written. An unknown id is left to the caller's own 404. Reads, rename, status and delete stay as they are.
     *
     * @throws Problem 409 `conflict`
     */
    public static function requireOrgOwned(Context $ctx, int $eventId): void
    {
        self::refuseLegacy($eventId > 0 ? $ctx->domain(\ApiFacts::class)->event_scope($eventId) : null);
    }

    /** As requireOrgOwned, from an occurrence id (the occurrence's event decides). */
    public static function requireOrgOwnedOccurrence(Context $ctx, int $occurrenceId): void
    {
        self::refuseLegacy($occurrenceId > 0 ? $ctx->domain(\ApiFacts::class)->occurrence_scope($occurrenceId) : null);
    }

    /** @param array<string,mixed>|null $scope an ApiFacts event or occurrence scope; null (unknown) is not refused here */
    private static function refuseLegacy(?array $scope): void
    {
        if ($scope === null || (int) $scope['kingdom_id'] > 0 || (int) $scope['park_id'] > 0) {
            return;
        }
        throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'This event has no kingdom or park owner, so occurrences and attendance cannot be added to it through the API; manage it on the website.');
    }

    /** The stored event types (EventPlanning::CALENDAR_DETAIL_EVENT_TYPES) by their API value. */
    public const EVENT_TYPES = [
        'coronation' => 'Coronation', 'midreign' => 'Midreign', 'endreign' => 'Endreign', 'crown_qualifications' => 'Crown Qualifications',
        'day_event' => 'Day Event', 'park_raid' => 'Park Raid', 'meeting' => 'Meeting', 'althing' => 'Althing',
        'interkingdom_event' => 'Interkingdom Event', 'weaponmaster' => 'Weaponmaster', 'warmaster' => 'Warmaster', 'dragonmaster' => 'Dragonmaster',
        'other' => 'Other',
    ];

    /**
     * A stored event type as its API value: null for none (NULL or ''), the matching key for a listed type, and `other` for a
     * stored legacy value outside the list (the column is free text), so a typed occurrence never reads as untyped (CL-P3B).
     */
    public static function eventType(mixed $v): ?string
    {
        if (!is_string($v) || trim($v) === '') {
            return null;
        }
        $k = array_search($v, self::EVENT_TYPES, true);
        return $k === false ? 'other' : (string) $k;
    }

    /**
     * Adds `EventType` (not returned by GetEventDetail/GetEventDetails) to occurrence rows, one bound read for all of them.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function withEventTypes(Context $ctx, array $rows): array
    {
        $types = $ctx->domain(\ApiDataEvents::class)->occurrence_types(array_map(static fn (array $r): int => (int) $r['EventCalendarDetailId'], $rows));
        foreach ($rows as $i => $r) {
            $rows[$i]['EventType'] = $types[(int) $r['EventCalendarDetailId']] ?? null;
        }
        return $rows;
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
            'event_type' => self::eventType($d['EventType'] ?? null),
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

    /**
     * The Event schema body of one event (moved verbatim from EventsResource::get, P3-14). 404 when the event is gone.
     *
     * @return array<string,mixed>
     */
    public static function event(Context $ctx, int $eventId): array
    {
        // GetEvent: ['Status' => Success(), 'Name', 'HeraldryUrl' => ['Url' => ...], ...]; NESTED status.
        $e = DomainResult::nested($ctx->domain(\Event::class)->GetEvent(['EventId' => $eventId]))->orThrow()->payload();
        $row = $ctx->domain(\ApiDataEvents::class)->event_rows([$eventId])[$eventId] ?? null;
        if (!is_array($row)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Event not found');
        }
        $heraldry = (int) ($e['HasHeraldry'] ?? 0) === 1 ? self::text($e['HeraldryUrl']['Url'] ?? null) : null;

        return [
            'event_id' => $eventId,
            'name' => (string) $row['name'],
            'kingdom_id' => self::id($row['kingdom_id'] ?? null),
            'kingdom_name' => self::text($row['kingdom_name'] ?? null),
            'park_id' => self::id($row['park_id'] ?? null),
            'park_name' => self::text($row['park_name'] ?? null),
            'unit_id' => self::id($row['unit_id'] ?? null),
            'unit_name' => self::text($row['unit_name'] ?? null),
            'heraldry_url' => $heraldry,
            'creator_player_id' => self::id($row['mundane_id'] ?? null),
        ];
    }

    /** One occurrence through GetEventDetail (NESTED status), moved verbatim from EventOccurrencesResource (P3-14). */
    public static function occurrenceRow(Context $ctx, int $occurrenceId): array
    {
        $r = DomainResult::nested($ctx->domain(\Event::class)->GetEventDetail(['EventCalendarDetailId' => $occurrenceId]));
        $row = $r->isOk() ? ($r->payload()['CalendarEventDetails'][0] ?? null) : null;
        if (!is_array($row)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Occurrence not found');
        }
        return self::occurrence(self::withEventTypes($ctx, [$row])[0]);
    }

    /**
     * The EventOccurrenceDetail body of one occurrence under its event (moved verbatim from
     * EventOccurrencesResource::getForEvent, P3-14): the event, the venue, fees, links, staff and schedule.
     *
     * @return array<string,mixed>
     */
    public static function occurrenceDetail(Context $ctx, int $eventId, int $occurrenceId): array
    {
        $page = EventPageData::get($ctx, $eventId, $occurrenceId);
        $event = $ctx->domain(\ApiDataEvents::class)->event_rows([$eventId])[$eventId] ?? null;
        if (!is_array($event)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Occurrence not found');
        }
        $atPark = is_array($page['AtPark'] ?? null) ? $page['AtPark'] : [];

        return [
            'event' => self::summary($event),
            'occurrence' => self::occurrenceRow($ctx, $occurrenceId),
            'occurrence_count' => (int) ($page['CalendarDetailCount'] ?? 1),
            'venue_name' => self::text($atPark['Name'] ?? null),
            'venue_address' => self::text($atPark['Address'] ?? null),
            'venue_city' => self::text($atPark['City'] ?? null),
            'venue_province' => self::text($atPark['Province'] ?? null),
            'venue_postal_code' => self::text($atPark['PostalCode'] ?? null),
            'venue_location' => self::text($atPark['Location'] ?? null),
            'fees' => array_map(static fn (array $f): array => [
                'admission_type' => (string) ($f['AdmissionType'] ?? ''),
                'cost' => (float) ($f['Cost'] ?? 0),
            ], (array) ($page['EventFees'] ?? [])),
            'links' => array_map(static fn (array $l): array => [
                'title' => (string) ($l['Title'] ?? ''),
                'url' => (string) ($l['Url'] ?? ''),
                'icon' => self::text($l['Icon'] ?? null),
            ], (array) ($page['ExternalLinks'] ?? [])),
            'staff' => array_map(self::staff(...), (array) ($page['StaffList'] ?? [])),
            'schedule' => array_map(self::scheduleItem(...), (array) ($page['ScheduleList'] ?? [])),
        ];
    }
}
