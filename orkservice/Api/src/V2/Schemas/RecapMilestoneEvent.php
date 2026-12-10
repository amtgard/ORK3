<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** An event occurrence that was a park's 25th, 50th, 75th (and so on) event. Attributes only (R-14). Every property is public: the website's public Recap page and its JSON show the same aggregates and award personas to a logged-out visitor. */
#[OA\Schema(
    schema: 'RecapMilestoneEvent',
    description: 'An event occurrence that was a park\'s 25th, 50th, 75th (and so on) event.',
    required: ['event_id', 'occurrence_id', 'event_name', 'start', 'event_number', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name'],
    properties: [
        new OA\Property(property: 'event_id', type: 'integer', format: 'int64', description: 'Event id.', example: 41, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', description: 'Id of the dated occurrence.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_name', type: ['string', 'null'], description: 'Event name.', example: 'Fighter Practice', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'start', type: ['string', 'null'], format: 'local-date-time', description: 'Start, wall-clock; null when unknown.', example: '2026-11-22T10:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_number', type: 'integer', description: 'Which event of the park this was.', example: 175, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park id; null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Park name; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom id; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Kingdom name; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
    ]
)]
final class RecapMilestoneEvent
{
}
