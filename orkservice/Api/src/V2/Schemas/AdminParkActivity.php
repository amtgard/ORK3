<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminParkActivity',
    description: 'A park with its latest sign-in and its sign-in totals over a trailing window of whole months.',
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Park id.', example: 41, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'name', type: 'string', description: 'Park name.', example: 'Dragonspire', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'status', type: 'string', description: 'The stored status.', example: 'Active', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'park_type', type: ['string', 'null'], description: 'The park\'s title, for example Shire or Barony. Null when none.', example: 'Shire', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom the park belongs to.', example: 3, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Name of that kingdom.', example: 'Rising Winds', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'last_attendance', type: ['string', 'null'], format: 'date', description: 'The most recent sign-in at the park, ever. Null when there is none.', example: '2026-11-22', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'days_inactive', type: ['integer', 'null'], format: 'int64', description: 'Days from the last sign-in to the report date. Null when there is no sign-in.', example: 8, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'signin_days', type: 'integer', format: 'int64', description: 'Distinct days with a sign-in inside the window.', example: 86, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'attendances', type: 'integer', format: 'int64', description: 'Sign-ins inside the window.', example: 1420, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'distinct_players', type: 'integer', format: 'int64', description: 'Distinct players who signed in inside the window.', example: 212, x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminParkActivity
{
}
