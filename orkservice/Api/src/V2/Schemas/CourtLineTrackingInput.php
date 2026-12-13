<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/courts/{court_id}/lines/{line_id}/tracking/{kind} (W-16.3). Attributes only. */
#[OA\Schema(
    schema: 'CourtLineTrackingInput',
    description: 'How far the scroll or the regalia for a line has got.',
    required: ['status'],
    additionalProperties: false,
    example: ['status' => 2],
    properties: [
        new OA\Property(property: 'status', type: 'integer', enum: [0, 1, 2], description: '0 not started, 1 in progress, 2 done. The value is set exactly as given, so a retry is safe.', example: 2),
    ]
)]
final class CourtLineTrackingInput
{
}
