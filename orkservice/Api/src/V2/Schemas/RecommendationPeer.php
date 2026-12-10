<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** An existing recommendation by someone else for the same player, award and rank (R-15). Attributes only. */
#[OA\Schema(
    schema: 'RecommendationPeer',
    description: 'A live recommendation another player already made for the same player, award and rank.',
    required: ['date_recommended', 'is_anonymous', 'recommended_by_persona'],
    properties: [
        new OA\Property(property: 'date_recommended', type: ['string', 'null'], format: 'date', description: 'Date it was made; null when unknown.', example: '2026-10-04', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_anonymous', type: 'boolean', description: 'True when the recommender asked to stay anonymous.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'recommended_by_persona', type: ['string', 'null'], description: 'Persona of the recommender; null when anonymous or unknown.', example: 'Alys of the Vale', x: ['ork-visibility' => 'public']),
    ]
)]
final class RecommendationPeer
{
}
