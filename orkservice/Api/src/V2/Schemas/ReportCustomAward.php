<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-13 report schema. Attributes only. */
#[OA\Schema(
    schema: 'ReportCustomAward',
    description: 'A custom-named award held by an active player, as the Custom Awards report lists it.',
    required: ['player_id', 'persona', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'custom_award_name', 'date', 'is_legend'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park id. Null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Home park name. Null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Home kingdom id. Null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Home kingdom name. Null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'custom_award_name', type: 'string', description: 'The award\'s custom name.', example: 'Order of the Golden Spoon', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Date the award was given. Null when none.', example: '2025-03-02', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'note', type: ['string', 'null'], description: 'Note recorded with the award. Null when none.', example: 'For the feast', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'given_by_id', type: ['integer', 'null'], format: 'int64', description: 'Player who gave the award. Null when none.', example: 15, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'given_by', type: ['string', 'null'], description: 'Persona of the player who gave the award. Null when none.', example: 'Lady Ann', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'is_legend', type: 'boolean', description: 'True for a Legend (an In Memoriam profile).', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportCustomAward
{
}
