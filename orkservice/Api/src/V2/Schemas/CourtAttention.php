<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A court that needs recording: nothing recorded yet, or grants marked but never finalized. Attributes only. Every property is `authenticated`: the routes that return it are
 * decided by the route's policy (court.manage, court.scope or a signed-in caller), so the tier only keeps the fields
 * from an anonymous caller.
 */
#[OA\Schema(
    schema: 'CourtAttention',
    description: 'A court that needs recording: nothing recorded yet, or grants marked but never finalized.',
    properties: [
        new OA\Property(property: 'court_id', type: 'integer', format: 'int64', description: 'Court id.', example: 4101, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'name', type: 'string', description: 'Court name.', example: 'Crown Court', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'court_date', type: ['string', 'null'], format: 'date', description: 'Date of the court; null when undated.', example: '2026-11-01', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'The owning park; null for a kingdom court.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'status', type: 'string', description: 'Court status.', example: 'published', enum: ['draft', 'published', 'complete'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'staged_count', type: 'integer', description: 'Lines marked given but not finalized (0 on an unrecorded court).', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'days_since', type: 'integer', description: 'Days since the court date (0 when undated or today).', example: 18, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'recorder_id', type: ['integer', 'null'], format: 'int64', description: 'Player id of the court\'s recorder; null when none.', example: 7005, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtAttention
{
}
