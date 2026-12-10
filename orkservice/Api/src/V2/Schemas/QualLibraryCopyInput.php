<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Optional body of POST /v2/kingdoms/{kingdom_id}/qual-tests/{type}/library/{qual_question_id}/copies (W-20). Attributes only. */
#[OA\Schema(
    schema: 'QualLibraryCopyInput',
    description: 'Where a question copied from the Global Question Library goes.',
    additionalProperties: false,
    example: ['qual_set_id' => 41],
    properties: [
        new OA\Property(property: 'qual_set_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The version of this kingdom\'s test the copy joins. Omit it for the version being built (the draft, else the live one). A version that is not this test\'s is 422; a retired version is 409.', example: 41),
    ]
)]
final class QualLibraryCopyInput
{
}
