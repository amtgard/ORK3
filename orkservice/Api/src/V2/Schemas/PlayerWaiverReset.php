<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Outcome of POST /v2/kingdoms/{kingdom_id}/waiver-resets and /v2/parks/{park_id}/waiver-resets. */
#[OA\Schema(
    schema: 'PlayerWaiverReset',
    description: 'How many waivers a waiver reset cleared.',
    required: ['waivers_reset'],
    properties: [
        new OA\Property(property: 'waivers_reset', type: 'integer', description: 'Number of players whose waiver flag was cleared (Legends are never cleared).', example: 37, x: ['ork-visibility' => 'public']),
    ]
)]
final class PlayerWaiverReset
{
}
