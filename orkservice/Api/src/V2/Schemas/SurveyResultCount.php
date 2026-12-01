<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One option's count in a results aggregate. Attributes only. Every property is `authenticated`: the routes that
 * return it are decided by their policy (survey.results or survey.manage), so the tier only keeps the fields from an
 * anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyResultCount',
    description: 'How many answers chose one option.',
    properties: [
        new OA\Property(property: 'option_id', type: 'integer', format: 'int64', description: 'Option id.', example: 902, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'label', type: 'string', description: 'Option text.', example: 'Very well', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'count', type: 'integer', description: 'Answers choosing it.', example: 40, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'pct', type: ['number', 'null'], description: 'Percentage of the respondents; null when nobody answered.', example: 33.3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'is_other', type: 'boolean', description: 'An "Other (please specify)" choice.', example: false, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResultCount
{
}
