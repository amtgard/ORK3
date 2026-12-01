<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-13 report schema. Attributes only. */
#[OA\Schema(
    schema: 'ReportBeltlineKnightTypes',
    description: 'The kinds of knighthood one player holds, with the "Knight of" prefix removed.',
    required: ['player_id', 'types'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 15, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'types', type: 'array', items: new OA\Items(type: 'string'), description: 'The kinds of knighthood.', example: array(
  0 => 'the Sword',
), x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportBeltlineKnightTypes
{
}
