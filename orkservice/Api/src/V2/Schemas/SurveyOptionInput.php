<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One entry of the list in PUT /v2/survey-questions/{survey_question_id}/options/{option_role} (W-18.4). Attributes only. */
#[OA\Schema(
    schema: 'SurveyOptionInput',
    description: 'One option of a survey question: an existing one (with its `option_id`) or a new one (without).',
    required: ['label'],
    additionalProperties: false,
    example: ['option_id' => 902, 'label' => 'Yes', 'is_other' => false],
    properties: [
        new OA\Property(property: 'option_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'Keep this existing option of the question and role (so answers stay attached); null or absent makes a new option. An id that is not an option of this question and role is 422.', example: 902),
        new OA\Property(property: 'label', type: 'string', minLength: 1, maxLength: 255, pattern: '[^ \t\r\n]', description: 'The option text (not only spaces).', example: 'Yes'),
        new OA\Property(property: 'value_num', type: ['number', 'null'], description: 'A matrix column\'s numeric value, used for weighted means; null for none.', example: null),
        new OA\Property(property: 'is_other', type: 'boolean', default: false, description: '"Other (please specify)": the respondent fills a write-in. Not on yes/no or pairwise questions.', example: false),
        new OA\Property(property: 'is_exclusive', type: 'boolean', default: false, description: 'A multi-choice option that cannot be combined with any other ("Prefer not to answer").', example: false),
    ]
)]
final class SurveyOptionInput
{
}
