<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/survey-questions/{survey_question_id}/moves (W-18.4). Attributes only. */
#[OA\Schema(
    schema: 'SurveyQuestionMove',
    description: 'Where to put the question: a page of the same survey and a place on it.',
    required: ['survey_page_id'],
    additionalProperties: false,
    example: ['survey_page_id' => 89, 'index' => 0],
    properties: [
        new OA\Property(property: 'survey_page_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The page to move the question to; it must belong to the question\'s own survey (422 otherwise). It may be the question\'s current page.', example: 89),
        new OA\Property(property: 'index', type: 'integer', minimum: 0, maximum: 1000, description: 'The 0-based place on the target page (0 is first). A number past the last question, or leaving it out, puts the question last.', example: 0),
    ]
)]
final class SurveyQuestionMove
{
}
