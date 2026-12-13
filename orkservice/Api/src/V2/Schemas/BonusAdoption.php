<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'BonusAdoption',
    description: 'A kingdom that has adopted an Amtgard-wide bonus credit category (GET /v2/bonus-credit-categories/{bonus_credit_category_id}/adoptions). Only an ORK admin may call the route, so every field is `authenticated`.',
    required: [],
    properties: [
        new OA\Property(property: 'adoption_id', type: 'integer', format: 'int64', description: 'Adoption row id.', example: 6, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The adopting kingdom.', example: 3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Name of that kingdom.', example: 'Emerald Hills', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'adopted_by', type: ['integer', 'null'], format: 'int64', description: 'Player id of whoever adopted it.', example: 4000, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'adopted_by_persona', type: ['string', 'null'], description: 'Persona of whoever adopted it.', example: 'King Aurelian', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'adopted_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was adopted.', example: '2026-11-01T09:00:00', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class BonusAdoption
{
}
