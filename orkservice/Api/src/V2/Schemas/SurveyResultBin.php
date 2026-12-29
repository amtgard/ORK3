<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A number histogram bin. Attributes only. Every property is `authenticated`: the routes that return it are decided by
 * their policy (survey.results or survey.manage), so the tier only keeps the fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyResultBin',
    description: 'One histogram bin of a number question.',
    properties: [
        new OA\Property(property: 'from', type: 'number', description: 'Lower bound.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'to', type: 'number', description: 'Upper bound.', example: 9, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'label', type: 'string', description: 'Label.', example: '0–9', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'count', type: 'integer', description: 'Answers in the bin.', example: 12, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResultBin
{
}
