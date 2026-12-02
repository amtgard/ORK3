<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/survey-pages/{survey_page_id}/questions (W-18.3). Attributes only. */
#[OA\Schema(
    schema: 'SurveyQuestionInput',
    description: 'A new question: its type, and optionally the question it goes after. The question starts with a placeholder prompt and the type\'s starter options and settings; change them with `PATCH /survey-questions/{survey_question_id}` and the options route.',
    required: ['type'],
    additionalProperties: false,
    example: ['type' => 'single', 'after_survey_question_id' => 301],
    properties: [
        new OA\Property(property: 'type', type: 'string', enum: ['single', 'multi', 'dropdown', 'yesno', 'rating', 'nps', 'matrix', 'ranking', 'pairwise', 'short_text', 'paragraph', 'number', 'date', 'section', 'image'], description: 'Question type (`/reference/survey-question-types`). `section` and `image` record no answer.', example: 'single'),
        new OA\Property(property: 'after_survey_question_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'Put the new question right after this one, which must be on the same page (422 otherwise); null or absent appends it to the end of the page.', example: 301),
    ]
)]
final class SurveyQuestionInput
{
}
