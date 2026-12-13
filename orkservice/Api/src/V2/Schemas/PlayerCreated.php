<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The 201 body of POST /v2/players (W-01, P3-23d): the new player exactly as GET /v2/players/{player_id} presents
 * them (the same mapper and Subject, P3-14), plus the final username, which the domain may have suffixed on a
 * collision. The username is officer tier and is returned only here, once, to the creating officer (lint SC-03
 * exception); no read ever returns it (rule J-5).
 */
#[OA\Schema(
    schema: 'PlayerCreated',
    description: 'The player just created, and the username they log in with.',
    required: ['player'],
    properties: [
        new OA\Property(property: 'player', ref: '#/components/schemas/Player', description: 'The new player, as GET /v2/players/{player_id} shows them to the caller.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'username', type: 'string', description: 'The final login name: the one sent, or that name with a short suffix when it was taken. Shown to an officer with edit authority over the new player\'s park (or its kingdom) and to admins.', example: 'bobthebold-3f9a1', x: ['ork-visibility' => 'officer']),
    ]
)]
final class PlayerCreated
{
}
