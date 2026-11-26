<?php

declare(strict_types=1);

namespace Ork\Api\Tests\Fixtures\LintBad\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'LintBadThing',
    description: 'A thing for the lint-blocks-the-build fixture.',
    required: ['thing_id'],
    properties: [
        new OA\Property(property: 'thing_id', type: 'integer', description: 'Thing id.', example: 7, x: ['ork-visibility' => 'public']),
    ]
)]
final class LintBadThing
{
}
