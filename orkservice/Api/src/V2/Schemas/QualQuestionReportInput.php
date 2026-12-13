<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/qual-questions/{qual_question_id}/reports (W-21). Attributes only. */
#[OA\Schema(
    schema: 'QualQuestionReportInput',
    description: 'What is wrong with a question you were asked.',
    required: ['reason'],
    additionalProperties: false,
    example: ['reason' => 'outdated', 'comment' => 'The current rules changed this.'],
    properties: [
        new OA\Property(property: 'reason', type: 'string', enum: ['wording', 'correct', 'outdated', 'other'], description: '`wording`: unclear; `correct`: the marked answer is wrong; `outdated`: the rules changed; `other`: say what in `comment`.', example: 'outdated'),
        new OA\Property(property: 'comment', type: 'string', maxLength: 500, description: 'Your own words. Required (not blank) when `reason` is `other`.', example: 'The current rules changed this.'),
    ]
)]
final class QualQuestionReportInput
{
}
