<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One sign-in on a park day or at an event occurrence. Public: who, when, class and credits (the website attendance report). Officer over the player's home park or kingdom, or admin: the note and who entered it. Attributes only. */
#[OA\Schema(
    schema: 'AttendanceEntry',
    description: 'One sign-in on a park day or at an event occurrence. Public: who, when, class and credits (the website attendance report). Officer over the player\'s home park or kingdom, or admin: the note and who entered it.',
    required: ['attendance_id', 'player_id', 'persona', 'date', 'class_id', 'class_name', 'credits', 'online', 'flavor', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'home_park_id', 'home_park_name', 'home_kingdom_id', 'home_kingdom_name', 'event_id', 'event_name', 'occurrence_id'],
    properties: [
        new OA\Property(property: 'attendance_id', type: 'integer', format: 'int64', description: 'Attendance record id.', example: 1203344, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player_id', type: ['integer', 'null'], format: 'int64', description: 'The player who signed in; null for a legacy record with no player.', example: 4471, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'Persona of that player.', example: 'Sir Reeve', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Date of the sign-in; null for a legacy record stored without a date.', example: '2026-11-21', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'class_id', type: ['integer', 'null'], format: 'int64', description: 'Class played; null when none is recorded.', example: 6, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'class_name', type: ['string', 'null'], description: 'Name of the class played.', example: 'Barbarian', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'flavor', type: ['string', 'null'], description: 'Display label the website shows instead of the class name for a Barbarian sign-in; null when none.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'credits', type: 'number', description: 'Credits earned.', example: 1, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'online', type: 'boolean', description: 'True for an online sign-in.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park credited with the sign-in. Null on an occurrence list, which does not carry it.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Name of that park. Null on an occurrence list.', example: 'Mists of Avalon', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom credited with the sign-in.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Name of that kingdom. Null on an occurrence list.', example: 'Emerald Hills', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'home_park_id', type: ['integer', 'null'], format: 'int64', description: 'The player\'s own home park.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'home_park_name', type: ['string', 'null'], description: 'Name of the home park.', example: 'Mists of Avalon', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'home_kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'The player\'s own home kingdom. Null on an occurrence list, which does not carry it.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'home_kingdom_name', type: ['string', 'null'], description: 'Name of the home kingdom.', example: 'Emerald Hills', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_id', type: ['integer', 'null'], format: 'int64', description: 'Event, for an event sign-in; null for a park day, and for an event the caller may not see (a draft).', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_name', type: ['string', 'null'], description: 'Name of that event.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_id', type: ['integer', 'null'], format: 'int64', description: 'Occurrence (dated instance) of the event; null otherwise.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'note', type: ['string', 'null'], description: 'Short note recorded on the sign-in; null when none, and always null on an occurrence list. Officer or admin only.', example: null, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'entered_by_id', type: ['integer', 'null'], format: 'int64', description: 'Player who entered the sign-in. Officer or admin only.', example: 44, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'entered_by', type: ['string', 'null'], description: 'Persona of that player; null on an occurrence list. Officer or admin only.', example: 'Sir Reeve', x: ['ork-visibility' => 'officer']),
    ]
)]
final class AttendanceEntry
{
}
