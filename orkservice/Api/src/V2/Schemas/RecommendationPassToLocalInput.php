<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/recommendations/{recommendation_id}/pass-to-local. Attributes only. */
#[OA\Schema(
    schema: 'RecommendationPassToLocalInput',
    description: 'Whether the kingdom hands the recommendation to the recommended player\'s park to award.',
    required: ['passed'],
    additionalProperties: false,
    example: ['passed' => true],
    properties: [
        new OA\Property(property: 'passed', type: 'boolean', description: 'True passes it to the park (its officers are notified the first time); false takes it back.', example: true),
    ]
)]
final class RecommendationPassToLocalInput
{
}
