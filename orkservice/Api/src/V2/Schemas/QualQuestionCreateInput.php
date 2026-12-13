<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/kingdoms/{kingdom_id}/qual-tests/{type}/questions (W-20): a QualQuestionInput plus the version the question joins.
 * Attributes only. The kingdom and test type come from the path, the author is the caller, and a question starts `active`.
 */
#[OA\Schema(
    schema: 'QualQuestionCreateInput',
    description: 'A new question for a kingdom\'s test: its text, whether one or several answers are right, its answer options, and optionally the version it joins.',
    required: ['question_text', 'answers'],
    additionalProperties: false,
    example: ['question_text' => 'Who may measure a weapon first?', 'answer_mode' => 'single', 'answers' => [['answer_text' => 'A Reeve', 'is_correct' => true], ['answer_text' => 'A bystander', 'is_correct' => false]]],
    properties: [
        new OA\Property(property: 'question_text', type: 'string', minLength: 1, maxLength: 2000, pattern: '[^ \t\r\n]', description: 'The question as asked (not only spaces).', example: 'Who may measure a weapon first?'),
        new OA\Property(property: 'answer_mode', type: 'string', enum: ['single', 'multi'], default: 'single', description: '`single`: exactly one option is correct. `multi`: several are, and a player must pick them all.', example: 'single'),
        new OA\Property(property: 'answers', type: 'array', minItems: 2, maxItems: 10, description: 'The options, in the order given. At least two, at least one correct (exactly one for `single`), and no two with the same text.', items: new OA\Items(ref: '#/components/schemas/QualAnswerInput'), example: [['answer_text' => 'A Reeve', 'is_correct' => true], ['answer_text' => 'A bystander', 'is_correct' => false]]),
        new OA\Property(property: 'qual_set_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The version of this kingdom\'s test the question joins. Omit it for the version being built (the draft, else the live one). A version that is not this test\'s is 422; a retired version is 409.', example: 41),
    ]
)]
final class QualQuestionCreateInput
{
}
