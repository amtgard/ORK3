<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One question of an attempt, as it was asked, with the options and what the player picked. Attributes only.
 */
#[OA\Schema(
    schema: 'QualAttemptQuestion',
    description: 'One question of an attempt, as it was asked, with the options and what the player picked.',
    properties: [
        new OA\Property(property: 'qual_question_id', type: ['integer', 'null'], format: 'int64', description: 'The question\'s id; null when the snapshot has none. The text below is the text at the time.', example: 12, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'question_text', type: 'string', description: 'The question as it was asked.', example: 'Which weapon may a Reeve measure first?', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'answer_mode', type: 'string', description: 'One right answer, or several.', enum: ['single', 'multi'], example: 'single', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'correct', type: 'boolean', description: 'True when the selected options were exactly the correct ones.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'archived', type: 'boolean', description: 'True when the question has since been archived.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'not_in_live_set', type: 'boolean', description: 'True when the question is no longer in the kingdom\'s live version of the test.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'options', type: 'array', description: 'The options in the order stored for the attempt.', maxItems: 50, items: new OA\Items(ref: '#/components/schemas/QualAttemptOption'), example: [], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualAttemptQuestion
{
}
