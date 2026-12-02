<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/courts/{court_id}/mode (W-16.1). Attributes only. */
#[OA\Schema(
    schema: 'CourtModeInput',
    description: 'The court\'s planning mode.',
    required: ['mode'],
    additionalProperties: false,
    example: ['mode' => 'run'],
    properties: [
        new OA\Property(property: 'mode', type: 'string', enum: ['run', 'plan'], description: '`plan` to prepare the agenda ahead, `run` to record it as it happens.', example: 'run'),
    ]
)]
final class CourtModeInput
{
}
