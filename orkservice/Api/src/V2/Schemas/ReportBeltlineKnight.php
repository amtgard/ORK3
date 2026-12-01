<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-13 report schema. Attributes only. */
#[OA\Schema(
    schema: 'ReportBeltlineKnight',
    description: 'A knight of the report\'s kingdom.',
    required: ['player_id', 'persona'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 15, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Sir Alys', x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportBeltlineKnight
{
}
