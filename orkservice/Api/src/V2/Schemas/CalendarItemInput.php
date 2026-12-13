<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/calendar-items (W-13, P3-35). Attributes only. A request schema: `additionalProperties: false`, an
 * example, validator keywords only. Exactly one of `park_id` and `kingdom_id` names the scope (the validator has no
 * `oneOf`; the handler enforces it). Who created the item is the actor, never a body value.
 */
#[OA\Schema(
    schema: 'CalendarItemInput',
    description: 'A new calendar item on a park or kingdom calendar. Name exactly one of `park_id` and `kingdom_id`.',
    required: ['name', 'start'],
    additionalProperties: false,
    example: ['park_id' => 7, 'name' => 'Armor Inspection', 'start' => '2026-12-12T10:00:00', 'end' => '2026-12-12T12:00:00', 'color' => '#336699'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Park the item belongs to; its kingdom is filled in from the park. Give exactly one of `park_id` and `kingdom_id`.', example: 7),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Kingdom the item belongs to, with no park. Give exactly one of `park_id` and `kingdom_id`.', example: 3),
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 120, pattern: '[^ \t\r\n]', description: 'Item name (not only spaces).', example: 'Armor Inspection'),
        new OA\Property(property: 'description', type: 'string', maxLength: 20000, description: 'Description; empty by default.', example: 'Bring your kit.'),
        new OA\Property(property: 'all_day', type: 'boolean', default: false, description: 'True for an all-day item: only the dates of `start` and `end` count, and the item runs from the first day\'s midnight to the last day\'s end.', example: false),
        new OA\Property(property: 'start', type: 'string', format: 'local-date-time', description: 'Start, wall-clock with no zone: `2026-12-12T10:00:00` (seconds optional).', example: '2026-12-12T10:00:00'),
        new OA\Property(property: 'end', type: 'string', format: 'local-date-time', description: 'End, wall-clock with no zone; defaults to `start`. Never before `start` (422).', example: '2026-12-12T12:00:00'),
        new OA\Property(property: 'is_officer_only', type: 'boolean', default: false, description: 'Show the item only to officers of its park or kingdom.', example: false),
        new OA\Property(property: 'is_locals_only', type: 'boolean', default: false, description: 'Show the item only to members of its park or kingdom.', example: false),
        new OA\Property(property: 'color', type: 'string', pattern: '^#[0-9a-fA-F]{6}$', description: 'Hex colour `#rrggbb`; stored lower-case. Default `#64748b`.', example: '#336699'),
    ]
)]
final class CalendarItemInput
{
}
