<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardRetention',
    description: 'Conversion and retention of a mature cohort of new players (first sign-in before `cutoff`, followed to `ref_end`). Percentages have one decimal; values are null when the cohort is empty.',
    required: ['cutoff', 'ref_end', 'cohort', 'mean_signins', 'median_signins', 'pct_one_and_done', 'pct_ge2_visits', 'pct_realjoin', 'pct_ge6_visits', 'real_joiners', 'active_1yr', 'active_2yr', 'mean_active_months', 'mean_tenure_months', 'median_active_months', 'median_tenure_months'],
    properties: [
        new OA\Property(property: 'cutoff', type: 'string', format: 'date', description: 'Players whose first sign-in is before this date form the cohort.', example: '2024-12-01', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'ref_end', type: 'string', format: 'date', description: 'Activity is counted up to this date.', example: '2026-12-01', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'cohort', type: 'integer', description: 'Players in the cohort.', example: 5120, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'mean_signins', type: ['number', 'null'], description: 'Mean sign-in days per player.', example: 9.4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'median_signins', type: ['number', 'null'], description: 'Median sign-in days per player.', example: 3.0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'pct_one_and_done', type: ['number', 'null'], description: 'Percent who signed in on one day only.', example: 41.2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'pct_ge2_visits', type: ['number', 'null'], description: 'Percent with two or more sign-in days.', example: 58.8, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'pct_realjoin', type: ['number', 'null'], description: 'Percent with four or more sign-in days.', example: 37.1, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'pct_ge6_visits', type: ['number', 'null'], description: 'Percent with six or more sign-in days.', example: 30.4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'real_joiners', type: 'integer', description: 'Players with three or more sign-in days.', example: 2210, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active_1yr', type: ['number', 'null'], description: 'Percent of them still active after a year.', example: 44.0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active_2yr', type: ['number', 'null'], description: 'Percent of them still active after two years.', example: 29.5, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'mean_active_months', type: ['number', 'null'], description: 'Their mean months with a sign-in.', example: 11.2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'mean_tenure_months', type: ['number', 'null'], description: 'Their mean months from first to last sign-in.', example: 19.8, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'median_active_months', type: ['number', 'null'], description: 'Their median months with a sign-in.', example: 7.0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'median_tenure_months', type: ['number', 'null'], description: 'Their median months from first to last sign-in.', example: 14.1, x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardRetention
{
}
