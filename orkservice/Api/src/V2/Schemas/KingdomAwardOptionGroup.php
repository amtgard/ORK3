<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A labelled group of a kingdom's awards, as the award pickers group them (GET /v2/kingdoms/{kingdom_id}/award-options). Attributes only. */
#[OA\Schema(
    schema: 'KingdomAwardOptionGroup',
    description: 'One group of the award picker: a label and the awards under it. The group with `standalone` true holds the custom awards, which are picked one by one rather than from a group.',
    required: ['label', 'standalone', 'items'],
    properties: [
        new OA\Property(property: 'label', type: 'string', description: 'Group label, for example `Ladder Awards`, `Knighthoods` or `Custom`.', example: 'Ladder Awards', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'standalone', type: 'boolean', description: 'True for the group of custom awards that are not part of any category.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'items', type: 'array', description: 'The awards in the group, ordered by name.', items: new OA\Items(ref: '#/components/schemas/KingdomAward'), x: ['ork-visibility' => 'public']),
    ]
)]
final class KingdomAwardOptionGroup
{
}
