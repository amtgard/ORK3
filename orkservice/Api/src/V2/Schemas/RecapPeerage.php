<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A knighthood, masterhood or paragon award given in the week. Attributes only (R-14). Every property is public: the website's public Recap page and its JSON show the same aggregates and award personas to a logged-out visitor. */
#[OA\Schema(
    schema: 'RecapPeerage',
    description: 'A knighthood, masterhood or paragon award given in the week.',
    required: ['player_award_id', 'date', 'player_id', 'persona', 'award_name', 'peerage', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name'],
    properties: [
        new OA\Property(property: 'player_award_id', type: 'integer', format: 'int64', description: 'Id of the award row.', example: 5120, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Date the award was given; null when unknown.', example: '2026-11-22', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Id of the player who received it.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'Persona of the player.', example: 'Sir Example', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'award_name', type: ['string', 'null'], description: 'Name of the award.', example: 'Knight of the Flame', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'peerage', type: ['string', 'null'], description: 'Peerage kind: Knight, Master or Paragon.', example: 'Knight', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park id; null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Park name; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom id; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Kingdom name; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
    ]
)]
final class RecapPeerage
{
}
