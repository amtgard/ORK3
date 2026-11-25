<?php

declare(strict_types=1);

namespace Ork\Api\Tests\Fixtures\Spec\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FixtureAward',
    description: 'An award row.',
    required: ['award_id'],
    properties: [
        new OA\Property(property: 'award_id', type: 'integer', description: 'Award id.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'rank', type: ['integer', 'null'], description: 'Rank.', minimum: 1, maximum: 10, example: 2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'note', type: 'string', description: 'Officer note.', example: 'x', x: ['ork-visibility' => 'officer']),
    ]
)]
final class FixtureAward
{
}
