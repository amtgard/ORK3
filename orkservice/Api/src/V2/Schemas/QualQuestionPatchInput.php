<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/qual-questions/{qual_question_id} (W-20). Attributes only. No `required` list: an absent property
 * is left alone. The question's kingdom, test type and status never change here (status has its own route).
 */
#[OA\Schema(
    schema: 'QualQuestionPatchInput',
    description: 'Changes to a question. Only the properties you send change. Sending `answers` replaces the whole option list.',
    additionalProperties: false,
    example: ['question_text' => 'Who may measure a weapon first at a park day?'],
    properties: [
        new OA\Property(property: 'question_text', type: 'string', minLength: 1, maxLength: 2000, pattern: '[^ \t\r\n]', description: 'The question as asked (not only spaces).', example: 'Who may measure a weapon first?'),
        new OA\Property(property: 'answer_mode', type: 'string', enum: ['single', 'multi'], description: '`single` or `multi`. The merged question must still fit the mode: `single` has exactly one correct option.', example: 'single'),
        new OA\Property(property: 'answers', type: 'array', minItems: 2, maxItems: 10, description: 'The complete new option list; the old options are replaced. At least two, at least one correct (exactly one for `single`), and no two with the same text.', items: new OA\Items(ref: '#/components/schemas/QualAnswerInput'), example: [['answer_text' => 'A Reeve', 'is_correct' => true], ['answer_text' => 'A bystander', 'is_correct' => false]]),
    ]
)]
final class QualQuestionPatchInput
{
}
