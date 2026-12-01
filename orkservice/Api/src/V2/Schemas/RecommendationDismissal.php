<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A dismissed (soft-deleted) recommendation (R-15, GET /recommendations/deleted). Attributes only. The route is for
 * officers with create authority over the scope; the fields are those of the website's "Dismissed Recommendations"
 * table. An anonymous recommender's id and persona are null for everyone but an admin.
 */
#[OA\Schema(
    schema: 'RecommendationDismissal',
    description: 'A recommendation an officer dismissed, with who dismissed it and when.',
    required: [
        'recommendation_id', 'player_id', 'persona', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'award_id',
        'kingdom_award_id', 'award_name', 'rank', 'date_recommended', 'reason', 'is_anonymous', 'recommended_by_id',
        'recommended_by_persona', 'dismissed_at', 'dismissed_by_id', 'dismissed_by_persona',
    ],
    properties: [
        new OA\Property(property: 'recommendation_id', type: 'integer', format: 'int64', description: 'Recommendation id.', example: 40211, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Id of the recommended player.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'Persona of the recommended player; null when unknown.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park id of the recommended player; null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Home park name; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Home kingdom id; null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Home kingdom name; null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'award_id', type: ['integer', 'null'], format: 'int64', description: 'Award definition id; null when none.', example: 23, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_award_id', type: ['integer', 'null'], format: 'int64', description: 'The kingdom\'s award definition id; null when none.', example: 512, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'award_name', type: ['string', 'null'], description: 'Award name as the kingdom calls it.', example: 'Order of the Rose', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'rank', type: ['integer', 'null'], description: 'Recommended rank; null when no rank is set.', example: 4, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'date_recommended', type: ['string', 'null'], format: 'date', description: 'Date it was made; null when unknown.', example: '2026-10-04', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'reason', type: ['string', 'null'], description: 'The recommender\'s reason; null when empty.', example: 'Ran the feast hall all weekend.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_anonymous', type: 'boolean', description: 'True when the recommender asked to stay anonymous.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'recommended_by_id', type: ['integer', 'null'], format: 'int64', description: 'Recommender\'s player id; null when anonymous (except for admins) or unknown.', example: 4412, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'recommended_by_persona', type: ['string', 'null'], description: 'Recommender\'s persona; null when anonymous (except for admins) or unknown.', example: 'Alys of the Vale', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'dismissed_at', type: ['string', 'null'], format: 'date-time', description: 'When it was dismissed.', example: '2026-11-20T18:04:00Z', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'dismissed_by_id', type: ['integer', 'null'], format: 'int64', description: 'Player id of the officer who dismissed it; null when unknown.', example: 77, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'dismissed_by_persona', type: ['string', 'null'], description: 'Persona of the officer who dismissed it; null when unknown.', example: 'Duke Ironhand', x: ['ork-visibility' => 'public']),
    ]
)]
final class RecommendationDismissal
{
}
