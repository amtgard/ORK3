<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The outcome for one recommendation of a batch. Attributes only. */
#[OA\Schema(
    schema: 'RecommendationBatchResultItem',
    description: 'The outcome for one recommendation of a batch.',
    required: ['recommendation_id', 'ok', 'code', 'detail'],
    properties: [
        new OA\Property(property: 'recommendation_id', type: 'integer', format: 'int64', description: 'The recommendation.', example: 40211, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'ok', type: 'boolean', description: 'True when the action was applied.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'code', type: ['string', 'null'], description: 'Why it was refused, as the single operation would answer: `not_found` (unknown, outside the batch\'s kingdom or park, not live, or not visible to you), `forbidden`, `conflict`, `validation_failed`, `busy` or `internal_error`; null when applied.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'detail', type: ['string', 'null'], description: 'A human-readable reason for a refusal; null when applied.', example: null, x: ['ork-visibility' => 'public']),
    ]
)]
final class RecommendationBatchResultItem
{
}
