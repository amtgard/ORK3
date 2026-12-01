<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'Pronoun',
    description: 'A pronoun set a player may choose, as the profile shows it.',
    required: ['pronoun_id', 'subject', 'object', 'possessive', 'possessive_pronoun', 'reflexive'],
    properties: [
        new OA\Property(property: 'pronoun_id', type: 'integer', format: 'int64', description: 'Pronoun set id.', example: 2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'subject', type: ['string', 'null'], description: 'Subject form (he, she, they ...). Null when the set leaves it blank.', example: 'he', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'object', type: ['string', 'null'], description: 'Object form (him, her, them ...).', example: 'him', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'possessive', type: ['string', 'null'], description: 'Possessive determiner (his, her, their ...).', example: 'his', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'possessive_pronoun', type: ['string', 'null'], description: 'Possessive pronoun (his, hers, theirs ...).', example: 'his', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'reflexive', type: ['string', 'null'], description: 'Reflexive form (himself, herself, themself ...).', example: 'himself', x: ['ork-visibility' => 'public']),
    ]
)]
final class Pronoun
{
}
