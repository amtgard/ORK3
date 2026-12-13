<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One award recommendation (R-15). Attributes only. Who may see a recommendation at all is decided before the
 * Presenter runs (RecommendationVisibility for Monarchy Only rows, the kingdom's AwardRecsPublic setting for the
 * route), so the fields the website's recommendations panel shows to whoever may see the row are `public`; the
 * Manager-only triage fields are `officer`. An anonymous recommender's id and persona are null for everyone but an
 * admin, as on the website.
 */
#[OA\Schema(
    schema: 'Recommendation',
    description: 'An award recommendation: who is recommended for what, by whom, why, and its state.',
    required: [
        'recommendation_id', 'player_id', 'persona', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'award_id',
        'kingdom_award_id', 'award_name', 'rank', 'is_ladder', 'date_recommended', 'reason', 'is_anonymous',
        'recommended_by_id', 'recommended_by_persona', 'passed_to_local', 'monarchy_only', 'already_has', 'is_retired',
        'is_legend', 'seconds_count', 'is_dismissed', 'dismissed_at',
    ],
    properties: [
        new OA\Property(property: 'recommendation_id', type: 'integer', format: 'int64', description: 'Recommendation id.', example: 40211, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Id of the recommended player.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona of the recommended player.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park id of the recommended player; null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Home park name of the recommended player; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Home kingdom id of the recommended player; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Home kingdom name of the recommended player; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'award_id', type: ['integer', 'null'], format: 'int64', description: 'Award definition id; null when the award has none.', example: 23, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_award_id', type: ['integer', 'null'], format: 'int64', description: 'The kingdom\'s own award definition id; null when none.', example: 512, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'award_name', type: ['string', 'null'], description: 'Award name as the kingdom calls it.', example: 'Order of the Rose', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'rank', type: ['integer', 'null'], description: 'Recommended rank of a ladder award; null when no rank is set.', example: 4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_ladder', type: 'boolean', description: 'True when the award is a ladder (ranked) award.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'date_recommended', type: ['string', 'null'], format: 'date', description: 'Date the recommendation was made; null when unknown.', example: '2026-10-04', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'reason', type: ['string', 'null'], description: 'Why the player is recommended (written by the recommender); null when empty.', example: 'Ran the feast hall all weekend.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_anonymous', type: 'boolean', description: 'True when the recommender asked to stay anonymous.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'recommended_by_id', type: ['integer', 'null'], format: 'int64', description: 'Player id of the recommender; null when anonymous (except for admins) or unknown.', example: 4412, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'recommended_by_persona', type: ['string', 'null'], description: 'Persona of the recommender; null when anonymous (except for admins) or unknown.', example: 'Alys of the Vale', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'passed_to_local', type: 'boolean', description: 'True when the kingdom passed the recommendation down to the local park.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'monarchy_only', type: 'string', enum: ['public', 'park', 'kingdom'], description: 'Who may see it: everyone allowed to see the kingdom\'s recommendations, park and kingdom officers, or kingdom officers only.', example: 'public', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'already_has', type: 'boolean', description: 'True when the player already holds the award at or above the recommended rank.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_retired', type: 'boolean', description: 'True when the recommended player is inactive.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_legend', type: 'boolean', description: 'True when the recommended player is a Legend (In Memoriam).', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'seconds_count', type: 'integer', description: 'Number of active seconds (supporting voices) on this recommendation.', example: 2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_dismissed', type: 'boolean', description: 'True when an officer dismissed it (only listed when dismissed recommendations were asked for).', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'dismissed_at', type: ['string', 'null'], format: 'date-time', description: 'When it was dismissed; null when it is live.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_snoozed', type: 'boolean', description: 'True while the current Monarch and Regent have snoozed it. Officer or admin only.', example: false, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'is_on_court', type: 'boolean', description: 'True when it is staged on a court that is not cancelled. Officer or admin only.', example: false, x: ['ork-visibility' => 'officer']),
    ]
)]
final class Recommendation
{
}
