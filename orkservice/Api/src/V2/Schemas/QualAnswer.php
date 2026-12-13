<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One answer option of a shared library question. The key is never included. Attributes only.
 */
#[OA\Schema(
    schema: 'QualAnswer',
    description: 'One answer option of a shared library question. The key is never included.',
    properties: [
        new OA\Property(property: 'answer_text', type: 'string', description: 'The option as shown to a player.', example: 'A Reeve may not.', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualAnswer
{
}
