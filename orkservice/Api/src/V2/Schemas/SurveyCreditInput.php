<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PUT /v2/surveys/{survey_id}/credit (W-19.2). Attributes only. The category is never an input: the survey's own
 * bonus-credit category is made (or reused) by the domain in the kingdom that owns the survey, or Amtgard-wide.
 */
#[OA\Schema(
    schema: 'SurveyCreditInput',
    description: 'The org whose bonus-credit switch to turn on.',
    required: ['grantor_type', 'grantor_id'],
    additionalProperties: false,
    example: ['grantor_type' => 'park', 'grantor_id' => 210],
    properties: [
        new OA\Property(property: 'grantor_type', type: 'string', enum: ['kingdom', 'park'], description: 'The kind of org that gives the credit.', example: 'park'),
        new OA\Property(property: 'grantor_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'That kingdom or park. The survey must reach it (its own org, a kingdom or park below it, or a kingdom an Amtgard-wide survey reaches).', example: 210),
    ]
)]
final class SurveyCreditInput
{
}
