<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PUT /v2/players/{player_id}/credentials (W-01.2, P3-23c). Attributes only. Send `username`, `password` or
 * both. Changing your own credentials needs `current_password`; an officer changing another player's needs none, but
 * must send a new `password` with a new `username` (the stored password is keyed on the username).
 */
#[OA\Schema(
    schema: 'PlayerCredentialsInput',
    description: 'A new username, a new password, or both.',
    additionalProperties: false,
    example: ['password' => 'a much longer passphrase', 'current_password' => 'the old passphrase'],
    properties: [
        new OA\Property(property: 'username', type: 'string', description: 'New login name, at least 4 characters, no surrounding spaces. A name already in use is 409.', minLength: 4, maxLength: 190, pattern: '^[^ \t\r\n]([^\t\r\n]*[^ \t\r\n])?$', example: 'bobthebold'),
        new OA\Property(property: 'password', type: 'string', description: 'New password, at least 10 characters not counting surrounding spaces (which are not stored). Never echoed or logged.', minLength: 10, maxLength: 128, example: 'a much longer passphrase'),
        new OA\Property(property: 'current_password', type: 'string', description: 'Your current password; required when you change your own credentials. Wrong guesses count against the same limit as sign-in.', minLength: 1, maxLength: 128, example: 'the old passphrase'),
    ]
)]
final class PlayerCredentialsInput
{
}
