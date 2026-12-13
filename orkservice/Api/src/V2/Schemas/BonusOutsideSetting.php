<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'BonusOutsideSetting',
    description: 'Whether other kingdoms\' bonus credits may reach a kingdom\'s players (GET /v2/kingdoms/{kingdom_id}/bonus-credit-outside-setting).',
    required: [],
    properties: [
        new OA\Property(property: 'effective', type: 'boolean', description: 'The answer that applies: the kingdom\'s own choice, else its parent\'s, else yes.', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'source', type: 'string', enum: ['own', 'inherited', 'default'], description: 'Where `effective` came from: the kingdom\'s own row, a parent kingdom\'s, or the default (nobody has chosen; on).', example: 'default', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'accepts_outside', type: ['boolean', 'null'], description: 'The kingdom\'s own choice; null when it has not chosen.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'inherited_from', type: ['string', 'null'], description: 'Name of the parent kingdom whose choice applies; null unless `source` is `inherited`.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'updated_by', type: ['integer', 'null'], format: 'int64', description: 'Player id of whoever last set the answer that applies.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'updated_by_persona', type: ['string', 'null'], description: 'Persona of whoever last set it.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'updated_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was last set.', example: null, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class BonusOutsideSetting
{
}
