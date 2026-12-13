<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/survey-questions/{survey_question_id}/options/{option_role} (W-18.4). Attributes only. */
#[OA\Schema(
    schema: 'SurveyOptionsInput',
    description: 'The complete list of options of one role, in the order they should have.',
    required: ['options'],
    additionalProperties: false,
    example: ['options' => [['option_id' => 902, 'label' => 'Yes'], ['label' => 'Maybe']]],
    properties: [
        new OA\Property(property: 'options', type: 'array', minItems: 1, maxItems: 200, description: 'Every option of the role. An existing option left out is deleted (and any show-if condition waiting on it is cleared); the type\'s minimum count applies (a yes/no question keeps exactly two).', example: [['option_id' => 902, 'label' => 'Yes'], ['label' => 'Maybe']], items: new OA\Items(ref: '#/components/schemas/SurveyOptionInput')),
    ]
)]
final class SurveyOptionsInput
{
}
