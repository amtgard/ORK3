<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One option of a served question: its id and text, never whether it is correct (W-21). Attributes only. */
#[OA\Schema(
    schema: 'QualOpenAttemptAnswer',
    description: 'One option of a served question. Whether it is correct is never included.',
    properties: [
        new OA\Property(property: 'qual_answer_id', type: 'integer', format: 'int64', description: 'Option id: send it to pick this option.', example: 412, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'answer_text', type: 'string', description: 'The option as shown.', example: 'Anyone who sees a safety problem.', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualOpenAttemptAnswer
{
}
