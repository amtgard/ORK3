<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** An active kingdom a recap can be scoped to. Attributes only (R-14). Every property is public: the website's public Recap page and its JSON show the same aggregates and award personas to a logged-out visitor. */
#[OA\Schema(
    schema: 'RecapKingdomRef',
    description: 'An active kingdom a recap can be scoped to.',
    required: ['kingdom_id', 'name'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Kingdom id.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Kingdom name.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
    ]
)]
final class RecapKingdomRef
{
}
