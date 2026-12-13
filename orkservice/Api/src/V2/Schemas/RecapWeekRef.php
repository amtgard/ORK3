<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One week that has a stored recap. Attributes only (R-14). Every property is public: the website's public Recap page and its JSON show the same aggregates and award personas to a logged-out visitor. */
#[OA\Schema(
    schema: 'RecapWeekRef',
    description: 'One week that has a stored recap.',
    required: ['week_start', 'week_end'],
    properties: [
        new OA\Property(property: 'week_start', type: 'string', format: 'date', description: 'First day (Monday) of the week.', example: '2026-11-23', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'week_end', type: 'string', format: 'date', description: 'Last day (Sunday) of the week.', example: '2026-11-29', x: ['ork-visibility' => 'public']),
    ]
)]
final class RecapWeekRef
{
}
