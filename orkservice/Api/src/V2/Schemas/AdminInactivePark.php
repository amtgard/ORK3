<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminInactivePark',
    description: 'A park that is not active, with the date of its last sign-in.',
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Park id.', example: 41, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'name', type: 'string', description: 'Park name.', example: 'Old Hollow', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'status', type: 'string', description: 'The stored status (anything but Active).', example: 'Retired', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'park_type', type: ['string', 'null'], description: 'The park\'s title, for example Shire or Barony. Null when none.', example: 'Shire', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom the park belongs to.', example: 3, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Name of that kingdom.', example: 'Rising Winds', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'modified', type: ['string', 'null'], format: 'local-date-time', description: 'When the record last changed (server wall-clock time, no offset). Null when unknown.', example: '2024-03-02T09:30:00', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'last_attendance', type: ['string', 'null'], format: 'date', description: 'The most recent sign-in at the park. Null when there is none.', example: '2023-08-19', x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminInactivePark
{
}
