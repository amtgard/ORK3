<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-13 report schema. Attributes only. */
#[OA\Schema(
    schema: 'ReportGuildEntry',
    description: 'A player\'s attendance count in one class (guild) over the report window.',
    required: ['player_id', 'persona', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'class_id', 'class_name'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park id. Null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Home park name. Null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Home kingdom id. Null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Home kingdom name. Null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'class_id', type: 'integer', format: 'int64', description: 'Class id.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'class_name', type: 'string', description: 'Class name.', example: 'Archer', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'attendance_count', type: 'integer', format: 'int32', description: 'Sign-ins in that class during the window.', example: 9, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class ReportGuildEntry
{
}
