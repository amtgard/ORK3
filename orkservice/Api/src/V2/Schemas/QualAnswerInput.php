<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One answer option inside a question body (W-20). Attributes only. */
#[OA\Schema(
    schema: 'QualAnswerInput',
    description: 'One answer option of a question and whether it is correct.',
    required: ['answer_text', 'is_correct'],
    additionalProperties: false,
    example: ['answer_text' => 'A Reeve may not.', 'is_correct' => true],
    properties: [
        new OA\Property(property: 'answer_text', type: 'string', minLength: 1, maxLength: 500, pattern: '[^ \t\r\n]', description: 'The option as shown to a player (not only spaces).', example: 'A Reeve may not.'),
        new OA\Property(property: 'is_correct', type: 'boolean', description: 'True when this option is a correct answer.', example: true),
    ]
)]
final class QualAnswerInput
{
}
