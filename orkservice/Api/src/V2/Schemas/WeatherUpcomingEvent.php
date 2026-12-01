<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A published event or occurrence in the next days, with the forecast for its start day. Attributes only (R-07). All properties are public: the website's weather page shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'WeatherUpcomingEvent',
    description: 'A published event or occurrence in the next days, with the forecast for its start day.',
    required: ['event_id', 'occurrence_id', 'name', 'park_id', 'park_name', 'kingdom_name', 'lat', 'lng', 'start', 'end', 'forecast', 'badges'],
    properties: [

        new OA\Property(property: 'event_id', type: 'integer', format: 'int64', description: 'Event id.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', description: 'Event occurrence (dated instance) id.', example: 301, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Event name.', example: 'Midwinter Melee', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park where the event is held, else its host park; null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Host park name; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Host kingdom name; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'lat', type: ['number', 'null'], description: 'Venue latitude; null when unknown.', example: 44.97, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'lng', type: ['number', 'null'], description: 'Venue longitude; null when unknown.', example: -93.26, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'start', type: ['string', 'null'], format: 'local-date-time', description: 'Start, wall-clock at the event.', example: '2026-12-12T10:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'end', type: ['string', 'null'], format: 'local-date-time', description: 'End, wall-clock at the event; null when none is set.', example: '2026-12-12T18:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'forecast', description: 'Forecast for the start day (today for an event already under way); null when the cache has none.', oneOf: [new OA\Schema(ref: '#/components/schemas/WeatherForecast'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'badges', type: 'array', maxItems: 20, description: 'Safety badges of that forecast, empty when none.', items: new OA\Items(ref: '#/components/schemas/WeatherBadge'), x: ['ork-visibility' => 'public']),
    ]
)]
final class WeatherUpcomingEvent
{
}
