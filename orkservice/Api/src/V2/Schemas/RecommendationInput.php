<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/recommendations. Attributes only. The recommender is always the signed-in caller. */
#[OA\Schema(
    schema: 'RecommendationInput',
    description: 'A new award recommendation: who, for which award and rank, and why.',
    required: ['player_id', 'kingdom_award_id', 'reason'],
    additionalProperties: false,
    example: ['player_id' => 12, 'kingdom_award_id' => 512, 'rank' => 4, 'reason' => 'Ran the feast hall all weekend.', 'anonymous' => false, 'monarchy_only' => false],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The player recommended. Not yourself.', example: 12),
        new OA\Property(property: 'kingdom_award_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The award, as one of the kingdom awards of the player\'s kingdom or of its parent kingdom.', example: 512),
        new OA\Property(property: 'rank', type: 'integer', minimum: 0, maximum: 99, description: 'Rank for a ladder award, at most the ladder\'s top rank; 0 or absent for an award without ranks.', example: 4),
        new OA\Property(property: 'reason', type: 'string', minLength: 1, maxLength: 400, pattern: '[^ \t\r\n]', description: 'Why the player deserves it (1 to 400 characters).', example: 'Ran the feast hall all weekend.'),
        new OA\Property(property: 'anonymous', type: 'boolean', default: false, description: 'True hides your name as the recommender from everyone but ORK admins.', example: false),
        new OA\Property(property: 'monarchy_only', type: 'boolean', default: false, description: 'True hides the recommendation from everyone but the officers it is meant for (and you). Only an officer of the player\'s park or kingdom may ask; the level (park or kingdom) is set by your own authority over the player.', example: false),
    ]
)]
final class RecommendationInput
{
}
