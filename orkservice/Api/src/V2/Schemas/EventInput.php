<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/events. Attributes only. A request schema: `additionalProperties: false`, an example and validator
 * keywords only. At most one of `kingdom_id`, `park_id` and `unit_id` names the owner; none makes a personal event owned
 * by the caller, and there is no owner field (P3-32a).
 */
#[OA\Schema(
    schema: 'EventInput',
    description: 'A new event. Give at most one owner scope; give none for a personal event owned by the caller.',
    required: ['name'],
    additionalProperties: false,
    example: ['name' => 'Midwinter Melee', 'park_id' => 7, 'status' => 'draft'],
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Event name, 1 to 100 non-blank characters.', minLength: 1, maxLength: 100, pattern: '[^ \t\r\n]'),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Host the event at this kingdom. Needs create authority over the kingdom. Not with `park_id` or `unit_id`.', minimum: 1, maximum: 4294967295, example: 3),
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Host the event at this park (its kingdom is derived). Needs create authority over the park. Not with `kingdom_id` or `unit_id`.', minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'unit_id', type: 'integer', format: 'int64', description: 'Host the event at this unit (company or household). Needs create authority over the unit. Not with `kingdom_id` or `park_id`.', minimum: 1, maximum: 4294967295, example: 21),
        new OA\Property(property: 'status', type: 'string', description: 'Whether the event starts as a draft (visible only to people who manage it) or published. Default `published`.', enum: ['draft', 'published'], default: 'published'),
        new OA\Property(property: 'copy_from', ref: '#/components/schemas/EventCopyFrom', description: 'Start from an earlier event of the same kingdom or park: its latest occurrence is copied to the new dates. Not for unit or personal events.'),
    ]
)]
final class EventInput
{
}
