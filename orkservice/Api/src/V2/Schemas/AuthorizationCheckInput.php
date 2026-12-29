<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AuthorizationCheckInput',
    description: 'A question: does the signed-in player hold this role over this thing? The player is always the caller; it is never part of the request.',
    required: ['type', 'role'],
    additionalProperties: false,
    properties: [
        new OA\Property(property: 'type', type: 'string', enum: ['park', 'kingdom', 'event', 'unit', 'admin'], description: 'What the role would apply to; `admin` asks about global ORK admin authority.', example: 'park'),
        new OA\Property(property: 'id', type: 'integer', format: 'int64', minimum: 0, maximum: 4294967295, description: 'Id of the park, kingdom, event or unit; required (1 or more) except for `admin`.', example: 4),
        new OA\Property(property: 'role', type: 'string', enum: ['edit', 'create'], description: 'The role asked about; `create` is the stronger one.', example: 'edit'),
    ],
    example: ['type' => 'park', 'id' => 4, 'role' => 'edit']
)]
final class AuthorizationCheckInput
{
}
