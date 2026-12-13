<?php

declare(strict_types=1);

namespace Ork\Api\Tests\Fixtures\Nav\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'NavThing',
    description: 'A thing for the navigation manifest gate fixture.',
    required: ['thing_id'],
    properties: [
        new OA\Property(property: 'thing_id', type: 'integer', description: 'Thing id.', example: 7, x: ['ork-visibility' => 'public']),
    ]
)]
final class NavThing
{
}
