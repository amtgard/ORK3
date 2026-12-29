<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One sign-in of a player (GET /v2/players/{player_id}/attendance). Attributes only.
 * Public: where, when, what class and how many credits (the website's attendance tab). Officer (over the player's
 * home park or kingdom, or admin): the row note and who entered it, how (catalog row, stricter than the website,
 * which shows "By" to everyone).
 */
#[OA\Schema(
    schema: 'PlayerAttendanceEntry',
    description: 'One attendance (sign-in) record of a player.',
    required: [
        'attendance_id', 'date', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'event_id', 'event_name',
        'occurrence_id', 'class_id', 'class_name', 'flavor', 'credits', 'online',
    ],
    properties: [
        new OA\Property(property: 'attendance_id', type: 'integer', format: 'int64', description: 'Attendance record id.', example: 1203344, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Date of the sign-in (local to the park or event); null for a legacy record stored without a date.', example: '2026-11-21', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park credited; for an event sign-in without one, the event\'s park. Null when neither is known.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Name of that park.', example: 'Mists of Avalon', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom credited; for an event sign-in without one, the event\'s kingdom. Null when neither is known.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Name of that kingdom.', example: 'Emerald Hills', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_id', type: ['integer', 'null'], format: 'int64', description: 'Event, for an event sign-in; null for a park day.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_name', type: ['string', 'null'], description: 'Name of that event.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_id', type: ['integer', 'null'], format: 'int64', description: 'Event occurrence (dated instance), for an event sign-in; null otherwise.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'class_id', type: 'integer', format: 'int64', description: 'Class played.', example: 6, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'class_name', type: ['string', 'null'], description: 'Name of the class played.', example: 'Barbarian', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'flavor', type: ['string', 'null'], description: 'Display label the website shows instead of the class name when set; null when none.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'credits', type: 'number', description: 'Credits earned.', example: 1, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'online', type: 'boolean', description: 'True for an online sign-in.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'note', type: ['string', 'null'], description: 'Short note recorded on the sign-in; null when none. Officer or admin only.', example: null, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'entered_by_id', type: ['integer', 'null'], format: 'int64', description: 'Player who entered the sign-in; null when unknown. Officer or admin only.', example: 44, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'entered_by', type: ['string', 'null'], description: 'Persona of that player. Officer or admin only.', example: 'Sir Reeve', x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'entry_method', type: 'string', enum: ['manual', 'signin_link', 'self_reg', 'bulk_import'], description: 'How the sign-in was entered. Officer or admin only.', example: 'manual', x: ['ork-visibility' => 'officer']),
    ]
)]
final class PlayerAttendanceEntry
{
}
