<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A cluster of recommendations for the same player, award and rank (R-15, the Recommendations Manager's row).
 * Attributes only. Only recommendations the caller may see are members; the summary fields are computed from them.
 */
#[OA\Schema(
    schema: 'RecommendationGroup',
    description: 'All visible recommendations of one player for one award at one rank, with a summary.',
    required: [
        'player_id', 'persona', 'park_id', 'kingdom_award_id', 'award_name', 'rank', 'is_ladder', 'already_has',
        'covered_by_master', 'current_rank', 'is_retired', 'is_legend', 'oldest_date', 'oldest_age_days', 'support_count',
        'passed_to_local', 'monarchy_only', 'is_dismissed', 'dismissed_at', 'recommendation_ids', 'members',
    ],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Id of the recommended player.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona of the recommended player.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park id of the recommended player; null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_award_id', type: ['integer', 'null'], format: 'int64', description: 'The kingdom\'s award definition id; null when none.', example: 512, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'award_name', type: ['string', 'null'], description: 'Award name as the kingdom calls it.', example: 'Order of the Rose', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'rank', type: ['integer', 'null'], description: 'Recommended rank; null when no rank is set.', example: 4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_ladder', type: 'boolean', description: 'True when the award is a ladder (ranked) award.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'already_has', type: 'boolean', description: 'True when the player already holds the award at or above this rank.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'covered_by_master', type: 'boolean', description: 'True when already_has comes from a Master peerage that covers the ladder.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'current_rank', type: ['integer', 'null'], description: 'The rank the player holds when already_has is true; null otherwise.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_retired', type: 'boolean', description: 'True when the recommended player is inactive.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_legend', type: 'boolean', description: 'True when the recommended player is a Legend (In Memoriam).', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'oldest_date', type: ['string', 'null'], format: 'date', description: 'Date of the oldest member recommendation; null when unknown.', example: '2026-06-01', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'oldest_age_days', type: 'integer', description: 'Age of the oldest member recommendation, in days.', example: 183, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'support_count', type: 'integer', description: 'Distinct supporters beyond the first named recommender (other recommenders and seconders).', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'passed_to_local', type: 'boolean', description: 'True when every member was passed down to the local park.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'monarchy_only', type: 'string', enum: ['public', 'park', 'kingdom'], description: 'The most restricted visibility level among the members.', example: 'public', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_dismissed', type: 'boolean', description: 'True when every member was dismissed (only listed when dismissed recommendations were asked for).', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'dismissed_at', type: ['string', 'null'], format: 'date-time', description: 'Latest dismissal time of a dismissed group; null when live.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_snoozed', type: 'boolean', description: 'True while every member is snoozed by the current Monarch and Regent. Officer or admin only.', example: false, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'recommendation_ids', type: 'array', items: new OA\Items(type: 'integer', format: 'int64'), description: 'Ids of the member recommendations.', example: [40211, 40388], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'members', type: 'array', items: new OA\Items(ref: '#/components/schemas/Recommendation'), description: 'The member recommendations.', x: ['ork-visibility' => 'public']),
    ]
)]
final class RecommendationGroup
{
}
