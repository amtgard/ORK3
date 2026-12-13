<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The answer of POST /v2/recommendations/batches. Attributes only. Officer-only route (court.scope), so every field is public to its caller. */
#[OA\Schema(
    schema: 'RecommendationBatchResult',
    description: 'The outcome of a recommendation batch: each recommendation is handled on its own, so some may fail while the rest succeed.',
    required: ['action', 'ok', 'failed', 'results'],
    properties: [
        new OA\Property(property: 'action', type: 'string', description: 'The action that was applied.', example: 'snooze', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'ok', type: 'integer', description: 'How many recommendations the action was applied to.', example: 2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'failed', type: 'integer', description: 'How many were refused.', example: 0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'results', type: 'array', description: 'One outcome per recommendation, in the order sent.', items: new OA\Items(ref: '#/components/schemas/RecommendationBatchResultItem'), x: ['ork-visibility' => 'public']),
    ]
)]
final class RecommendationBatchResult
{
}
