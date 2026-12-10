<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** An event with sign-ins in the last 24 hours, with counts for three windows. Attributes only (R-07). All properties are public: the website shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'LiveStatsEvent',
    description: 'An event with sign-ins in the last 24 hours, with counts for three windows.',
    required: ['event_id', 'occurrence_id', 'name', 'kingdom_name', 'lat', 'lng', 'coord_source', 'day', 'h3', 'm30'],
    properties: [

        new OA\Property(property: 'event_id', type: 'integer', format: 'int64', description: 'Event id.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_id', type: ['integer', 'null'], format: 'int64', description: 'Event occurrence (dated instance) the sign-ins were for; null when unknown.', example: 301, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: ['string', 'null'], description: 'Event name; null when the event is not published (a draft) or no longer exists.', example: 'Midwinter Melee', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Hosting kingdom name; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'lat', type: ['number', 'null'], description: 'Venue latitude; null when unknown.', example: 44.97, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'lng', type: ['number', 'null'], description: 'Venue longitude; null when unknown.', example: -93.26, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'coord_source', type: 'string', enum: ['own', 'at_park', 'none'], description: 'Where the coordinates come from: the event\'s own venue, the park it is held at, or nowhere.', example: 'own', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'day', type: 'integer', description: 'Sign-ins in the last 24 hours.', example: 40, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'h3', type: 'integer', description: 'Sign-ins in the last 3 hours.', example: 14, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'm30', type: 'integer', description: 'Sign-ins in the last 30 minutes.', example: 2, x: ['ork-visibility' => 'public']),
    ]
)]
final class LiveStatsEvent
{
}
