<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A line's state in the live court heartbeat. Attributes only. Every property is `authenticated`: the routes that return it are
 * decided by the route's policy (court.manage, court.scope or a signed-in caller), so the tier only keeps the fields
 * from an anonymous caller.
 */
#[OA\Schema(
    schema: 'CourtStateLine',
    description: 'A line\'s state in the live court heartbeat.',
    properties: [
        new OA\Property(property: 'line_id', type: 'integer', format: 'int64', description: 'Court line id.', example: 9101, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'status', type: 'string', description: 'Line status.', example: 'planned', enum: ['planned', 'announced', 'staged', 'given', 'cancelled'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'sort_order', type: 'integer', description: 'Position in the running order.', example: 2, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'given_by_id', type: ['integer', 'null'], format: 'int64', description: 'Player id of the giver; null when none.', example: 7003, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'etag', type: 'string', description: 'The line\'s version as an entity tag.', example: '"rv-4"', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtStateLine
{
}
