<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/surveys/{survey_id}/responses (W-19.1). Attributes only. The respondent is always the caller. */
#[OA\Schema(
    schema: 'SurveyResponseInput',
    description: 'The caller\'s answers and how much of their ORK data the response may carry.',
    required: ['answers_json', 'consent'],
    additionalProperties: false,
    example: ['answers_json' => '{"301":902,"302":"More parking"}', 'consent' => 'partial', 'duration_seconds' => 240, 'credit_notice_acknowledged' => false],
    properties: [
        new OA\Property(property: 'answers_json', type: 'string', minLength: 2, maxLength: 262144, description: 'The answers as a JSON object text keyed by `survey_question_id`. A choice question takes an option id (or `{"option_id": id, "other": "text"}` for an "other" option), a multi-choice a list of them, a matrix an object of row option id to column option id, text a string, a number or rating a number, a date `YYYY-MM-DD`, a ranking a list of option ids in order. Keys must be the survey\'s question ids; answers to questions hidden by a condition are dropped.', example: '{"301":902}'),
        new OA\Property(property: 'consent', type: 'string', enum: ['full', 'partial', 'anonymous'], description: 'The data-gate choice. `full` links the response to the caller\'s ORK record; `partial` keeps only their kingdom and a years-played band; `anonymous` keeps neither. With the survey\'s data gate off every response is stored `anonymous`. The response says what was stored.', example: 'partial'),
        new OA\Property(property: 'duration_seconds', type: 'integer', minimum: 0, maximum: 2592000, default: 0, description: 'How long the caller took, by the client\'s clock; stored only with `full` consent.', example: 240),
        new OA\Property(property: 'credit_notice_acknowledged', type: 'boolean', default: false, description: 'The client showed the caller the bonus-credit line on the data gate before they chose. A bonus credit is given only for a `full` response with this set; it is never kept on a partial or anonymous response.', example: false),
    ]
)]
final class SurveyResponseInput
{
}
