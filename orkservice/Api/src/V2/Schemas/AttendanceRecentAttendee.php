<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A player who signed in at a park in the last 90 days, with their latest class there. Attributes only. */
#[OA\Schema(
    schema: 'AttendanceRecentAttendee',
    description: 'A player who signed in at a park in the last 90 days, with their latest class there.',
    required: ['player_id', 'persona', 'last_class_id', 'last_class_name', 'last_sign_in'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The player.', example: 4471, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'Persona of the player.', example: 'Sir Reeve', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'last_class_id', type: ['integer', 'null'], format: 'int64', description: 'Class of the latest sign-in at the park; null when none is recorded.', example: 6, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'last_class_name', type: ['string', 'null'], description: 'Name of that class.', example: 'Barbarian', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'last_sign_in', type: ['string', 'null'], format: 'date', description: 'Date of the latest sign-in at the park.', example: '2026-11-21', x: ['ork-visibility' => 'public']),
    ]
)]
final class AttendanceRecentAttendee
{
}
