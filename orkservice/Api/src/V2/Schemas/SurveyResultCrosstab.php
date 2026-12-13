<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A cross-tab (SurveyReport::crosstabGroups, complementary suppression applied). Attributes only. Every property is
 * `authenticated`: the routes that return it are decided by their policy (survey.results or survey.manage), so the
 * tier only keeps the fields from an anonymous caller. Aggregates carry no respondent identity (P2-26).
 */
#[OA\Schema(
    schema: 'SurveyResultCrosstab',
    description: 'A question\'s results split by the answer to a single-choice question.',
    properties: [
        new OA\Property(property: 'survey_question_id', type: 'integer', format: 'int64', description: 'The question the split is by.', example: 301, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'prompt', type: 'string', description: 'Its text.', example: 'Which park are you from?', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'groups', type: 'array', description: 'One group per option of that question, in option order.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyResultCrosstabGroup'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResultCrosstab
{
}
