<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-13 report schema. Attributes only. */
#[OA\Schema(
    schema: 'ReportBeltline',
    description: 'The squire, page and man-at-arms relationships across the order, the knights of one kingdom, and the kinds of knighthood every knight holds: the data behind the Beltline Explorer.',
    required: ['kingdom_id', 'relationships', 'knights', 'knight_types', 'truncated'],
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The kingdom whose knights are listed in `knights`.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'relationships', type: 'array', description: 'Every squire, page, man-at-arms and woman-at-arms award that is not revoked, by recipient persona, across all kingdoms.', items: new OA\Items(ref: '#/components/schemas/ReportBeltlineLink'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'knights', type: 'array', description: 'The knights of the kingdom (and its counted principalities), by persona.', items: new OA\Items(ref: '#/components/schemas/ReportBeltlineKnight'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'knight_types', type: 'array', description: 'The kinds of knighthood of every knight in the order, across all kingdoms.', items: new OA\Items(ref: '#/components/schemas/ReportBeltlineKnightTypes'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'truncated', type: 'boolean', description: 'True when `relationships` was cut at its 3000-row cap.', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportBeltline
{
}
