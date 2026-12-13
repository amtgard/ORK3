<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Pairwise matchup plan (SurveyTypes::pairwisePlan). Attributes only. Every property is `authenticated`: the routes
 * that return it are decided by their policy (survey.manage, survey.create or a signed-in caller), so the tier only
 * keeps the fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyPairwisePlan',
    description: 'The matchup plan of a pairwise question: how many pairs exist and the progress tiers a respondent is encouraged to reach.',
    properties: [
        new OA\Property(property: 'possible', type: 'integer', description: 'Number of distinct pairs.', example: 45, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'small', type: 'boolean', description: 'True when every pair is asked (few options).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'band_pcts', type: 'array', description: 'Encouragement tiers as percentages of the pairs.', example: [30, 40, 50, 60], maxItems: 10, items: new OA\Items(type: 'number'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'tiers', type: 'array', description: 'The same tiers as matchup counts.', example: [14, 18, 23, 27], maxItems: 10, items: new OA\Items(type: 'integer'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'gate', type: 'integer', description: 'Matchups a respondent must judge when the question is required.', example: 14, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyPairwisePlan
{
}
