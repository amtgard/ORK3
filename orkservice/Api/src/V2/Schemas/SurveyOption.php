<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One survey question option. Attributes only. Every property is `authenticated`: the routes that return it are
 * decided by their policy (survey.manage, survey.create or a signed-in caller), so the tier only keeps the fields from
 * an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyOption',
    description: 'One option of a survey question: a choice, or a row or column of a matrix.',
    properties: [
        new OA\Property(property: 'option_id', type: 'integer', format: 'int64', description: 'Option id.', example: 902, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'role', type: 'string', description: '`choice`, or `row` / `column` of a matrix.', example: 'choice', enum: ['choice', 'row', 'column'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'label', type: 'string', description: 'Option text.', example: 'Very well', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'value_num', type: ['number', 'null'], description: 'Numeric weight of a matrix column, used for row means; null when none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'is_other', type: 'boolean', description: 'An "Other (please specify)" choice with a write-in.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'is_exclusive', type: 'boolean', description: 'Selecting it clears the other choices of a multi-select ("None of these").', example: false, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyOption
{
}
