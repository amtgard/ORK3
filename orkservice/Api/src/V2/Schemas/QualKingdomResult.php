<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One player's latest attempt in a kingdom's test, for the manager report. Attributes only.
 */
#[OA\Schema(
    schema: 'QualKingdomResult',
    description: 'One player\'s latest attempt in a kingdom\'s test, for the manager report.',
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The player.', example: 7002, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'The player\'s persona.', example: 'Sir Alaric', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'The player\'s home park; null when none.', example: 210, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Name of the home park; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'score_percent', type: 'integer', description: 'Score of the latest attempt.', example: 90, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'pass_percent', type: 'integer', description: 'The pass mark that attempt was judged by.', example: 70, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'passed', type: 'boolean', description: 'True when the latest attempt passed.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'last_attempt_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the latest attempt was submitted; null when unrecorded.', example: '2026-06-01T10:00:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'expires_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the current pass lapses; null when the player holds no passing result.', example: '2027-06-01T10:00:00', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualKingdomResult
{
}
