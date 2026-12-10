<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PATCH /v2/calendar-items/{calendar_item_id} (W-13). Attributes only. No `required` list: an absent property is left unchanged. The scope never changes. */
#[OA\Schema(
    schema: 'CalendarItemPatchInput',
    description: 'Changes to a calendar item. Only the properties you send change; the park and kingdom never do.',
    additionalProperties: false,
    example: ['name' => 'Armor Inspection (moved)', 'start' => '2026-12-13T10:00:00', 'end' => '2026-12-13T12:00:00'],
    properties: [
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 120, pattern: '[^ \t\r\n]', description: 'Item name (not only spaces).', example: 'Armor Inspection'),
        new OA\Property(property: 'description', type: ['string', 'null'], maxLength: 20000, description: 'Description; null clears it.', example: 'Bring your kit.'),
        new OA\Property(property: 'all_day', type: 'boolean', description: 'True for an all-day item (only the dates of the start and end count).', example: false),
        new OA\Property(property: 'start', type: 'string', format: 'local-date-time', description: 'Start, wall-clock with no zone.', example: '2026-12-13T10:00:00'),
        new OA\Property(property: 'end', type: 'string', format: 'local-date-time', description: 'End, wall-clock with no zone. The merged end is never before the merged start (422).', example: '2026-12-13T12:00:00'),
        new OA\Property(property: 'is_officer_only', type: 'boolean', description: 'Show the item only to officers of its park or kingdom.', example: false),
        new OA\Property(property: 'is_locals_only', type: 'boolean', description: 'Show the item only to members of its park or kingdom.', example: false),
        new OA\Property(property: 'color', type: 'string', pattern: '^#[0-9a-fA-F]{6}$', description: 'Hex colour `#rrggbb`; stored lower-case.', example: '#336699'),
    ]
)]
final class CalendarItemPatchInput
{
}
