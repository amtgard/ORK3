<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One answer in a response row (SurveyReport::displayAnswer). Attributes only. Every property is `authenticated`: the
 * routes that return it are decided by their policy (survey.results or survey.manage), so the tier only keeps the
 * fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyResponseAnswer',
    description: 'One answer of a response, as display text.',
    properties: [
        new OA\Property(property: 'survey_question_id', type: 'integer', format: 'int64', description: 'Question id.', example: 301, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'answer', type: 'string', description: 'The answer as display text.', example: 'Very well', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResponseAnswer
{
}
