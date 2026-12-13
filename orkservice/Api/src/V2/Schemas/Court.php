<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One court with its agenda: header, lines and notes. Attributes only. Every property is `authenticated`: the routes that return it are
 * decided by the route's policy (court.manage, court.scope or a signed-in caller), so the tier only keeps the fields
 * from an anonymous caller.
 */
#[OA\Schema(
    schema: 'Court',
    description: 'One court with its agenda: header, lines and notes.',
    properties: [
        new OA\Property(property: 'court_id', type: 'integer', format: 'int64', description: 'Court id.', example: 4101, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Owning kingdom.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Owning park; null for a kingdom court.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'name', type: 'string', description: 'Court name.', example: 'Crown Court', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'court_date', type: ['string', 'null'], format: 'date', description: 'Date the court is or was held; null when undated.', example: '2026-12-20', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'held_before_today', type: 'boolean', description: 'True when the court date is in the past.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'status', type: 'string', description: 'Court status.', example: 'published', enum: ['draft', 'published', 'complete'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'mode', type: 'string', description: 'Planning mode.', example: 'plan', enum: ['run', 'plan'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'occurrence_id', type: ['integer', 'null'], format: 'int64', description: 'The event occurrence the court belongs to; null when none.', example: 3301, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'event_name', type: ['string', 'null'], description: 'Name of that event; null when none.', example: 'Midwinter Coronation', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Name of the owning park; null for a kingdom court.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Name of the owning kingdom.', example: 'Crystal Groves', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'created_by_id', type: ['integer', 'null'], format: 'int64', description: 'Player id of the court\'s creator; null when unknown.', example: 7006, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'recorder_id', type: ['integer', 'null'], format: 'int64', description: 'Player id of the designated recorder; null when none.', example: 7005, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'recorder_persona', type: ['string', 'null'], description: 'Persona of the recorder; null when none.', example: 'Scribe Ansel', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'last_printed_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the agenda was last printed; null when never.', example: '2026-12-01T10:30:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'last_printed_award_count', type: ['integer', 'null'], description: 'Line count at the last print; null when never printed.', example: 11, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'lines', type: 'array', maxItems: 1000, description: 'The agenda lines in running order. Hidden recommendation text is withheld for this caller.', example: [], items: new OA\Items(ref: '#/components/schemas/CourtLine'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'notes', type: 'array', maxItems: 500, description: 'The agenda notes in running order.', example: [], items: new OA\Items(ref: '#/components/schemas/CourtNote'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class Court
{
}
