<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/self-registration-links/{link_token}/registrations (W-23.2, P3-46b). Attributes only. Only the newcomer's own
 * fields: the park, the kingdom and every account flag come from the link and the domain, never from the body.
 */
#[OA\Schema(
    schema: 'SelfRegistrationInput',
    description: 'The newcomer\'s own details. Nothing else can be set: the park and kingdom come from the link.',
    required: ['persona', 'email', 'username', 'password'],
    additionalProperties: false,
    example: ['persona' => 'Wren of the Hollow', 'email' => 'wren@example.org', 'username' => 'wren_hollow', 'password' => 'correct horse battery', 'given_name' => 'Jenny', 'surname' => 'Wren'],
    properties: [
        new OA\Property(property: 'persona', type: 'string', description: 'The name the player is known by in game, at most 100 characters; it must pass the word filter.', minLength: 1, maxLength: 100),
        new OA\Property(property: 'email', type: 'string', format: 'email', description: 'Email address, also the password-reset address. An address that already has an account is refused (409).', maxLength: 165),
        new OA\Property(property: 'username', type: 'string', description: 'Login name, at least 4 characters, no surrounding spaces. If it is taken, a short suffix is added; the response carries the final name.', minLength: 4, maxLength: 190, pattern: '^[^ \t\r\n]([^\t\r\n]*[^ \t\r\n])?$'),
        new OA\Property(property: 'password', type: 'string', description: 'Password, at least 10 characters (surrounding spaces are not counted and are not stored). Never echoed or logged.', minLength: 10, maxLength: 128),
        new OA\Property(property: 'given_name', type: 'string', description: 'Real given name (optional).', maxLength: 50),
        new OA\Property(property: 'surname', type: 'string', description: 'Real surname (optional).', maxLength: 50),
    ]
)]
final class SelfRegistrationInput
{
}
