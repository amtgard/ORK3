<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One park in the top parks by attendance (GET /v2/reports/top-parks). Attributes only (R-12). */
#[OA\Schema(
    schema: 'ReportTopPark',
    description: 'One park in the top parks by attendance (GET /v2/reports/top-parks).',
    required: ['park_id', 'name', 'kingdom_id', 'kingdom_name', 'park_title', 'attendance', 'has_heraldry'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', description: 'Park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Park name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: 'integer', description: 'Kingdom id.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Kingdom name.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_title', type: ['string', 'null'], description: 'Park title such as Barony; null when none.', example: 'Barony', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'attendance', type: 'integer', description: 'Player-weeks of attendance in the window (a player counts once per week).', example: 212, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'has_heraldry', type: 'boolean', description: 'True when the park has a heraldry image.', example: true, x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportTopPark
{
}
