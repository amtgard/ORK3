<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * An option of a ranking (mean rank, Borda score) or pairwise question (record, Bradley-Terry strength, rank).
 * Attributes only. Every property is `authenticated`: the routes that return it are decided by their policy
 * (survey.results or survey.manage), so the tier only keeps the fields from an anonymous caller. Keys of the other
 * type are null.
 */
#[OA\Schema(
    schema: 'SurveyResultOptionStat',
    description: 'One option\'s standing in a ranking or pairwise question.',
    properties: [
        new OA\Property(property: 'option_id', type: 'integer', format: 'int64', description: 'Option id.', example: 902, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'label', type: 'string', description: 'Option text.', example: 'Archery', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'n', type: ['integer', 'null'], description: 'ranking: respondents who ranked it.', example: 80, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'mean_rank', type: ['number', 'null'], description: 'ranking: mean rank (1 is best).', example: 2.1, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'first_count', type: ['integer', 'null'], description: 'ranking: times ranked first.', example: 30, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'score', type: ['number', 'null'], description: 'ranking: Borda points.', example: 310, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'appearances', type: ['integer', 'null'], description: 'pairwise: matchups it appeared in.', example: 120, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'wins', type: ['integer', 'null'], description: 'pairwise: matchups won.', example: 70, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'ties', type: ['integer', 'null'], description: 'pairwise: matchups tied.', example: 10, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'losses', type: ['integer', 'null'], description: 'pairwise: matchups lost.', example: 40, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'points', type: ['number', 'null'], description: 'pairwise: wins plus half the ties.', example: 75, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'win_pct', type: ['number', 'null'], description: 'pairwise: points per appearance, in percent.', example: 62.5, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'strength', type: ['number', 'null'], description: 'pairwise: fitted chance of beating a typical option.', example: 0.71, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rank', type: ['integer', 'null'], description: 'pairwise: competition rank by strength; null when unranked.', example: 1, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'too_few', type: ['boolean', 'null'], description: 'pairwise: too few matchups to rank.', example: null, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResultOptionStat
{
}
