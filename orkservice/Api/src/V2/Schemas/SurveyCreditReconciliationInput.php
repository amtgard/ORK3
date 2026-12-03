<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/surveys/{survey_id}/credit/reconciliations (W-19.2). Attributes only. */
#[OA\Schema(
    schema: 'SurveyCreditReconciliationInput',
    description: 'The org the caller acts for, when they do not manage the survey. Send both properties or neither.',
    additionalProperties: false,
    example: ['grantor_type' => 'park', 'grantor_id' => 210],
    properties: [
        new OA\Property(property: 'grantor_type', type: 'string', enum: ['kingdom', 'park'], description: 'The kind of org the caller acts for.', example: 'park'),
        new OA\Property(property: 'grantor_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'That kingdom or park.', example: 210),
    ]
)]
final class SurveyCreditReconciliationInput
{
}
