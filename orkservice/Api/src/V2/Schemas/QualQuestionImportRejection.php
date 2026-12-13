<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One rejected question inside QualQuestionImportResult (W-20). Attributes only. */
#[OA\Schema(
    schema: 'QualQuestionImportRejection',
    description: 'A question an import did not write, and why.',
    properties: [
        new OA\Property(property: 'index', type: 'integer', description: 'Position of the question in the request, from 0.', example: 3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'message', type: 'string', description: 'Why it was rejected.', example: 'Mark at least one answer correct.', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualQuestionImportRejection
{
}
