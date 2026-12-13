<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The key-free question form (library). Answer options carry text only. Attributes only.
 */
#[OA\Schema(
    schema: 'QualQuestion',
    description: 'A question of the Global Question Library: another kingdom\'s live question, without its answer key.',
    properties: [
        new OA\Property(property: 'qual_question_id', type: 'integer', format: 'int64', description: 'Question id (the source for a copy).', example: 88, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom that shares the question.', example: 9, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Name of that kingdom.', example: 'Nine Blades', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rules_version', type: 'string', description: 'Edition of the rules that kingdom\'s live test is built on; empty when none.', example: 'Rules of Play 7.0', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'report_count', type: 'integer', description: 'Open reports from players about the question.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'question_text', type: 'string', description: 'The question as asked.', example: 'Which weapon may a Reeve measure first?', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'answers', type: 'array', description: 'The options, text only.', maxItems: 50, items: new OA\Items(ref: '#/components/schemas/QualAnswer'), example: [], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualQuestion
{
}
