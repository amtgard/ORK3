<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20 explorer result column. Attributes only. */
#[OA\Schema(
    schema: 'ExplorerResultColumn',
    description: 'One column of an explorer result.',
    required: ['key', 'label', 'type'],
    properties: [
        new OA\Property(property: 'key', type: 'string', description: 'The column key, as in the registry.', example: 'last_signin', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'label', type: 'string', description: 'The column heading.', example: 'Last sign-in date', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'type', type: 'string', enum: ['text', 'date', 'number', 'bool'], description: 'How to read the cells: `date` cells are YYYY-MM-DD (lifetime dues read `Lifetime`), `number` cells are digits, `bool` cells are `true` or `false`.', example: 'date', x: ['ork-visibility' => 'public']),
    ]
)]
final class ExplorerResultColumn
{
}
