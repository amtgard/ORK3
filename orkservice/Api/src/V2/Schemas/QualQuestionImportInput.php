<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/kingdoms/{kingdom_id}/qual-tests/{type}/questions/imports (W-20). Attributes only. */
#[OA\Schema(
    schema: 'QualQuestionImportInput',
    description: 'Up to 200 new questions for a kingdom\'s test, and optionally the version they join.',
    required: ['questions'],
    additionalProperties: false,
    example: ['questions' => [['question_text' => 'Who may measure a weapon first?', 'answers' => [['answer_text' => 'A Reeve', 'is_correct' => true], ['answer_text' => 'A bystander', 'is_correct' => false]]]]],
    properties: [
        new OA\Property(property: 'questions', type: 'array', minItems: 1, maxItems: 200, description: 'The questions, in order. An invalid one is rejected by its position and the others still import.', items: new OA\Items(ref: '#/components/schemas/QualQuestionInput')),
        new OA\Property(property: 'qual_set_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The version of this kingdom\'s test the questions join. Omit it for the version being built (the draft, else the live one). A version that is not this test\'s is 422; a retired version is 409.', example: 41),
    ]
)]
final class QualQuestionImportInput
{
}
