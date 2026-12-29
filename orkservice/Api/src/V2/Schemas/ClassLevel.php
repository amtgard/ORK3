<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ClassLevel',
    description: 'One class level and the credits a player needs to reach it.',
    required: ['level', 'credits_required'],
    properties: [
        new OA\Property(property: 'level', type: 'integer', description: 'Class level, 1 to 6.', example: 2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'credits_required', type: 'integer', description: 'Total credits in a class needed to reach this level (0 for level 1).', example: 5, x: ['ork-visibility' => 'public']),
    ]
)]
final class ClassLevel
{
}
