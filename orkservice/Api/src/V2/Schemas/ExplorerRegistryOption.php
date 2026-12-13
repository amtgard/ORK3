<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20 explorer registry option. Attributes only. */
#[OA\Schema(
    schema: 'ExplorerRegistryOption',
    description: 'A named value of one option set (a class, award, park, kingdom or peerage).',
    required: ['set', 'value', 'name', 'peerage', 'group', 'is_ladder'],
    properties: [
        new OA\Property(property: 'set', type: 'string', enum: ['class', 'award', 'park', 'kingdom', 'peerage'], description: 'The set, as named by a criterion\'s `option_set`.', example: 'award', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'value', type: 'string', description: 'The value to put in a rule\'s `values` (an id as digits, or a peerage name).', example: '17', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'The display name.', example: 'Knight of the Flame', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'peerage', type: ['string', 'null'], description: 'Awards: the award\'s peerage class. Null for other sets.', example: 'Knight', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'group', type: ['string', 'null'], description: 'Awards (award explorer): the picker group the award is listed under. Null otherwise.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_ladder', type: ['boolean', 'null'], description: 'Awards (award explorer): true for a ladder award. Null otherwise.', example: null, x: ['ork-visibility' => 'public']),
    ]
)]
final class ExplorerRegistryOption
{
}
