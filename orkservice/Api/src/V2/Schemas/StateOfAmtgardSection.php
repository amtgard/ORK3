<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardSection',
    description: 'One section of the State of Amtgard report. Only the member named by `section` is filled; the other lists are empty and the other objects null.',
    required: ['section', 'from', 'to', 'attendance_type', 'kingdom_ids', 'kingdoms', 'classes', 'parks', 'players', 'cohorts', 'longevity', 'retention', 'awards'],
    properties: [
        new OA\Property(property: 'section', type: 'string', enum: ['kingdoms', 'classes', 'parks', 'players', 'cohorts', 'longevity', 'retention', 'awards'], description: 'The section returned.', example: 'kingdoms', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'from', type: 'string', format: 'date', description: 'First day of the window.', example: '2026-01-01', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'to', type: 'string', format: 'date', description: 'Last day of the window.', example: '2026-11-30', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'attendance_type', type: 'string', enum: ['all', 'in_person', 'online'], description: 'Which sign-ins were counted (award grants ignore it).', example: 'all', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_ids', type: 'array', description: 'The kingdoms the section is limited to; empty for all active kingdoms.', items: new OA\Items(type: 'integer'), example: [], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdoms', type: 'array', description: '`kingdoms`: sign-ins per kingdom with the change from the previous window of the same length.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardKingdomSignIns'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'classes', type: 'array', description: '`classes`: sign-ins per class.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardClassSignIns'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'parks', ref: '#/components/schemas/StateOfAmtgardParks', nullable: true, description: '`parks`: new, lost, declining and busiest parks.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'players', ref: '#/components/schemas/StateOfAmtgardPlayers', nullable: true, description: '`players`: sign-in and credit statistics for all and for regular players, this window and the last ten years.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'cohorts', ref: '#/components/schemas/StateOfAmtgardCohorts', nullable: true, description: '`cohorts`: new, returning, churned and one-time players.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'longevity', type: 'array', description: '`longevity`: players of the window by years since their first sign-in, in two-year buckets.', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardBucket'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'retention', ref: '#/components/schemas/StateOfAmtgardRetention', nullable: true, description: '`retention`: how a mature cohort of new players converted and stayed (ignores the window).', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'awards', ref: '#/components/schemas/StateOfAmtgardAwards', nullable: true, description: '`awards`: knighthoods, masterhoods and paragons granted.', x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardSection
{
}
