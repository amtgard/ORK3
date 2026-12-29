<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One upcoming RSVP of the signed-in player (GET /me/rsvps). Attributes only. */
#[OA\Schema(
    schema: 'UpcomingRsvp',
    description: 'An occurrence the signed-in player has RSVPed to that has not ended yet.',
    properties: [
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', description: 'Occurrence id (one dated instance of the event).', example: 5521, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'event_id', type: 'integer', format: 'int64', description: 'Event id.', example: 310, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'event_name', type: 'string', description: 'Event name.', example: 'Spring War', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'start', type: ['string', 'null'], format: 'local-date-time', description: 'Start, wall-clock; null when not stored.', example: '2026-12-12T10:00:00', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'end', type: ['string', 'null'], format: 'local-date-time', description: 'End, wall-clock; null when not stored.', example: '2026-12-12T18:00:00', x: ['ork-visibility' => 'self']),
    ]
)]
final class UpcomingRsvp
{
}
