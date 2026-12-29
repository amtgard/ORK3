<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/recommendations/{recommendation_id}/snooze. Attributes only. */
#[OA\Schema(
    schema: 'RecommendationSnoozeInput',
    description: 'Whose next reign the snooze waits for: a kingdom\'s Crown or a park\'s monarchy. Send one of the two, or neither for the recommended player\'s park.',
    additionalProperties: false,
    example: ['kingdom_id' => 3],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Snooze until this kingdom\'s Monarch or Regent changes: the recommended player\'s kingdom, or its parent kingdom when it is a principality.', example: 3),
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'Snooze until this park\'s Monarch or Regent changes: the recommended player\'s own park.', example: 7),
    ]
)]
final class RecommendationSnoozeInput
{
}
