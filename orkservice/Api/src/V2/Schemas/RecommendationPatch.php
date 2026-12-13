<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PATCH /v2/recommendations/{recommendation_id}. Attributes only. Only the reason can change. */
#[OA\Schema(
    schema: 'RecommendationPatch',
    description: 'The recommendation\'s reason, changed by its recommender. Other state has its own operations.',
    additionalProperties: false,
    example: ['reason' => 'Ran the feast hall all weekend, and cleaned up after.'],
    properties: [
        new OA\Property(property: 'reason', type: 'string', minLength: 1, maxLength: 400, pattern: '[^ \t\r\n]', description: 'The new reason (1 to 400 characters).', example: 'Ran the feast hall all weekend, and cleaned up after.'),
    ]
)]
final class RecommendationPatch
{
}
