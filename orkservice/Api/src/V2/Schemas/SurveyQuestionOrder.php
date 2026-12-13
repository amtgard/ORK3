<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/survey-pages/{survey_page_id}/questions/order (W-18.3). Attributes only. */
#[OA\Schema(
    schema: 'SurveyQuestionOrder',
    description: 'The page\'s questions in their new order: every question on the page, each once.',
    required: ['survey_question_ids'],
    additionalProperties: false,
    example: ['survey_question_ids' => [302, 301]],
    properties: [
        new OA\Property(property: 'survey_question_ids', type: 'array', minItems: 1, maxItems: 1000, uniqueItems: true, description: 'The `survey_question_id` of every question on the page in the order they should have. A question left out, repeated or on another page is 422.', example: [302, 301], items: new OA\Items(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295)),
    ]
)]
final class SurveyQuestionOrder
{
}
