<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Subject;

/**
 * The calendar-item mapper (schema `CalendarItem`), shared by the Phase 2 read (`GET /calendar-items/{calendar_item_id}`)
 * and the W-13 writes, whose 201 and 200 bodies re-read the item and present it exactly as the GET does (P3-14).
 * Moved from `CalendarResource::getItem`; the normalisers are `Values` (J-7).
 */
final class CalendarItemMapping
{
    /**
     * The payload of `CalendarItem::GetCalendarItem` (status already checked) as a `CalendarItem`.
     *
     * @param array<string,mixed> $p
     * @return array<string,mixed>
     */
    public static function item(int $id, array $p): array
    {
        return [
            'calendar_item_id' => $id,
            'kingdom_id' => Values::id($p['KingdomId'] ?? 0),
            'park_id' => Values::id($p['ParkId'] ?? 0),
            'name' => (string) ($p['Name'] ?? ''),
            'description' => Values::text($p['Description'] ?? null),
            'all_day' => (int) ($p['AllDay'] ?? 0) === 1,
            'start' => Values::dateTime($p['EventStart'] ?? null),
            'end' => Values::dateTime($p['EventEnd'] ?? null),
            'color' => (string) ($p['Color'] ?? '#64748b'),
            'is_officer_only' => (int) ($p['IsOfficerOnly'] ?? 0) === 1,
            'is_locals_only' => (int) ($p['IsLocalsOnly'] ?? 0) === 1,
        ];
    }

    /** The subject the item is presented with: its park, else its kingdom (the flag tiers follow it). */
    public static function subject(array $item): Subject
    {
        if ($item['park_id'] !== null) {
            return Subject::park($item['park_id']);
        }
        return $item['kingdom_id'] !== null ? Subject::kingdom($item['kingdom_id']) : Subject::none();
    }
}
