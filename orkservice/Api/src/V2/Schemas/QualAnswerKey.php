<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * An option WITH its key. Used only inside QualQuestionWithKey, which only manager routes return. Attributes
 * only.
 */
#[OA\Schema(
    schema: 'QualAnswerKey',
    description: 'One answer option of a question, with whether it is correct.',
    properties: [
        new OA\Property(property: 'qual_answer_id', type: ['integer', 'null'], format: 'int64', description: 'Answer option id; null when the option is not a stored row.', example: 301, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'answer_text', type: 'string', description: 'The option as shown to a player.', example: 'A Reeve may not.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'is_correct', type: 'boolean', description: 'True when this option is a correct answer.', example: true, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualAnswerKey
{
}
