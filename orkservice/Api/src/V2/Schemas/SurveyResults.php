<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Survey results (SurveyReport::resultsFor with the Survey::resultsAccess lens). Attributes only. Every property is
 * `authenticated`: the routes that return it are decided by their policy (survey.results or survey.manage), so the
 * tier only keeps the fields from an anonymous caller. Aggregates carry no respondent identity (P2-26).
 */
#[OA\Schema(
    schema: 'SurveyResults',
    description: 'Charts and statistics of a survey\'s responses, through the lens the caller\'s access allows.',
    properties: [
        new OA\Property(property: 'survey_id', type: 'integer', format: 'int64', description: 'Survey id.', example: 41, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'access', type: 'string', description: '`manage` for a manager (every response, the free-text answers); `shared` for an officer one org level down reading a shared view (counts only, small groups suppressed).', example: 'manage', enum: ['manage', 'shared'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'lens', type: ['string', 'null'], description: 'For a shared view, whose players it covers: `park`, `kingdom` or `all`; null for a manager.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'summary', ref: '#/components/schemas/SurveyResultsSummary', description: 'Response counts and rates.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'questions', type: 'array', description: 'One entry per answerable question, in survey order.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyResultQuestion'), x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResults
{
}
