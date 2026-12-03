<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The outcome of submitting an open attempt (W-21): the recorded attempt and the score. It carries no answer key; the attempt
 * itself is read through GET /qual-attempts/{qual_attempt_id}, which applies the kingdom's rule on showing correct answers.
 * Attributes only.
 */
#[OA\Schema(
    schema: 'QualSubmission',
    description: 'Your submitted attempt: the score and whether you passed. Read the attempt for which answers were right.',
    properties: [
        new OA\Property(property: 'qual_attempt_id', type: 'integer', format: 'int64', description: 'Id of the recorded attempt.', example: 8101, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom whose test this was.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'test_type', type: 'string', enum: ['reeve', 'corpora'], description: 'Which test.', example: 'reeve', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'passed', type: 'boolean', description: 'True when the score met the pass mark.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'score_percent', type: 'integer', description: 'The score, as a percentage (rounded).', example: 90, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'correct', type: 'integer', description: 'Questions answered correctly.', example: 18, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'total', type: 'integer', description: 'Questions asked.', example: 20, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'pass_percent', type: 'integer', description: 'The pass mark the attempt was judged by.', example: 80, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'qualification_updated', type: 'boolean', description: 'True when this pass set your qualification. Only a test of your own kingdom, its parent kingdom or a principality of the same kingdom does; another kingdom\'s test records the pass there and leaves your qualification as it was.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'qualified_until', type: ['string', 'null'], format: 'date', description: 'When the qualification this pass set lapses; null when it set none.', example: '2027-12-02', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualSubmission
{
}
