<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardClassSignIns',
    description: 'Sign-ins played as one class in the window.',
    required: ['class_id', 'class_name', 'sign_in_count', 'percentage', 'rank', 'inflated_note'],
    properties: [
        new OA\Property(property: 'class_id', type: 'integer', format: 'int64', description: 'The class.', example: 5, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'class_name', type: 'string', description: 'Its name.', example: 'Barbarian', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'sign_in_count', type: 'integer', description: 'Sign-ins in the window.', example: 2210, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'percentage', type: 'number', description: 'Share of all sign-ins listed, in percent (one decimal).', example: 9.4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'rank', type: 'integer', description: 'Position by sign-ins, 1 for the most.', example: 2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'inflated_note', type: 'boolean', description: 'True when the count is known to be inflated (the class is the sign-in default).', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardClassSignIns
{
}
