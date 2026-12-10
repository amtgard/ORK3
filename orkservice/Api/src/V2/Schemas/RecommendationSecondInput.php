<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/recommendations/{recommendation_id}/seconds. Attributes only. The supporter is always the caller. */
#[OA\Schema(
    schema: 'RecommendationSecondInput',
    description: 'Your second (supporting voice) on a recommendation, with optional notes.',
    additionalProperties: false,
    example: ['notes' => 'Saw it myself.'],
    properties: [
        new OA\Property(property: 'notes', type: 'string', maxLength: 400, description: 'Why you support it (at most 400 characters); empty or absent for none.', example: 'Saw it myself.'),
    ]
)]
final class RecommendationSecondInput
{
}
