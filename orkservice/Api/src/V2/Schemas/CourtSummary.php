<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A court in a list: header and counts. Attributes only. Every property is `authenticated`: the routes that return it are
 * decided by the route's policy (court.manage, court.scope or a signed-in caller), so the tier only keeps the fields
 * from an anonymous caller.
 */
#[OA\Schema(
    schema: 'CourtSummary',
    description: 'A court in a list: header and counts.',
    properties: [
        new OA\Property(property: 'court_id', type: 'integer', format: 'int64', description: 'Court id.', example: 4101, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'name', type: 'string', description: 'Court name.', example: 'Crown Court', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'court_date', type: ['string', 'null'], format: 'date', description: 'Date the court is or was held; null when undated.', example: '2026-12-20', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'status', type: 'string', description: 'Court status.', example: 'published', enum: ['draft', 'published', 'complete'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'mode', type: 'string', description: 'Planning mode.', example: 'plan', enum: ['run', 'plan'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'award_count', type: 'integer', description: 'Lines on the court that are not cancelled.', example: 12, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'staged_count', type: 'integer', description: 'Lines marked given but not yet finalized.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'occurrence_id', type: ['integer', 'null'], format: 'int64', description: 'The event occurrence the court belongs to; null when none.', example: 3301, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'event_name', type: ['string', 'null'], description: 'Name of that event; null when none.', example: 'Midwinter Coronation', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'The owning park; null for a kingdom court.', example: 210, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Name of the owning park; null for a kingdom court.', example: 'Dragonspire', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtSummary
{
}
