<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardKingdomParks',
    description: 'Active and retired parks of one kingdom.',
    required: ['kingdom_id', 'kingdom_name', 'active_parks', 'retired_parks', 'active_per_retired', 'sign_ins_per_park'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Its name.', example: 'The Kingdom of the Emerald Hills', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active_parks', type: 'integer', description: 'Active parks.', example: 41, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'retired_parks', type: 'integer', description: 'Retired parks.', example: 18, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active_per_retired', type: ['number', 'null'], description: 'Active parks per retired park (one decimal); null when none is retired.', example: 2.3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'sign_ins_per_park', type: ['number', 'null'], description: 'Sign-ins in the window per active park; null with no active park.', example: 450.2, x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardKingdomParks
{
}
