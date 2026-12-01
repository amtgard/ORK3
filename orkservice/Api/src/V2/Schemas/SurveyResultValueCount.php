<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A value and its count. Attributes only. Every property is `authenticated`: the routes that return it are decided by
 * their policy (survey.results or survey.manage), so the tier only keeps the fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyResultValueCount',
    description: 'How many answers had one value.',
    properties: [
        new OA\Property(property: 'value', type: 'number', description: 'The value.', example: 4, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'count', type: 'integer', description: 'Answers with it.', example: 22, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResultValueCount
{
}
