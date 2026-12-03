<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One question of an open attempt, without its key (W-21). Attributes only. */
#[OA\Schema(
    schema: 'QualOpenAttemptQuestion',
    description: 'One served question and its options. Which options are correct is never included.',
    properties: [
        new OA\Property(property: 'qual_question_id', type: 'integer', format: 'int64', description: 'Question id: answer and check it by this id.', example: 88, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'question_text', type: 'string', description: 'The question as asked.', example: 'Who may call a hold?', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'answer_mode', type: 'string', enum: ['single', 'multi'], description: '`single`: pick exactly one option. `multi`: pick every correct option (all or nothing).', example: 'single', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'answers', type: 'array', description: 'The options, in the order served.', maxItems: 50, items: new OA\Items(ref: '#/components/schemas/QualOpenAttemptAnswer'), example: [], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualOpenAttemptQuestion
{
}
