<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The live attendance picture for the last 24 hours: sign-in counts per park and per event at three windows. No player is named. Attributes only (R-07). All properties are public: the website shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'LiveStats',
    description: 'The live attendance picture for the last 24 hours: sign-in counts per park and per event at three windows. No player is named.',
    required: ['now', 'active_3h', 'parks', 'events'],
    properties: [

        new OA\Property(property: 'now', type: 'string', format: 'local-date-time', description: 'Server wall-clock time of the figures (the ORK server time zone, US Central).', example: '2026-12-01T14:05:00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active_3h', type: 'integer', description: 'Total sign-ins in the last 3 hours.', example: 57, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'parks', type: 'array', maxItems: 1000, description: 'Parks with sign-ins in the last 24 hours.', items: new OA\Items(ref: '#/components/schemas/LiveStatsPark'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'events', type: 'array', maxItems: 1000, description: 'Events with sign-ins in the last 24 hours.', items: new OA\Items(ref: '#/components/schemas/LiveStatsEvent'), x: ['ork-visibility' => 'public']),
    ]
)]
final class LiveStats
{
}
