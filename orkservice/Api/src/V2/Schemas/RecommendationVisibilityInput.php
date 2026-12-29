<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/recommendations/{recommendation_id}/visibility. Attributes only. */
#[OA\Schema(
    schema: 'RecommendationVisibilityInput',
    description: 'Whether the recommendation is Monarchy Only (seen only by the officers it is meant for and its recommender).',
    required: ['monarchy_only'],
    additionalProperties: false,
    example: ['monarchy_only' => true],
    properties: [
        new OA\Property(property: 'monarchy_only', type: 'boolean', description: 'True hides it at your own level (park or kingdom officer; an existing higher level is kept); false makes it visible again, which needs an officer at its level.', example: true),
    ]
)]
final class RecommendationVisibilityInput
{
}
