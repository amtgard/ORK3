<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20 explorer registry criterion. Attributes only. */
#[OA\Schema(
    schema: 'ExplorerRegistryCriterion',
    description: 'One rule a filter may use, with the operators and values it accepts.',
    required: ['key', 'label', 'group', 'type', 'operators', 'takes_months', 'nullable', 'uses_signins', 'officer_only', 'hidden', 'option_set', 'peerages', 'min', 'max', 'note', 'negated_note'],
    properties: [
        new OA\Property(property: 'key', type: 'string', description: 'The criterion key: a rule\'s `field`.', example: 'last_signin', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'label', type: 'string', description: 'Human-readable name.', example: 'Last sign-in date', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'group', type: 'string', description: 'Heading the criterion is listed under.', example: 'Activity', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'type', type: 'string', enum: ['date', 'number', 'bool', 'enum_set', 'peerage_set'], description: 'Kind of value: a date, a whole number, yes/no, ids from `option_set`, or (population peerage rules) award ids of `peerages`, or yes/no with `is`.', example: 'date', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'operators', type: 'array', items: new OA\Items(type: 'string'), description: 'Operators the rule accepts.', example: ['eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'between'], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'takes_months', type: 'boolean', description: 'True when a rule needs `months` (a window ending today).', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'nullable', type: 'boolean', description: 'True when a player can have no value (never signed in, no dues); see `negated_note`.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'uses_signins', type: 'boolean', description: 'True when the rule reads sign-ins, so `attendance_type` applies.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'officer_only', type: 'boolean', description: 'True for rules only officers of the scope may use (listed only to them).', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'hidden', type: 'boolean', description: 'True for rules kept for old shared links but not offered for new filters.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'option_set', type: ['string', 'null'], description: 'The `options` set whose values the rule takes (`class`, `award`, `park`, `kingdom`, `peerage`), or `kingdomaward` / `mundane` for raw ids with no option list; null for dates, numbers and flags.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'peerages', type: 'array', items: new OA\Items(type: 'string'), description: 'Population peerage rules: the award peerage classes whose `award` options are valid values. Empty otherwise.', example: [], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'min', type: ['integer', 'null'], description: 'Smallest number accepted, when bounded.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'max', type: ['integer', 'null'], description: 'Largest number accepted, when bounded.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'note', type: ['string', 'null'], description: 'How the rule reads its data.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'negated_note', type: ['string', 'null'], description: 'What the negated operators do with players who have no value.', example: 'Players who have never signed in are not matched.', x: ['ork-visibility' => 'public']),
    ]
)]
final class ExplorerRegistryCriterion
{
}
