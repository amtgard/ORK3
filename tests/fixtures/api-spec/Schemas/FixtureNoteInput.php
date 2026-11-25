<?php

declare(strict_types=1);

namespace Ork\Api\Tests\Fixtures\Spec\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FixtureNoteInput',
    description: 'A new note.',
    required: ['text'],
    additionalProperties: false,
    example: ['text' => 'Hello', 'kind' => 'general'],
    properties: [
        new OA\Property(property: 'text', type: 'string', description: 'Text.', minLength: 1, maxLength: 2000),
        new OA\Property(property: 'kind', type: 'string', description: 'Kind.', enum: ['general', 'warning'], default: 'general'),
        new OA\Property(property: 'tags', type: 'array', description: 'Tags.', maxItems: 5, uniqueItems: true, items: new OA\Items(type: 'string', pattern: '^[a-z]+$')),
        new OA\Property(property: 'park', ref: '#/components/schemas/FixturePark', nullable: true, description: 'Park, or null for none.'),
    ]
)]
final class FixtureNoteInput
{
}
