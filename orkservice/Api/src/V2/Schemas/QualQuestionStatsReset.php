<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The outcome of resetting a question's success-rate counters (W-20). Manager routes only. Attributes only. */
#[OA\Schema(
    schema: 'QualQuestionStatsReset',
    description: 'A question\'s success-rate counters after a reset.',
    properties: [
        new OA\Property(property: 'qual_question_id', type: 'integer', format: 'int64', description: 'The question.', example: 12, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'times_answered', type: 'integer', description: 'Times the question was asked since the reset.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'times_correct', type: 'integer', description: 'Times it was answered correctly since the reset.', example: 0, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualQuestionStatsReset
{
}
