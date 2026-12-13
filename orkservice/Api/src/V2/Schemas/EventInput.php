<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/events. Attributes only. A request schema: `additionalProperties: false`, an example and validator
 * keywords only. Exactly one of `kingdom_id` and `park_id` names the owner (P3-32a; user decision 2026-12-02: events are
 * for officers, so there are no personal or unit events).
 */
#[OA\Schema(
    schema: 'EventInput',
    description: 'A new event. Give exactly one owner scope: a kingdom or a park.',
    required: ['name'],
    additionalProperties: false,
    example: ['name' => 'Midwinter Melee', 'park_id' => 7, 'status' => 'draft'],
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Event name, 1 to 100 non-blank characters.', minLength: 1, maxLength: 100, pattern: '[^ \t\r\n]'),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Host the event at this kingdom. Needs create authority over the kingdom. Not with `park_id`.', minimum: 1, maximum: 4294967295, example: 3),
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Host the event at this park (its kingdom is derived). Needs create authority over the park. Not with `kingdom_id`.', minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'status', type: 'string', description: 'Whether the event starts as a draft (visible only to people who manage it) or published. Default `published`.', enum: ['draft', 'published'], default: 'published'),
        new OA\Property(property: 'copy_from', ref: '#/components/schemas/EventCopyFrom', description: 'Start from an earlier event of the same kingdom (a kingdom-level event) or park: its latest occurrence is copied to the new dates. '),
    ]
)]
final class EventInput
{
}
