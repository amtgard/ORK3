<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20 explorer registry: what a filter may use. Attributes only. */
#[OA\Schema(
    schema: 'ExplorerRegistry',
    description: 'The criteria, columns and named options an explorer offers this caller: everything needed to build an `ExplorerQuery` without knowing an id.',
    required: ['explorer', 'scope_type', 'scope_id', 'officer', 'criteria', 'columns', 'options'],
    properties: [
        new OA\Property(property: 'explorer', type: 'string', enum: ['population', 'awards'], description: 'Which explorer this registry is for.', example: 'population', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'scope_type', type: ['string', 'null'], enum: ['kingdom', 'park'], description: 'Population: the scope the registry was built for. Null for awards (no scope).', example: 'park', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'scope_id', type: ['integer', 'null'], format: 'int64', description: 'Population: the kingdom or park id. Null for awards.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'officer', type: 'boolean', description: 'True when the caller is an officer of the scope (or an ORK admin), so the officer-only criteria and columns (dues, waiver, suspended, banned) are included. Always false for awards.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'criteria', type: 'array', description: 'The rules a filter may use.', items: new OA\Items(ref: '#/components/schemas/ExplorerRegistryCriterion'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'columns', type: 'array', description: 'The columns a query may ask for, in display order.', items: new OA\Items(ref: '#/components/schemas/ExplorerRegistryColumn'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'options', type: 'array', description: 'Named values for the rules whose `option_set` names a set: the `value` is what goes in a rule\'s `values`.', items: new OA\Items(ref: '#/components/schemas/ExplorerRegistryOption'), x: ['ork-visibility' => 'public']),
    ]
)]
final class ExplorerRegistry
{
}
