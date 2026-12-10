<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/attendance-links. Attributes only. Two forms, told apart by their properties (the validator has no `oneOf`;
 * the handler enforces it): `scope_type` with `scope_id` for a park or kingdom, or `event_id` with `occurrence_id` for an event.
 */
#[OA\Schema(
    schema: 'AttendanceLinkInput',
    description: 'A new sign-in link. Give either `scope_type` with `scope_id` (a park or kingdom link, valid for `hours`) or `event_id` with `occurrence_id` (an event link, valid until a day after the occurrence ends).',
    required: ['credits'],
    additionalProperties: false,
    example: ['scope_type' => 'park', 'scope_id' => 7, 'credits' => 1, 'hours' => 3],
    properties: [
        new OA\Property(property: 'scope_type', type: 'string', enum: ['park', 'kingdom'], description: 'Whether `scope_id` is a park or a kingdom. Give it together with `scope_id`.', example: 'park'),
        new OA\Property(property: 'scope_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Id of that park or kingdom.', example: 7),
        new OA\Property(property: 'event_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Event of an event link. Give it together with `occurrence_id`.', example: 12),
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The occurrence of that event the link signs players in at; it must belong to the event.', example: 31),
        new OA\Property(property: 'credits', type: 'number', minimum: 0.01, maximum: 10, description: 'Credits a sign-in through the link earns, up to two decimals. More than 10 is refused, not capped.', example: 1),
        new OA\Property(property: 'hours', type: 'integer', minimum: 1, maximum: 120, description: 'How long a park or kingdom link stays valid; 3 when left out. Not allowed on an event link, which expires a day after the occurrence ends.', example: 3),
        new OA\Property(property: 'online', type: 'boolean', description: 'True to make the link record online sign-ins. Defaults to false.', example: false),
    ]
)]
final class AttendanceLinkInput
{
}
