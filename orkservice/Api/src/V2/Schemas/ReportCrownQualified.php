<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-13 report schema. Attributes only. */
#[OA\Schema(
    schema: 'ReportCrownQualified',
    description: 'A player who has earned enough crown points in a kingdom to be crown qualified.',
    required: ['player_id', 'persona'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_points', type: 'integer', format: 'int32', description: 'Points from kingdom-level awards.', example: 4, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'ducal_points', type: 'integer', format: 'int32', description: 'Points from ducal-level awards.', example: 2, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'award_name', type: 'string', description: 'Summary of the points, as the website prints it.', example: '4 Kingdom Points, 6 Ducal Points', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class ReportCrownQualified
{
}
