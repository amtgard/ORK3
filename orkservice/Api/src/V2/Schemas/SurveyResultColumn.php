<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A matrix column in a results aggregate. Attributes only. Every property is `authenticated`: the routes that return
 * it are decided by their policy (survey.results or survey.manage), so the tier only keeps the fields from an
 * anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyResultColumn',
    description: 'A column of a matrix question.',
    properties: [
        new OA\Property(property: 'option_id', type: 'integer', format: 'int64', description: 'Column option id.', example: 905, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'label', type: 'string', description: 'Column text.', example: 'Agree', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'value_num', type: ['number', 'null'], description: 'Numeric weight used for row means; null when none.', example: 4, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResultColumn
{
}
