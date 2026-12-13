<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The outcome of a bulk question status change (W-20). Manager routes only. Attributes only. */
#[OA\Schema(
    schema: 'QualQuestionStatusChange',
    description: 'The outcome of a bulk status change.',
    properties: [
        new OA\Property(property: 'status', type: 'string', description: 'The status the questions now have.', enum: ['active', 'archived'], example: 'archived', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'updated', type: 'integer', description: 'How many questions were set to that status.', example: 2, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'qual_question_ids', type: 'array', description: 'The questions that were set.', maxItems: 200, items: new OA\Items(type: 'integer', format: 'int64'), example: [12, 13], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualQuestionStatusChange
{
}
