<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SessionEntry',
    description: 'One live session of the signed-in player. The token is never part of it.',
    properties: [
        new OA\Property(property: 'session_id', type: 'integer', format: 'int64', description: 'Session id (not the token).', example: 301, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'created', type: 'string', format: 'date-time', description: 'When the session was created.', example: '2026-11-01T09:00:00Z', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'last_seen', type: 'string', format: 'date-time', description: 'When the session last made a call.', example: '2026-11-25T08:30:00Z', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'client', type: 'string', description: 'The label the session was created with.', example: 'ork-cli 1.2 via a1B2c3D4e5F6', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'ip', type: 'string', description: 'Address the session was created from.', example: '203.0.113.7', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'current', type: 'boolean', description: 'True for the session this request is signed with.', example: true, x: ['ork-visibility' => 'self']),
    ]
)]
final class SessionEntry
{
}
