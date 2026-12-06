<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Whether a username is free (W-23, GET /v2/usernames/{username}/availability). Attributes only. Signed-in callers only. */
#[OA\Schema(
    schema: 'UsernameAvailability',
    description: 'Whether the username in the path can be taken. Names that differ only in letter case or trailing spaces are the same name. The name itself is not echoed.',
    properties: [
        new OA\Property(property: 'available', type: 'boolean', description: 'True when no other player has this name. Your own current username counts as available to you.', example: true, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class UsernameAvailability
{
}
