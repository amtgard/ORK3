<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerDietaryPreferences',
    description: 'A player\'s own dietary preferences and allergies (GET /v2/players/{player_id}/dietary-preferences). Only the player can read them.',
    required: [],
    properties: [
        new OA\Property(property: 'is_anonymous', type: 'boolean', description: 'True when the player lets organisers count their dietary needs without their name (the website\'s "anonymous" choice).', example: true, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'no_restrictions', type: 'boolean', description: 'True when the player has stated they have no dietary restrictions.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'diet_vegetarian', type: 'boolean', description: 'Dietary flag: diet vegetarian.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'diet_vegan', type: 'boolean', description: 'Dietary flag: diet vegan.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'diet_halal', type: 'boolean', description: 'Dietary flag: diet halal.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'diet_kosher', type: 'boolean', description: 'Dietary flag: diet kosher.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'diet_keto', type: 'boolean', description: 'Dietary flag: diet keto.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'diet_paleo', type: 'boolean', description: 'Dietary flag: diet paleo.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'restrict_dairy', type: 'boolean', description: 'Dietary flag: restrict dairy.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'restrict_eggs', type: 'boolean', description: 'Dietary flag: restrict eggs.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'restrict_fish', type: 'boolean', description: 'Dietary flag: restrict fish.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'restrict_honey', type: 'boolean', description: 'Dietary flag: restrict honey.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'restrict_poultry', type: 'boolean', description: 'Dietary flag: restrict poultry.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'restrict_beef', type: 'boolean', description: 'Dietary flag: restrict beef.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'restrict_pork', type: 'boolean', description: 'Dietary flag: restrict pork.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'restrict_shellfish', type: 'boolean', description: 'Dietary flag: restrict shellfish.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_milk', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_eggs', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_fish', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_shellfish', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_treenuts', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_peanuts', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_wheat', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_soy', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_sesame', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_garlic', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_gluten', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_onion', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_mushroom', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_corn', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_coconut', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_cocoa', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'allergen_nightshades', type: 'string', enum: ['none','mild','severe'], description: 'Severity of the allergy: none, mild or severe.', example: 'none', x: ['ork-visibility' => 'self']),
    ]
)]
final class PlayerDietaryPreferences
{
}
