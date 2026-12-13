<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One qualification test attempt in a player's history: the header, without the questions. Attributes only.
 */
#[OA\Schema(
    schema: 'QualAttempt',
    description: 'One qualification test attempt in a player\'s history: the header, without the questions.',
    properties: [
        new OA\Property(property: 'qual_attempt_id', type: 'integer', format: 'int64', description: 'Attempt id.', example: 8101, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom whose test was taken.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'test_type', type: 'string', description: 'Which test.', enum: ['reeve', 'corpora'], example: 'reeve', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'score_percent', type: 'integer', description: 'The score, as a percentage.', example: 90, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'pass_percent', type: 'integer', description: 'The pass mark the attempt was judged by.', example: 70, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rules_version', type: 'string', description: 'Edition of the rules the test was built on; empty when none.', example: 'Rules of Play 7.0', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'set_name', type: 'string', description: 'Name of the test version that was drawn from; empty when none.', example: 'Version 3', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'passed', type: 'boolean', description: 'True when the score met the pass mark.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'taken_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the attempt was submitted; null when unrecorded.', example: '2026-06-01T10:00:00', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualAttempt
{
}
