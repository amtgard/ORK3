<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Responses by consent level. Attributes only. Every property is `authenticated`: the routes that return it are
 * decided by their policy (survey.results or survey.manage), so the tier only keeps the fields from an anonymous
 * caller.
 */
#[OA\Schema(
    schema: 'SurveyConsentBreakdown',
    description: 'Responses of a survey view by the data the respondents chose to share.',
    properties: [
        new OA\Property(property: 'full', type: 'integer', description: 'Responses with full ORK data (identity included).', example: 80, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'partial', type: 'integer', description: 'Responses with partial data (kingdom and a years-played band).', example: 30, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'anonymous', type: 'integer', description: 'Anonymous responses.', example: 18, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyConsentBreakdown
{
}
