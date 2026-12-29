<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The outcome of POST /v2/units/{unit_id}/claims. Attributes only. */
#[OA\Schema(
    schema: 'UnitClaim',
    description: 'The outcome of claiming a unit that had no manager.',
    required: ['unit_id', 'player_id'],
    properties: [
        new OA\Property(property: 'unit_id', type: 'integer', format: 'int64', description: 'The claimed unit.', example: 21, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The claimant, who now manages the unit.', example: 1234, x: ['ork-visibility' => 'public']),
    ]
)]
final class UnitClaim
{
}
