<?php

declare(strict_types=1);

namespace Ork\Api\Tests\Fixtures\Spec\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FixturePlayer',
    description: 'A player.',
    required: ['player_id', 'persona', 'park', 'home_park', 'joined', 'status'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', maxLength: 100, example: 'Bob', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'given_name', type: ['string', 'null'], description: 'Given name.', example: 'Robert', x: ['ork-visibility' => 'player.given_name']),
        new OA\Property(property: 'park', ref: '#/components/schemas/FixturePark', description: 'Home park.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'home_park', ref: '#/components/schemas/FixturePark', nullable: true, description: 'Home park, null when none.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'awards', type: 'array', description: 'Awards.', maxItems: 500, items: new OA\Items(ref: '#/components/schemas/FixtureAward'), x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'joined', type: 'string', format: 'date-time', description: 'Created.', example: '2020-01-01T00:00:00Z', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'status', type: 'string', enum: ['active', 'retired'], description: 'Status.', example: 'active', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'email', type: 'string', format: 'email', description: 'Email.', example: 'a@b.c', x: ['ork-visibility' => 'player.email']),
    ]
)]
final class FixturePlayer
{
}
