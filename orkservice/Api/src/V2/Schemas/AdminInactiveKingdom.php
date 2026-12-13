<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminInactiveKingdom',
    description: 'A kingdom or principality that is not active, with the date of its last sign-in.',
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Kingdom id.', example: 14, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'name', type: 'string', description: 'Kingdom name.', example: 'The Old Marches', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'status', type: 'string', description: 'The stored status (anything but Active).', example: 'Retired', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'type', type: 'string', description: 'kingdom, or principality when it has a parent kingdom.', example: 'kingdom', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'parent_kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'The parent kingdom of a principality. Null for a kingdom.', example: 3, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'parent_kingdom_name', type: ['string', 'null'], description: 'Name of the parent kingdom. Null for a kingdom.', example: 'Rising Winds', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'modified', type: ['string', 'null'], format: 'local-date-time', description: 'When the record last changed (server wall-clock time, no offset). Null when unknown.', example: '2024-03-02T09:30:00', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'last_attendance', type: ['string', 'null'], format: 'date', description: 'The most recent sign-in at any park of the kingdom. Null when there is none.', example: '2023-08-19', x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminInactiveKingdom
{
}
