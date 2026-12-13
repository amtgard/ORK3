<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The waiver flag after PUT /v2/players/{player_id}/waiver, and nothing else (P3-25c): never a URL or path to the
 * stored file, at any tier (overview 6.2, lint SC-03, Phase 6 S-10). `player.self_or_officer`, as `Player.waivered`.
 */
#[OA\Schema(
    schema: 'PlayerWaiverState',
    description: 'The player\'s waiver flag, read back after the change. Self, officer or admin only. The waiver file itself is never exposed.',
    properties: [
        new OA\Property(property: 'waivered', type: 'boolean', description: 'True when a waiver is on file.', example: true, x: ['ork-visibility' => 'player.self_or_officer']),
    ]
)]
final class PlayerWaiverState
{
}
