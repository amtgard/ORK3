<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A bank row. Carries counts and flags, never the answer text or the key (QualQuestionWithKey does, on the
 * question route only). Attributes only.
 */
#[OA\Schema(
    schema: 'QualQuestionBankRow',
    description: 'One question in a kingdom\'s question bank, with its usage figures. It never carries the answer key; read the question for that.',
    properties: [
        new OA\Property(property: 'qual_question_id', type: 'integer', format: 'int64', description: 'Question id.', example: 12, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'question_text', type: 'string', description: 'The question as asked.', example: 'Which weapon may a Reeve measure first?', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'answer_mode', type: 'string', description: 'One right answer, or several.', enum: ['single', 'multi'], example: 'single', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'status', type: 'string', description: 'Active questions can be drawn; archived ones cannot.', enum: ['active', 'archived'], example: 'active', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'created_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the question was written; null when unrecorded.', example: '2026-03-14T09:00:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'answer_count', type: 'integer', description: 'How many answer options the question has.', example: 4, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'correct_count', type: 'integer', description: 'How many of those options are correct.', example: 1, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'times_answered', type: 'integer', description: 'Times the question has been asked in a submitted attempt.', example: 31, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'times_correct', type: 'integer', description: 'Times it was answered correctly.', example: 22, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'report_count', type: 'integer', description: 'Open reports from players about the question.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'source_question_id', type: ['integer', 'null'], format: 'int64', description: 'The library question this one was copied from; null for a question written here.', example: 88, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'source_kingdom_name', type: ['string', 'null'], description: 'Name of the kingdom the question was copied from; null when none or the kingdom is gone.', example: 'Nine Blades', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'in_live', type: 'boolean', description: 'True when the question is in the published version of the test.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'in_draft', type: 'boolean', description: 'True when the question is in the draft version.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'unused', type: 'boolean', description: 'True when the question is in no version at all.', example: false, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualQuestionBankRow
{
}
