<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * An attempt with its snapshot. The key-bearing fields (`options[].is_correct`) follow the website rule: a
 * manager of the kingdom always sees them; the player who took the attempt sees them for missed questions only
 * when the kingdom's test settings turn on show_correct_on_incorrect. Attributes only.
 */
#[OA\Schema(
    schema: 'QualAttemptDetail',
    description: 'One attempt with the full snapshot of what was asked and answered. Correctness of missed questions is withheld from the taker unless the kingdom allows it.',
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
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The player who took the attempt.', example: 7002, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'answers_withheld', type: 'boolean', description: 'True when this caller was not given the correct answers of missed questions.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'questions', type: 'array', description: 'The questions in the order asked.', maxItems: 200, items: new OA\Items(ref: '#/components/schemas/QualAttemptQuestion'), example: [], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualAttemptDetail
{
}
