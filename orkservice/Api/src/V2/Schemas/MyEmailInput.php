<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PUT /v2/me/email (W-01.2, P3-24, U-P3-3). Attributes only. The email is the password-reset address, so a
 * change needs the current password: a stolen session token alone cannot take the account over.
 */
#[OA\Schema(
    schema: 'MyEmailInput',
    description: 'Your new email address, confirmed with your current password.',
    required: ['email', 'current_password'],
    additionalProperties: false,
    example: ['email' => 'bob@example.org', 'current_password' => 'the current passphrase'],
    properties: [
        new OA\Property(property: 'email', type: 'string', format: 'email', description: 'The new email address.', maxLength: 165),
        new OA\Property(property: 'current_password', type: 'string', description: 'Your current password. Wrong guesses count against the same limit as sign-in.', minLength: 1, maxLength: 128),
    ]
)]
final class MyEmailInput
{
}
