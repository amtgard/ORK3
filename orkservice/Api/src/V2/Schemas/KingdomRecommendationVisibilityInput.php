<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/kingdoms/{kingdom_id}/recommendation-visibility. Attributes only. */
#[OA\Schema(
    schema: 'KingdomRecommendationVisibilityInput',
    description: 'Whether the kingdom shows award recommendations to everyone.',
    required: ['public'],
    additionalProperties: false,
    example: ['public' => false],
    properties: [
        new OA\Property(property: 'public', type: 'boolean', description: 'True shows award recommendations to everyone, false keeps them private (monarchy and submitters only).', example: false),
    ]
)]
final class KingdomRecommendationVisibilityInput
{
}
