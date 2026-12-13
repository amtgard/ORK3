<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PUT /v2/players/{player_id}/dietary-preferences (W-01.2). Attributes only. The whole set is replaced, as the
 * website's form does: a flag left out is false and an allergy left out is `none`. `is_anonymous` is required because
 * it decides whether organisers see your name next to these needs.
 */
#[OA\Schema(
    schema: 'PlayerDietaryPreferencesInput',
    description: 'Your dietary preferences and allergies; the whole set is replaced.',
    required: ['is_anonymous'],
    additionalProperties: false,
    example: ['is_anonymous' => true, 'diet_vegetarian' => true, 'allergen_peanuts' => 'severe'],
    properties: [
        new OA\Property(property: 'is_anonymous', type: 'boolean', description: 'True to let organisers count these needs without your name.', example: true),
        new OA\Property(property: 'no_restrictions', type: 'boolean', description: 'True when you have no dietary restrictions. Absent is false.', example: false),
        new OA\Property(property: 'diet_vegetarian', type: 'boolean', description: 'Dietary flag: diet vegetarian. Absent is false.', example: false),
        new OA\Property(property: 'diet_vegan', type: 'boolean', description: 'Dietary flag: diet vegan. Absent is false.', example: false),
        new OA\Property(property: 'diet_halal', type: 'boolean', description: 'Dietary flag: diet halal. Absent is false.', example: false),
        new OA\Property(property: 'diet_kosher', type: 'boolean', description: 'Dietary flag: diet kosher. Absent is false.', example: false),
        new OA\Property(property: 'diet_keto', type: 'boolean', description: 'Dietary flag: diet keto. Absent is false.', example: false),
        new OA\Property(property: 'diet_paleo', type: 'boolean', description: 'Dietary flag: diet paleo. Absent is false.', example: false),
        new OA\Property(property: 'restrict_dairy', type: 'boolean', description: 'Dietary flag: restrict dairy. Absent is false.', example: false),
        new OA\Property(property: 'restrict_eggs', type: 'boolean', description: 'Dietary flag: restrict eggs. Absent is false.', example: false),
        new OA\Property(property: 'restrict_fish', type: 'boolean', description: 'Dietary flag: restrict fish. Absent is false.', example: false),
        new OA\Property(property: 'restrict_honey', type: 'boolean', description: 'Dietary flag: restrict honey. Absent is false.', example: false),
        new OA\Property(property: 'restrict_poultry', type: 'boolean', description: 'Dietary flag: restrict poultry. Absent is false.', example: false),
        new OA\Property(property: 'restrict_beef', type: 'boolean', description: 'Dietary flag: restrict beef. Absent is false.', example: false),
        new OA\Property(property: 'restrict_pork', type: 'boolean', description: 'Dietary flag: restrict pork. Absent is false.', example: false),
        new OA\Property(property: 'restrict_shellfish', type: 'boolean', description: 'Dietary flag: restrict shellfish. Absent is false.', example: false),
        new OA\Property(property: 'allergen_milk', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to milk: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_eggs', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to eggs: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_fish', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to fish: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_shellfish', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to shellfish: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_treenuts', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to treenuts: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_peanuts', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to peanuts: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_wheat', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to wheat: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_soy', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to soy: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_sesame', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to sesame: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_garlic', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to garlic: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_gluten', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to gluten: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_onion', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to onion: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_mushroom', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to mushroom: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_corn', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to corn: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_coconut', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to coconut: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_cocoa', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to cocoa: none, mild or severe. Absent is none.', example: 'none'),
        new OA\Property(property: 'allergen_nightshades', type: 'string', enum: ['none', 'mild', 'severe'], description: 'Allergy to nightshades: none, mild or severe. Absent is none.', example: 'none'),
    ]
)]
final class PlayerDietaryPreferencesInput
{
}
