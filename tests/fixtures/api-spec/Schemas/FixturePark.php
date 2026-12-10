<?php

declare(strict_types=1);

namespace Ork\Api\Tests\Fixtures\Spec\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FixturePark',
    description: 'A park summary.',
    required: ['park_id', 'name'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', description: 'Park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Park name.', example: 'Mists', x: ['ork-visibility' => 'public']),
    ]
)]
final class FixturePark
{
}
