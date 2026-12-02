<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PATCH /v2/recommendations/{recommendation_id}/seconds/{second_id}. Attributes only. */
#[OA\Schema(
    schema: 'RecommendationSecondPatch',
    description: 'The notes of your second.',
    additionalProperties: false,
    example: ['notes' => 'Saw it myself, twice.'],
    properties: [
        new OA\Property(property: 'notes', type: ['string', 'null'], maxLength: 400, description: 'The new notes (at most 400 characters); null or empty clears them.', example: 'Saw it myself, twice.'),
    ]
)]
final class RecommendationSecondPatch
{
}
