<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AuthorizationCheck',
    description: 'The answer to an authorization check about the signed-in player.',
    properties: [
        new OA\Property(property: 'type', type: 'string', enum: ['park', 'kingdom', 'event', 'unit', 'admin'], description: 'The type asked about.', example: 'park', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'id', type: 'integer', format: 'int64', description: 'The id asked about (0 for `admin`).', example: 4, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'role', type: 'string', enum: ['edit', 'create'], description: 'The role asked about.', example: 'edit', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'authorized', type: 'boolean', description: 'True when the player holds that role, directly or through a parent scope (a kingdom officer over its parks).', example: true, x: ['ork-visibility' => 'self']),
    ]
)]
final class AuthorizationCheck
{
}
