<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The options picked for one served question (W-21): one element of a submission, and the body of an answer check. Attributes only. */
#[OA\Schema(
    schema: 'QualQuestionAnswerInput',
    description: 'The options you pick for one question of your open attempt.',
    required: ['qual_question_id', 'qual_answer_ids'],
    additionalProperties: false,
    example: ['qual_question_id' => 88, 'qual_answer_ids' => [412]],
    properties: [
        new OA\Property(property: 'qual_question_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'A question served in this attempt.', example: 88),
        new OA\Property(property: 'qual_answer_ids', type: 'array', minItems: 1, maxItems: 50, uniqueItems: true, description: 'The options you pick, by id, from that question\'s served options: exactly one for a `single` question, one or more for `multi`.', items: new OA\Items(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295), example: [412]),
    ]
)]
final class QualQuestionAnswerInput
{
}
