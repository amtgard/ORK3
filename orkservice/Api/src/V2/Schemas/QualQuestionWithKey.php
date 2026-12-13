<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The only question schema that carries the answer key. Never reuse it on a route a non-manager can reach:
 * QualQuestion and QualQuestionBankRow are the key-free forms. Attributes only.
 */
#[OA\Schema(
    schema: 'QualQuestionWithKey',
    description: 'A question with its answer key. Only routes that require qualification test management return it.',
    properties: [
        new OA\Property(property: 'qual_question_id', type: 'integer', format: 'int64', description: 'Question id.', example: 12, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom that owns the question.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'test_type', type: 'string', description: 'Which test the question belongs to.', enum: ['reeve', 'corpora'], example: 'reeve', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'question_text', type: 'string', description: 'The question as asked.', example: 'Which weapon may a Reeve measure first?', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'answer_mode', type: 'string', description: 'One right answer, or several.', enum: ['single', 'multi'], example: 'single', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'status', type: 'string', description: 'Active questions can be drawn; archived ones cannot.', enum: ['active', 'archived'], example: 'active', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'answers', type: 'array', description: 'The options, with the key.', maxItems: 50, items: new OA\Items(ref: '#/components/schemas/QualAnswerKey'), example: [], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualQuestionWithKey
{
}
