<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Every property is `public` on purpose: the response goes to the caller who has just proved the password
 * (or holds the session being rotated), and at login there is no actor yet, so a higher tier would hide it.
 */
#[OA\Schema(
    schema: 'Session',
    description: 'A session token, returned once in the body of the answer that creates or rotates it and never again. Send it as `Authorization: Bearer <token>`; never put it in a URL.',
    required: ['token', 'expires_at', 'absolute_expires_at', 'player_id'],
    properties: [
        new OA\Property(property: 'token', type: 'string', description: 'The session token (32 hex characters). It is shown only in this response.', example: '9f2c4a7e1b3d4c5e8f6a0b1c2d3e4f50', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', description: 'When the session lapses if it goes unused; use pushes it forward.', example: '2026-12-25T12:00:00Z', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'absolute_expires_at', type: ['string', 'null'], format: 'date-time', description: 'When the session ends however often it is used (`created` plus the absolute session age, 180 days); null when no absolute age is enforced.', example: '2027-05-24T12:00:00Z', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The player the session belongs to.', example: 12, x: ['ork-visibility' => 'public']),
    ]
)]
final class Session
{
}
