<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PATCH /v2/kingdoms/{kingdom_id}/qual-tests/{type}/questions/status (W-20). Attributes only. */
#[OA\Schema(
    schema: 'QualQuestionStatusInput',
    description: 'A status to give to a set of the kingdom\'s questions.',
    required: ['qual_question_ids', 'status'],
    additionalProperties: false,
    example: ['qual_question_ids' => [12, 13], 'status' => 'archived'],
    properties: [
        new OA\Property(property: 'qual_question_ids', type: 'array', minItems: 1, maxItems: 200, uniqueItems: true, description: 'The questions to change, each from this kingdom\'s question bank for this test. If any is not, nothing changes (422).', items: new OA\Items(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295), example: [12, 13]),
        new OA\Property(property: 'status', type: 'string', enum: ['active', 'archived'], description: 'Active questions can be drawn; archived ones cannot, in any version.', example: 'archived'),
    ]
)]
final class QualQuestionStatusInput
{
}
