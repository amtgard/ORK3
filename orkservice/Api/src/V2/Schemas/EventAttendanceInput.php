<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/events/{event_id}/occurrences/{occurrence_id}/attendance. Attributes only. A request schema: no date (the
 * sign-in takes the occurrence's own date), no scope (the path names it), no identity field (who entered the row is the caller).
 */
#[OA\Schema(
    schema: 'EventAttendanceInput',
    description: 'A sign-in to record for a player at an occurrence.',
    required: ['player_id', 'class_id'],
    additionalProperties: false,
    example: ['player_id' => 4471, 'class_id' => 6, 'credits' => 1],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The player who signed in. A Legend cannot be signed in.', example: 4471),
        new OA\Property(property: 'class_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Class played; one of the active classes in `GET /v2/reference/attendance-classes`.', example: 6),
        new OA\Property(property: 'credits', type: 'number', minimum: 0.01, maximum: 99.99, description: 'Credits earned, up to two decimals. Defaults to 1.', example: 1),
        new OA\Property(property: 'online', type: 'boolean', description: 'True to record an online sign-in. Defaults to false.', example: false),
    ]
)]
final class EventAttendanceInput
{
}
