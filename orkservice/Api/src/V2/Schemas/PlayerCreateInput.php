<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/players (W-01, P3-23d). Attributes only. No media, no restriction flag and no image flag: those are
 * fixed server-side (P3-12); heraldry, photo and waiver have their own routes.
 */
#[OA\Schema(
    schema: 'PlayerCreateInput',
    description: 'A new player, homed at `park_id`.',
    required: ['park_id', 'username', 'persona', 'password'],
    additionalProperties: false,
    example: ['park_id' => 7, 'username' => 'bobthebold', 'persona' => 'Bob the Bold', 'password' => 'correct horse battery', 'given_name' => 'Robert', 'surname' => 'Smith', 'email' => 'bob@example.org', 'other_name' => '', 'pronoun_id' => 3, 'pronoun_custom' => '', 'waivered' => true, 'active' => true],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'Home park of the new player; its kingdom becomes their home kingdom.', minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'username', type: 'string', description: 'Login name, at least 4 characters, no surrounding spaces. If it is taken, a short suffix is added; the response carries the final name.', minLength: 4, maxLength: 190, pattern: '^[^ \t\r\n]([^\t\r\n]*[^ \t\r\n])?$'),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona (the name the player is known by in game).', minLength: 1, maxLength: 100),
        new OA\Property(property: 'password', type: 'string', description: 'Initial password, at least 10 characters (surrounding spaces are not counted and are not stored). Never echoed or logged.', minLength: 10, maxLength: 128),
        new OA\Property(property: 'given_name', type: 'string', description: 'Real given name.', maxLength: 50),
        new OA\Property(property: 'surname', type: 'string', description: 'Real surname.', maxLength: 50),
        new OA\Property(property: 'other_name', type: 'string', description: 'Other (alternate) name.', maxLength: 50),
        new OA\Property(property: 'email', type: 'string', format: 'email', description: 'Email address (also the password-reset address).', maxLength: 165),
        new OA\Property(property: 'pronoun_id', type: 'integer', format: 'int64', description: 'A pronoun set from GET /v2/reference/pronouns.', minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'pronoun_custom', type: 'string', description: 'Custom pronouns, shown instead of the set.', maxLength: 255),
        new OA\Property(property: 'waivered', type: 'boolean', description: 'True when a signed waiver is on file (the waiver itself is uploaded through PUT /v2/players/{player_id}/waiver).', default: false),
        new OA\Property(property: 'active', type: 'boolean', description: 'False to create the player as retired (inactive).', default: true),
    ]
)]
final class PlayerCreateInput
{
}
