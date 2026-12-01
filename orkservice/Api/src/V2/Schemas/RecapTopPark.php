<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One of the best-attended parks of the week. Attributes only (R-14). Every property is public: the website's public Recap page and its JSON show the same aggregates and award personas to a logged-out visitor. */
#[OA\Schema(
    schema: 'RecapTopPark',
    description: 'One of the best-attended parks of the week.',
    required: ['park_id', 'park_name', 'has_heraldry', 'kingdom_id', 'kingdom_name', 'attendance'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Park id.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Park name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'has_heraldry', type: 'boolean', description: 'Whether the park has heraldry.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom id; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Kingdom name; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'attendance', type: 'integer', description: 'Distinct players signed in.', example: 64, x: ['ork-visibility' => 'public']),
    ]
)]
final class RecapTopPark
{
}
