<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One NAMED row of an occurrence's dietary summary (GET …/occurrences/{occurrence_id}/dietary-summary): a player who
 * is going or signed in, recorded dietary preferences and did not ask to stay anonymous. Attributes only.
 *
 * Website parity (Eventnew_index.tpl feast tab, `$_dsNamed`): players who chose anonymity, or recorded nothing, are
 * never listed one by one; the route reports them only as counts in `meta` (R-05 fix round 1, I1), so neither the
 * item order nor `checked_in` says anything about them. The route is limited to the website's CanManageFeast set
 * (event authority, staff `manage` or `feast`). Every property is `authenticated` (never shown logged out; the route
 * already requires feast staff).
 */
#[OA\Schema(
    schema: 'EventDietarySummary',
    description: 'One named attendee\'s dietary needs for an occurrence. Anonymous attendees are only counted, in `meta.anonymous`.',
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 4412, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'checked_in', type: 'boolean', description: 'True when the player has signed in at this occurrence.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'no_restrictions', type: 'boolean', description: 'True when the player recorded that they have no restrictions.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'diets', type: 'array', description: 'Diets followed.', example: ['vegetarian'], items: new OA\Items(type: 'string', enum: ['vegetarian', 'vegan', 'halal', 'kosher', 'keto', 'paleo']), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'restrictions', type: 'array', description: 'Foods avoided.', example: ['pork'], items: new OA\Items(type: 'string', enum: ['dairy', 'eggs', 'fish', 'honey', 'poultry', 'beef', 'pork', 'shellfish']), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'allergens', type: 'array', description: 'Allergies, each with its severity.', example: [['name' => 'peanuts', 'severity' => 'severe']], items: new OA\Items(ref: '#/components/schemas/EventDietaryAllergen'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class EventDietarySummary
{
}
