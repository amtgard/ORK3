<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/courts/{court_id}/lines/{line_id}/status (W-16.2). Attributes only. `staged` and `given` are not values here. */
#[OA\Schema(
    schema: 'CourtLineStatusInput',
    description: 'A court line\'s status. A line is staged through the stage route and becomes given only when the court is finalized.',
    required: ['status'],
    additionalProperties: false,
    example: ['status' => 'announced'],
    properties: [
        new OA\Property(property: 'status', type: 'string', enum: ['planned', 'announced', 'cancelled'], description: '`planned` and `announced` are the two planning states; `cancelled` takes the line off the agenda without deleting it.', example: 'announced'),
    ]
)]
final class CourtLineStatusInput
{
}
