<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The caller's own sent answers, while they may change them (W-19.1, CO-1). Attributes only. Every property is
 * `authenticated`: the route needs a signed-in caller and finds the response by the caller alone.
 */
#[OA\Schema(
    schema: 'SurveyMyResponse',
    description: 'The answers the caller sent, to prefill a change.',
    properties: [
        new OA\Property(property: 'survey_id', type: 'integer', format: 'int64', description: 'Survey id.', example: 41, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'consent', type: 'string', enum: ['full', 'partial', 'anonymous'], description: 'The consent stored with the response; a change keeps it.', example: 'anonymous', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'answers_json', type: 'string', description: 'The answers as sent, as a JSON object text keyed by `survey_question_id` (answers to questions a condition hid are not kept).', example: '{"301":902}', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyMyResponse
{
}
