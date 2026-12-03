<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One manager on a court's presence roster (W-16.2). Every property is `authenticated`: the route's policy (court.manage) is the gate. */
#[OA\Schema(
    schema: 'CourtPresence',
    description: 'A manager who is currently looking at a court.',
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The manager\'s player id.', example: 7006, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'persona', type: 'string', description: 'The manager\'s persona.', example: 'Sir Alaric', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'last_seen_at', type: 'string', format: 'date-time', description: 'When the manager\'s last heartbeat arrived, in UTC.', example: '2026-12-02T18:30:05Z', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtPresence
{
}
