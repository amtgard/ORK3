<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-13 report schema. Attributes only. */
#[OA\Schema(
    schema: 'ReportClassMaster',
    description: 'One class master or paragon award of an active player (or Legend), as the Class Masters report lists it.',
    required: ['player_id', 'persona', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'suspended', 'is_legend'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park id. Null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Home park name. Null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Home kingdom id. Null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Home kingdom name. Null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'award_name', type: 'string', description: 'Name of the award (the kingdom\'s own name for it).', example: 'Master Archer', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rank', type: 'integer', format: 'int32', description: 'Rank of the award; 0 when it has none.', example: 1, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Date the award was given. Null when none.', example: '2024-05-04', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'last_attended', type: ['string', 'null'], format: 'date', description: 'Date of the player\'s last sign-in. Null when none.', example: '2026-11-20', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'suspended', type: 'boolean', description: 'True while the player is suspended.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_legend', type: 'boolean', description: 'True for a Legend (an In Memoriam profile).', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportClassMaster
{
}
