<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A matrix row in a results aggregate. Attributes only. Every property is `authenticated`: the routes that return it
 * are decided by their policy (survey.results or survey.manage), so the tier only keeps the fields from an anonymous
 * caller.
 */
#[OA\Schema(
    schema: 'SurveyResultMatrixRow',
    description: 'The answers to one row of a matrix question.',
    properties: [
        new OA\Property(property: 'row_option_id', type: 'integer', format: 'int64', description: 'Row option id.', example: 903, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'label', type: 'string', description: 'Row text.', example: 'The feast', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'n', type: 'integer', description: 'Respondents who answered the row.', example: 100, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'counts', type: 'array', description: 'Count per column.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyResultCount'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'weighted_mean', type: ['number', 'null'], description: 'Mean of the column weights; null without weights.', example: 3.9, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'mean_n', type: ['integer', 'null'], description: 'Answers counted in that mean; null without weights.', example: 98, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResultMatrixRow
{
}
