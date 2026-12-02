<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/recommendations/batches. Attributes only. */
#[OA\Schema(
    schema: 'RecommendationBatchInput',
    description: 'One triage action applied to many recommendations of one kingdom or park, as on the Recommendations Manager.',
    required: ['action', 'recommendation_ids'],
    additionalProperties: false,
    example: ['kingdom_id' => 3, 'action' => 'snooze', 'recommendation_ids' => [40211, 40212]],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The kingdom whose recommendations you manage. Send it, `park_id`, or both (the park must lie in the kingdom).', example: 3),
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The park whose recommendations you manage.', example: 7),
        new OA\Property(
            property: 'action',
            type: 'string',
            enum: ['dismiss', 'restore', 'snooze', 'unsnooze', 'pass_to_local', 'unpass_to_local', 'hide', 'unhide'],
            description: '`dismiss` (never as granted), `restore` a dismissed one, `snooze` until the scope\'s next reign (the park\'s, or the kingdom\'s Crown), `unsnooze`, `pass_to_local` or `unpass_to_local` (kingdom officers), `hide` (Monarchy Only at your level) or `unhide`.',
            example: 'snooze'
        ),
        new OA\Property(property: 'recommendation_ids', type: 'array', minItems: 1, maxItems: 1000, uniqueItems: true, description: 'The recommendations (1 to 1000, no repeats).', items: new OA\Items(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295), example: [40211, 40212]),
    ]
)]
final class RecommendationBatchInput
{
}
