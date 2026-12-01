<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One RSVP of an occurrence (GET …/occurrences/{occurrence_id}/rsvps). Attributes only. A per-person item (P2-16,
 * Subject::player). The route itself is limited to the event's managers and attendance staff (event.cap), which is
 * who sees this list on the website (Eventnew_index.tpl RSVP tab, CanManageAttendance), so the waiver flag is
 * `authenticated` here: a per-person `officer` tier would be decided against each player's home park and hide it from
 * the event staff the route exists for. No real name, email or username is ever mapped. Every property is `authenticated`: the list is never shown logged out, and the route already requires event staff.
 */
#[OA\Schema(
    schema: 'EventRsvp',
    description: 'A player who answered an occurrence\'s RSVP, with the facts event staff need at check-in.',
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 4412, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'is_legend', type: 'boolean', description: 'True for a Legend (an In Memoriam profile).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'status', type: 'string', enum: ['going', 'interested'], description: 'The answer.', example: 'going', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'waivered', type: 'boolean', description: 'True when the player has a waiver on file.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park id; null when none.', example: 7, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'park_abbreviation', type: ['string', 'null'], description: 'Home park abbreviation; null when none.', example: 'DS', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Home kingdom id; null when none.', example: 3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_abbreviation', type: ['string', 'null'], description: 'Home kingdom abbreviation; null when none.', example: 'RW', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'last_class_id', type: ['integer', 'null'], format: 'int64', description: 'Class of the player\'s latest sign-in anywhere; null when none.', example: 6, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'last_class_name', type: ['string', 'null'], description: 'Name of that class; null when none.', example: 'Warrior', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class EventRsvp
{
}
