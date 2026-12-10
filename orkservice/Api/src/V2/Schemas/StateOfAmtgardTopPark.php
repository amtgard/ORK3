<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardTopPark',
    description: 'One of the parks with the most sign-ins in the window.',
    required: ['park_id', 'park_name', 'kingdom_name', 'sign_in_count'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'The park.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: 'string', description: 'Its name.', example: 'Felfrost', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Its kingdom.', example: 'The Kingdom of the Emerald Hills', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'sign_in_count', type: 'integer', description: 'Sign-ins in the window.', example: 1410, x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardTopPark
{
}
