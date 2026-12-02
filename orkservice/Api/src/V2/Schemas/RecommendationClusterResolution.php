<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The answer of POST /v2/recommendations/cluster-resolutions. Attributes only. Officer-only route. */
#[OA\Schema(
    schema: 'RecommendationClusterResolution',
    description: 'How many open recommendations for the honor were closed as granted, and how many are left.',
    required: ['player_id', 'kingdom_award_id', 'rank', 'resolved', 'remaining'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The player.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_award_id', type: 'integer', format: 'int64', description: 'The kingdom award.', example: 512, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'rank', type: 'integer', description: 'The rank; 0 for an award without ranks.', example: 4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'resolved', type: 'integer', description: 'Recommendations closed as granted now (their recommenders and seconds are notified).', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'remaining', type: 'integer', description: 'Open recommendations for this honor that you can see and that are still left, because they were made after the newest grant.', example: 0, x: ['ork-visibility' => 'public']),
    ]
)]
final class RecommendationClusterResolution
{
}
