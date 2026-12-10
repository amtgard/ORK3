<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The outcome of a question import (W-20). Manager routes only. Attributes only. */
#[OA\Schema(
    schema: 'QualQuestionImportResult',
    description: 'How many questions an import wrote, and which it rejected.',
    properties: [
        new OA\Property(property: 'imported', type: 'integer', description: 'Questions written.', example: 12, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rejected', type: 'array', description: 'Questions that were not written, by their position (from 0) in the request.', maxItems: 200, items: new OA\Items(ref: '#/components/schemas/QualQuestionImportRejection'), example: [], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualQuestionImportResult
{
}
