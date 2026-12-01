<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminAppVersion',
    description: 'Signed-in sessions of one community-app version.',
    properties: [
        new OA\Property(property: 'client', type: 'string', description: 'The app and version, as the app reports it.', example: 'mORK/1.1.14 (Android)', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'sessions', type: 'integer', format: 'int64', description: 'Unexpired sessions.', example: 41, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'players', type: 'integer', format: 'int64', description: 'Distinct players behind those sessions.', example: 37, x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminAppVersion
{
}
