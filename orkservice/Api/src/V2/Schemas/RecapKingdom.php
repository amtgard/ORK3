<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The "Amtgard Week in Review" for one kingdom (with its counted principalities) and one stored week. Traffic figures and visitor count are the whole-site ones. Attributes only (R-14). Every property is public: the website's public Recap page and its JSON show the same aggregates and award personas to a logged-out visitor. */
#[OA\Schema(
    schema: 'RecapKingdom',
    description: 'The "Amtgard Week in Review" for one kingdom (with its counted principalities) and one stored week. Traffic figures and visitor count are the whole-site ones.',
    required: ['week_start', 'week_end', 'kingdom_id', 'knightings', 'masterhoods', 'paragons', 'top_events', 'top_parks', 'new_players', 'returning_players', 'milestone_events', 'platform_stats', 'human_users', 'computed_at'],
    properties: [
        new OA\Property(property: 'week_start', type: 'string', format: 'date', description: 'First day (Monday) of the week.', example: '2026-11-23', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'week_end', type: 'string', format: 'date', description: 'Last day (Sunday) of the week.', example: '2026-11-29', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Kingdom id.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'knightings', type: 'array', description: 'Knighthoods given in the week.', items: new OA\Items(ref: '#/components/schemas/RecapPeerage'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'masterhoods', type: 'array', description: 'Masterhoods given in the week.', items: new OA\Items(ref: '#/components/schemas/RecapPeerage'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'paragons', type: 'array', description: 'Paragon awards given in the week.', items: new OA\Items(ref: '#/components/schemas/RecapPeerage'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'top_events', type: 'array', description: 'The best-attended events of the week (up to 3).', items: new OA\Items(ref: '#/components/schemas/RecapTopEvent'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'top_parks', type: 'array', description: 'The best-attended parks of the week (up to 3).', items: new OA\Items(ref: '#/components/schemas/RecapTopPark'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'new_players', ref: '#/components/schemas/RecapNewPlayers', description: 'First-time players.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'returning_players', type: 'array', description: 'Players back after at least 90 days away.', items: new OA\Items(ref: '#/components/schemas/RecapReturningPlayer'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'milestone_events', type: 'array', description: 'Events that were a multiple of 25th of their park.', items: new OA\Items(ref: '#/components/schemas/RecapMilestoneEvent'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'platform_stats', description: 'Edge traffic figures; null when the week was stored without them.', oneOf: [new OA\Schema(ref: '#/components/schemas/RecapPlatformStats'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'human_users', type: ['integer', 'null'], description: 'Distinct human visitors counted by web analytics; null when unavailable that week.', example: 4200, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'computed_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the weekly job stored this recap, wall-clock.', example: '2026-11-30T06:00:04', x: ['ork-visibility' => 'public']),
    ]
)]
final class RecapKingdom
{
}
