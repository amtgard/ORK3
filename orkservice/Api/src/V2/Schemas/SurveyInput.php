<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/surveys (W-18.1). Attributes only; a request schema (`additionalProperties: false`). */
#[OA\Schema(
    schema: 'SurveyInput',
    description: 'A new draft survey: who runs it and its title. Every other setting is changed afterwards with `PATCH /surveys/{survey_id}`.',
    required: ['scope_type', 'title'],
    additionalProperties: false,
    example: ['scope_type' => 'kingdom', 'scope_id' => 14, 'title' => 'Kingdom Feedback 2027'],
    properties: [
        new OA\Property(property: 'scope_type', type: 'string', enum: ['ork', 'kingdom', 'park'], description: 'Who runs the survey: all of Amtgard (`ork`), a kingdom or principality, or a park.', example: 'kingdom'),
        new OA\Property(property: 'scope_id', type: ['integer', 'null'], format: 'int64', minimum: 1, maximum: 4294967295, description: 'The kingdom or park that runs it. Required for `kingdom` and `park` (absent is 422, an unknown id is 404); send `null` or leave it out for `ork`.', example: 14),
        new OA\Property(property: 'title', type: 'string', minLength: 1, maxLength: 200, pattern: '[^ \t\r\n]', description: 'Survey title (not only spaces).', example: 'Kingdom Feedback 2027'),
    ]
)]
final class SurveyInput
{
}
