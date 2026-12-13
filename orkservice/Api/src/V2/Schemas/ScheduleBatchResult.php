<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The answer of POST .../schedule/batches. Attributes only. */
#[OA\Schema(
    schema: 'ScheduleBatchResult',
    description: 'The outcome of a schedule batch.',
    required: ['results'],
    properties: [
        new OA\Property(property: 'results', type: 'array', description: 'One outcome per change, in the order sent.', items: new OA\Items(ref: '#/components/schemas/ScheduleBatchResultItem'), x: ['ork-visibility' => 'public']),
    ]
)]
final class ScheduleBatchResult
{
}
