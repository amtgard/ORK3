<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A player's standing in one kingdom's test: the current passing result, and retakes used. Attributes only.
 */
#[OA\Schema(
    schema: 'QualResult',
    description: 'A player\'s standing in one kingdom\'s test: the current passing result, and retakes used.',
    properties: [
        new OA\Property(property: 'test_type', type: 'string', description: 'Which test.', enum: ['reeve', 'corpora'], example: 'reeve', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'qual_result_id', type: ['integer', 'null'], format: 'int64', description: 'Result id; null when the player has no passing result (only retakes recorded).', example: 9101, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'score_percent', type: 'integer', description: 'Score of the passing result; 0 when there is none.', example: 90, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'passed_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the player passed; null when they have no passing result.', example: '2026-06-01T10:00:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'expires_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the pass lapses; null when they have no passing result.', example: '2027-06-01T10:00:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'expired', type: 'boolean', description: 'True when there is no current pass (none, or lapsed).', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'retake_count', type: 'integer', description: 'Retakes the player has used.', example: 1, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualResult
{
}
