<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/recommendations/cluster-resolutions. Attributes only. */
#[OA\Schema(
    schema: 'RecommendationClusterResolutionInput',
    description: 'The honor that was granted: the player, the kingdom award and the rank whose open recommendations are now fulfilled.',
    required: ['player_id', 'kingdom_award_id'],
    additionalProperties: false,
    example: ['player_id' => 12, 'kingdom_award_id' => 512, 'rank' => 4],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The player who was granted the award.', example: 12),
        new OA\Property(property: 'kingdom_award_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The kingdom award granted, of the player\'s kingdom or its parent kingdom.', example: 512),
        new OA\Property(property: 'rank', type: 'integer', minimum: 0, maximum: 99, default: 0, description: 'The rank granted; 0 or absent for an award without ranks.', example: 4),
    ]
)]
final class RecommendationClusterResolutionInput
{
}
