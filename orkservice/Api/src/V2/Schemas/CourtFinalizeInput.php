<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/courts/{court_id}/finalize (W-17.3, P3-40). Attributes only. A request schema: `additionalProperties: false`, an example, validator keywords only. */
#[OA\Schema(
    schema: 'CourtFinalizeInput',
    description: 'How to finalize a court. The body may be left out: nothing is skipped.',
    additionalProperties: false,
    example: ['skip_remaining' => false],
    properties: [
        new OA\Property(property: 'skip_remaining', type: 'boolean', default: false, description: 'Cancel every line still `planned` or `announced` first (they were not given at this court). Left out or false, those lines stay as they are on the completed court.', example: false),
    ]
)]
final class CourtFinalizeInput
{
}
