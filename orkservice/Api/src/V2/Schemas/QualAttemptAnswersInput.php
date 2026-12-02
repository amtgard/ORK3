<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/qual-open-attempts/{qual_open_attempt_id}/answers (W-21). Attributes only. */
#[OA\Schema(
    schema: 'QualAttemptAnswersInput',
    description: 'Your answers to every question of an open attempt, once each.',
    required: ['answers'],
    additionalProperties: false,
    example: ['answers' => [['qual_question_id' => 88, 'qual_answer_ids' => [412]], ['qual_question_id' => 91, 'qual_answer_ids' => [430, 431]]]],
    properties: [
        new OA\Property(property: 'answers', type: 'array', minItems: 1, maxItems: 200, description: 'One entry per served question: every served question, and no other.', items: new OA\Items(ref: '#/components/schemas/QualQuestionAnswerInput')),
    ]
)]
final class QualAttemptAnswersInput
{
}
