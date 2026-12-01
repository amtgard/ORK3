<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A player the kingdom has named as a qualification test manager. Attributes only.
 */
#[OA\Schema(
    schema: 'QualManager',
    description: 'A player the kingdom has named as a qualification test manager.',
    properties: [
        new OA\Property(property: 'qual_manager_id', type: 'integer', format: 'int64', description: 'Manager row id.', example: 5101, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The manager\'s player id.', example: 7002, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'The manager\'s persona; null when the player is gone.', example: 'Sir Alaric', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'The manager\'s home park; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'added_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the manager was added; null when unrecorded.', example: '2026-03-14T09:00:00', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualManager
{
}
