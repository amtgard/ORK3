<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/courts/{court_id}/status (W-16.1). Attributes only. `complete` is not a value: only finalizing completes a court. */
#[OA\Schema(
    schema: 'CourtStatusInput',
    description: 'The court\'s workflow status. A court is completed only by finalizing it.',
    required: ['status'],
    additionalProperties: false,
    example: ['status' => 'published', 'mode' => 'plan'],
    properties: [
        new OA\Property(property: 'status', type: 'string', enum: ['draft', 'published'], description: '`published` makes the court live for the managers who run it; `draft` returns it to planning.', example: 'published'),
        new OA\Property(property: 'mode', type: 'string', enum: ['run', 'plan'], description: 'Planning mode to set when publishing; without it the court keeps its current mode. Ignored when returning a court to draft.', example: 'plan'),
    ]
)]
final class CourtStatusInput
{
}
