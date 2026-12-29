<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A date period. Attributes only. Every property is `authenticated`: the routes that return it are decided by their
 * policy (survey.results or survey.manage), so the tier only keeps the fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyResultPeriod',
    description: 'Answers to a date question falling in one month or year.',
    properties: [
        new OA\Property(property: 'period', type: 'string', description: 'The month (`YYYY-MM`) or year (`YYYY`).', example: '2026-03', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'label', type: 'string', description: 'Label.', example: 'Mar 2026', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'count', type: 'integer', description: 'Answers in the period.', example: 7, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResultPeriod
{
}
