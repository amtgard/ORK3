<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20 explorer registry column. Attributes only. */
#[OA\Schema(
    schema: 'ExplorerRegistryColumn',
    description: 'One column a query may ask for.',
    required: ['key', 'label', 'group', 'type', 'default'],
    properties: [
        new OA\Property(property: 'key', type: 'string', description: 'The column key, as given in a query\'s `columns`.', example: 'home_park', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'label', type: 'string', description: 'The column heading.', example: 'Home park', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'group', type: 'string', description: 'Heading the column is listed under.', example: 'Location', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'type', type: 'string', enum: ['text', 'date', 'number', 'bool'], description: 'How its cells read (see `ExplorerResultColumn`).', example: 'text', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'default', type: 'boolean', description: 'True for the columns the website shows before any are chosen (awards: returned when a query names none).', example: true, x: ['ork-visibility' => 'public']),
    ]
)]
final class ExplorerRegistryColumn
{
}
