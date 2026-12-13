<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Who a self-registration created (W-23.2, P3-46a). Attributes only. Returned once, to the newcomer who registered, who has
 * no account yet and so is an anonymous caller: every property is public in that sense. No read returns the username
 * (lint SC-03 reviewed exception). Never a session token.
 */
#[OA\Schema(
    schema: 'SelfRegistration',
    description: 'The account just created through a self-registration link, and the username to sign in with.',
    required: ['player_id', 'username', 'park_id', 'kingdom_id'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Id of the new player.', example: 51234, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'username', type: 'string', description: 'The username to sign in with: the one sent, or that name with a short suffix when it was taken. Returned only here, once, to the person who registered.', example: 'newcomer-3f9a1', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'The new player\'s home park: the link\'s park.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The new player\'s home kingdom: the park\'s kingdom.', example: 3, x: ['ork-visibility' => 'public']),
    ]
)]
final class SelfRegistration
{
}
