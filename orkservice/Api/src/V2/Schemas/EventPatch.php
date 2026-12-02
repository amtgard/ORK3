<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/events/{event_id}. Attributes only. PATCH merge semantics (standard 2.6): an absent property is left
 * unchanged. The event's name is the only thing that changes here (P3-32b): the owner is fixed at creation, the status has
 * `PUT /events/{event_id}/status`, and the heraldry and banner are uploads.
 */
#[OA\Schema(
    schema: 'EventPatch',
    description: 'Changes to an event; absent properties are left unchanged.',
    additionalProperties: false,
    example: ['name' => 'Midwinter Melee XII'],
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Event name, 1 to 100 non-blank characters.', minLength: 1, maxLength: 100, pattern: '[^ \t\r\n]', example: 'Midwinter Melee XII'),
    ]
)]
final class EventPatch
{
}
