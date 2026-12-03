<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/surveys/{survey_id}/draft (W-19.1). Attributes only. */
#[OA\Schema(
    schema: 'SurveyDraftInput',
    description: 'The caller\'s unsent answers to save for later.',
    required: ['answers_json'],
    additionalProperties: false,
    example: ['answers_json' => '{"301":902,"302":"More parking"}', 'page_index' => 1, 'editing' => false],
    properties: [
        new OA\Property(property: 'answers_json', type: 'string', minLength: 2, maxLength: 262144, description: 'The answers so far as a JSON object text keyed by `survey_question_id`, each value in the shape `POST /surveys/{survey_id}/responses` takes. Keys must be the survey\'s question ids. Stored as sent; checked only on submit.', example: '{"301":902}'),
        new OA\Property(property: 'page_index', type: 'integer', minimum: 0, maximum: 65535, default: 0, description: 'The page the respondent is on (0-based), to resume there.', example: 1),
        new OA\Property(property: 'editing', type: 'boolean', default: false, description: 'True when the caller is changing a response they already sent (see `PUT /surveys/{survey_id}/responses/mine`). After a submission, a save without it is dropped (`saved` false), so a late autosave of the first attempt never comes back as an edit in progress.', example: false),
    ]
)]
final class SurveyDraftInput
{
}
