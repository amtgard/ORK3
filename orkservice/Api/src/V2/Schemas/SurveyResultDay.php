<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One day of a results view. Attributes only. Every property is `authenticated`: the routes that return it are decided
 * by their policy (survey.results or survey.manage), so the tier only keeps the fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyResultDay',
    description: 'Responses submitted on one day.',
    properties: [
        new OA\Property(property: 'day', type: 'string', format: 'date', description: 'The day.', example: '2026-11-10', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'count', type: 'integer', description: 'Responses that day.', example: 14, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResultDay
{
}
