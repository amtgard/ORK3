<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A preview draw. Carries QualQuestionWithKey items, so it is returned to managers only. Attributes only.
 */
#[OA\Schema(
    schema: 'QualTestPreview',
    description: 'A trial draw of a test version, as a manager previews it: random questions with their answer key.',
    properties: [
        new OA\Property(property: 'qual_set_id', type: 'integer', format: 'int64', description: 'The version the draw came from.', example: 41, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'set_name', type: 'string', description: 'Name of that version.', example: 'Version 3', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'set_status', type: 'string', description: 'Whether it is the draft or the live version.', enum: ['draft', 'published', 'retired'], example: 'draft', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rules_version', type: 'string', description: 'Edition of the rules the version is built on; empty when none.', example: 'Rules of Play 7.0', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'pass_percent', type: 'integer', description: 'Score needed to pass, as a percentage.', example: 70, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'question_count', type: 'integer', description: 'Number of questions drawn.', example: 10, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'questions', type: 'array', description: 'The drawn questions in random order, each with its key.', maxItems: 200, items: new OA\Items(ref: '#/components/schemas/QualQuestionWithKey'), example: [], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualTestPreview
{
}
