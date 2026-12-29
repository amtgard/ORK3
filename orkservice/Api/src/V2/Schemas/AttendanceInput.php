<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/attendance. Attributes only. A request schema: `additionalProperties: false`, an example, validator
 * keywords only, and no identity field: who entered the row is the actor, never a body value. Exactly one of
 * `occurrence_id`, `park_id` and `kingdom_id` names the scope (the validator has no `oneOf`; the handler enforces it).
 */
#[OA\Schema(
    schema: 'AttendanceInput',
    description: 'A sign-in to record for a player. Name exactly one scope: `occurrence_id` (an event), `park_id` or `kingdom_id`. The player entered is `player_id`; who entered the row is always the caller.',
    required: ['player_id', 'class_id', 'credits'],
    additionalProperties: false,
    example: ['park_id' => 7, 'player_id' => 4471, 'class_id' => 6, 'credits' => 1, 'date' => '2026-11-21'],
    properties: [
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Event occurrence to sign the player in at. A `date` outside the days it runs is refused. Give exactly one of `occurrence_id`, `park_id`, `kingdom_id`.', example: 31),
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Park the sign-in is credited to. Give exactly one of `occurrence_id`, `park_id`, `kingdom_id`.', example: 7),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Kingdom the sign-in is credited to, with no park. Give exactly one of `occurrence_id`, `park_id`, `kingdom_id`.', example: 3),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The player who signed in. A Legend cannot be signed in.', example: 4471),
        new OA\Property(property: 'class_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Class played; one of the active classes in `GET /v2/reference/attendance-classes`.', example: 6),
        new OA\Property(property: 'credits', type: 'number', minimum: 0.01, maximum: 99.99, description: 'Credits earned, up to two decimals; an ordinary park day or event day is 1.', example: 1),
        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'Day of the sign-in; never after today by the server\'s database clock. Required for a park or kingdom; for an occurrence it is optional and must be a day the occurrence runs (default: today while it is running, otherwise its first day).', example: '2026-11-21'),
        new OA\Property(property: 'note', type: 'string', maxLength: 20, description: 'Short note kept on the sign-in (officers see it).', example: 'late arrival'),
        new OA\Property(property: 'persona', type: 'string', maxLength: 200, description: 'Persona to record on the sign-in row; empty by default (the website records none).', example: 'Sir Reeve'),
        new OA\Property(property: 'online', type: 'boolean', description: 'True to record an online sign-in. Defaults to false.', example: false),
    ]
)]
final class AttendanceInput
{
}
