<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The verdict on one checked answer inside an open attempt (W-21). Only reachable when the kingdom shows correct answers on a
 * missed question, within a budget of one check per served question. Attributes only.
 */
#[OA\Schema(
    schema: 'QualAnswerCheck',
    description: 'Your locked-in answer to one question: whether it is right, and which options are.',
    properties: [
        new OA\Property(property: 'qual_question_id', type: 'integer', format: 'int64', description: 'The question checked.', example: 88, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'correct', type: 'boolean', description: 'True when the options picked are exactly the correct ones.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'correct_answer_ids', type: 'array', description: 'The correct options of this question, by id.', maxItems: 50, items: new OA\Items(type: 'integer', format: 'int64'), example: [413], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'checks_remaining', type: 'integer', description: 'Served questions not yet checked on this attempt.', example: 19, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualAnswerCheck
{
}
