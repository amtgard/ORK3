<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A stored trend series. Attributes only (R-14). Every property is public: the website's public Recap page and its JSON show the same aggregates and award personas to a logged-out visitor. */
#[OA\Schema(
    schema: 'TrendSeries',
    description: 'A stored trend series.',
    required: ['series', 'points'],
    properties: [
        new OA\Property(property: 'series', type: 'string', enum: ['traffic', 'signins', 'weekly_active_players'], description: 'The series name.', example: 'traffic', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'points', type: 'array', description: 'The points, oldest first.', items: new OA\Items(ref: '#/components/schemas/TrendPoint'), x: ['ork-visibility' => 'public']),
    ]
)]
final class TrendSeries
{
}
