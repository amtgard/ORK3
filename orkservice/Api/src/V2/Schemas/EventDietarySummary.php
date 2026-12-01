<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One row of an occurrence's dietary summary (GET …/occurrences/{occurrence_id}/dietary-summary): a player who is going
 * or signed in, and their recorded dietary preferences. Attributes only. The route is limited to feast staff and the
 * event's managers (event.cap feast), as on the website's feast tab. A row whose player chose to stay anonymous (or
 * recorded no preferences, which the domain treats as anonymous) carries no player id or persona (P2-18). Every property is `authenticated` (never shown logged out; the route already requires feast staff).
 */
#[OA\Schema(
    schema: 'EventDietarySummary',
    description: 'One attendee\'s dietary needs for an occurrence; anonymous rows carry no identity.',
    properties: [
        new OA\Property(property: 'player_id', type: ['integer', 'null'], format: 'int64', description: 'Player id; null for an anonymous row.', example: 4412, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'Persona; null for an anonymous row.', example: 'Bob the Bold', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'anonymous', type: 'boolean', description: 'True when the player asked to stay anonymous (or recorded no preferences).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'checked_in', type: 'boolean', description: 'True when the player has signed in at this occurrence.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'has_preferences', type: 'boolean', description: 'True when the player recorded dietary preferences at all.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'no_restrictions', type: 'boolean', description: 'True when the player recorded that they have no restrictions.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'diets', type: 'array', description: 'Diets followed.', example: ['vegetarian'], items: new OA\Items(type: 'string', enum: ['vegetarian', 'vegan', 'halal', 'kosher', 'keto', 'paleo']), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'restrictions', type: 'array', description: 'Foods avoided.', example: ['pork'], items: new OA\Items(type: 'string', enum: ['dairy', 'eggs', 'fish', 'honey', 'poultry', 'beef', 'pork', 'shellfish']), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'allergens', type: 'array', description: 'Allergies.', example: ['peanuts'], items: new OA\Items(type: 'string', enum: ['milk', 'eggs', 'fish', 'shellfish', 'treenuts', 'peanuts', 'wheat', 'soy', 'sesame', 'garlic', 'gluten', 'onion', 'mushroom', 'corn', 'coconut', 'cocoa', 'nightshades']), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class EventDietarySummary
{
}
