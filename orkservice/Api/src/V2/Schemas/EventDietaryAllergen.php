<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One allergy of a named dietary-summary row, with its severity (the stored value 1 is mild, 2 severe). Attributes only. */
#[OA\Schema(
    schema: 'EventDietaryAllergen',
    description: 'An allergy and how severe the player says it is.',
    properties: [
        new OA\Property(property: 'name', type: 'string', enum: ['milk', 'eggs', 'fish', 'shellfish', 'treenuts', 'peanuts', 'wheat', 'soy', 'sesame', 'garlic', 'gluten', 'onion', 'mushroom', 'corn', 'coconut', 'cocoa', 'nightshades'], description: 'The allergen.', example: 'peanuts', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'severity', type: 'string', enum: ['mild', 'severe'], description: 'How severe the allergy is.', example: 'severe', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class EventDietaryAllergen
{
}
