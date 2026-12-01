<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-13 report schema. Attributes only. */
#[OA\Schema(
    schema: 'ReportTournament',
    description: 'A tournament, with the kingdom, park and event it was held for.',
    required: ['tournament_id', 'name', 'description', 'url', 'date_time', 'kingdom_id', 'kingdom_name', 'park_id', 'park_name', 'occurrence_id', 'event_name'],
    properties: [
        new OA\Property(property: 'tournament_id', type: 'integer', format: 'int64', description: 'Tournament id.', example: 31, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Tournament name.', example: 'Spring Melee Tournament', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Description, as entered. Null when none.', example: 'Open bouts.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'url', type: ['string', 'null'], description: 'Address of the tournament page. Null when none.', example: 'https://example.org/t/31', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'date_time', type: ['string', 'null'], format: 'local-date-time', description: 'When the tournament was held (wall-clock time, no offset). Null when none.', example: '2026-05-02T10:00:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom it was held for. Null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Kingdom name. Null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park it was held for. Null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Park name. Null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_id', type: ['integer', 'null'], format: 'int64', description: 'Event occurrence it was part of. Null when none.', example: 88, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_name', type: ['string', 'null'], description: 'Name of that event (published events only). Null when none.', example: 'Spring Melee', x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportTournament
{
}
