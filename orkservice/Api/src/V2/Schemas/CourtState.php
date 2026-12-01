<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The live state of a court for the multi-manager poll. Its version is also the response ETag. Attributes only. Every property is `authenticated`: the routes that return it are
 * decided by the route's policy (court.manage, court.scope or a signed-in caller), so the tier only keeps the fields
 * from an anonymous caller.
 */
#[OA\Schema(
    schema: 'CourtState',
    description: 'The live state of a court for the multi-manager poll. Its version is also the response ETag.',
    properties: [
        new OA\Property(property: 'version', type: 'string', description: 'Hash of the court status, mode, lines and notes; changes on any edit, reorder, add or remove.', example: '5d41402abc4b2a76b9719d911017c592', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'mode', type: 'string', description: 'Planning mode.', example: 'plan', enum: ['run', 'plan'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'court_status', type: 'string', description: 'Court status; empty when the court row is gone.', example: 'published', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'lines', type: 'array', maxItems: 1000, description: 'Every line\'s state, by line id.', example: [], items: new OA\Items(ref: '#/components/schemas/CourtStateLine'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtState
{
}
