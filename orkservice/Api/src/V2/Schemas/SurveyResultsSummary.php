<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The summary of a survey results view. Attributes only. Every property is `authenticated`: the routes that return it
 * are decided by their policy (survey.results or survey.manage), so the tier only keeps the fields from an anonymous
 * caller. Under a narrowing filter below the minimum cell size the view is suppressed and only its size is given.
 */
#[OA\Schema(
    schema: 'SurveyResultsSummary',
    description: 'Response counts and rates of a survey view.',
    properties: [
        new OA\Property(property: 'responses', type: 'integer', description: 'Responses in the view.', example: 128, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'starts', type: ['integer', 'null'], description: 'Players who opened the runner; null in a shared kingdom or park view.', example: 160, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'completion', type: ['number', 'null'], description: 'Responses divided by starts (0 to 1); null under a filter or when it would mislead.', example: 0.8, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'median_duration', type: ['integer', 'null'], description: 'Median time to answer in seconds, from full-consent responses; null when suppressed or none.', example: 240, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'consent_breakdown', description: 'Responses by consent; null when suppressed.', oneOf: [new OA\Schema(ref: '#/components/schemas/SurveyConsentBreakdown'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'excluded_anonymous', type: ['integer', 'null'], description: 'Responses a kingdom filter leaves out because they carry no kingdom; null in a shared kingdom or park view.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'by_day', type: 'array', description: 'Responses per submission day; empty when suppressed or in a shared view.', example: [], maxItems: 5000, items: new OA\Items(ref: '#/components/schemas/SurveyResultDay'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'audience', type: ['integer', 'null'], description: 'Players currently eligible to answer; null under a filter or in a shared kingdom or park view.', example: 900, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'response_rate', type: ['number', 'null'], description: 'Responses divided by the audience (0 to 1); null when the audience is.', example: 0.142, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'suppressed', type: 'boolean', description: 'True when a narrowed view holds fewer responses than the minimum cell: its aggregates are withheld.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'min_cell', type: 'integer', description: 'Smallest group the results show.', example: 5, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'narrowing', type: 'boolean', description: 'True when a filter narrows the view (shared views always are).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'partial_cell_rule', type: 'boolean', description: 'True when a kingdom filter leaves out partial-consent responses from kingdoms with fewer than the minimum cell of them.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'held', type: 'boolean', description: 'For an ongoing shared view: responses match but fewer than the minimum cell have arrived, so nothing is shown yet.', example: false, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResultsSummary
{
}
