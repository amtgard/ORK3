<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/{kingdoms|parks|events|units}/{id}/authorizations (W-08, P3-30). Attributes only. The role is `edit` or
 * `create`: no API route grants `admin` (U-P3-1), so a scoped create holder can never mint an admin row nobody below a
 * global admin could remove.
 */
#[OA\Schema(
    schema: 'AuthorizationGrantInput',
    description: 'The player who receives the grant and the role they receive over the park, kingdom, event or unit in the path.',
    required: ['player_id', 'role'],
    additionalProperties: false,
    example: ['player_id' => 12, 'role' => 'edit'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The player who receives the grant. The player must exist and must not be a Legend.', minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'role', type: 'string', enum: ['edit', 'create'], description: '`edit` lets the holder change records of the scope; `create` also lets them create records and grant and revoke grants over it.'),
    ]
)]
final class AuthorizationGrantInput
{
}
