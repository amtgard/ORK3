<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/surveys/{survey_id}/status (W-18.1). Attributes only. */
#[OA\Schema(
    schema: 'SurveyStatusInput',
    description: 'The status to move the survey to.',
    required: ['status'],
    additionalProperties: false,
    example: ['status' => 'open'],
    properties: [
        new OA\Property(property: 'status', type: 'string', enum: ['open', 'closed', 'archived'], description: 'The new status. A draft goes to `open` (after the definition check) or `archived`; an open survey to `closed` or `archived`; a closed survey to `open` or `archived`; an archived survey only to `open`. A survey never goes back to `draft`.', example: 'open'),
    ]
)]
final class SurveyStatusInput
{
}
