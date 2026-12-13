<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/surveys/{survey_id}/responses/mine (W-19.1). Attributes only. */
#[OA\Schema(
    schema: 'SurveyResponseEditInput',
    description: 'The caller\'s new answers to a response they already sent. The consent first given stays.',
    required: ['answers_json'],
    additionalProperties: false,
    example: ['answers_json' => '{"301":903}'],
    properties: [
        new OA\Property(property: 'answers_json', type: 'string', minLength: 2, maxLength: 262144, description: 'The whole new set of answers, as `POST /surveys/{survey_id}/responses` takes them; it replaces every answer sent before.', example: '{"301":903}'),
    ]
)]
final class SurveyResponseEditInput
{
}
