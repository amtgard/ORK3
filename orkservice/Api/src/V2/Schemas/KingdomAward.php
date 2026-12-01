<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One entry of a kingdom's award catalogue (a kingdom's own definition of an award). Attributes only. */
#[OA\Schema(
    schema: 'KingdomAward',
    description: 'An award as one kingdom offers it: the kingdom\'s name for it, its limits, whether it is a ladder or a title, and the base award it is built on (none for a kingdom original).',
    required: ['kingdom_award_id', 'name', 'award_id', 'award_name', 'reign_limit', 'month_limit', 'is_ladder', 'is_title', 'title_class', 'officer_role', 'peerage'],
    properties: [
        new OA\Property(property: 'kingdom_award_id', type: 'integer', format: 'int64', description: 'Id of the kingdom\'s award definition.', example: 7067, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'The name the kingdom gives the award.', example: 'Order of the Griffin', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'award_id', type: ['integer', 'null'], format: 'int64', description: 'Id of the base award definition; null when the kingdom\'s award is not built on one.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'award_name', type: ['string', 'null'], description: 'Name of the base award; null when there is none.', example: 'Order of the Rose', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'reign_limit', type: 'integer', description: 'How many a monarch may give in one reign; 0 for no limit.', example: 0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'month_limit', type: 'integer', description: 'How many may be given in one month; 0 for no limit.', example: 0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_ladder', type: 'boolean', description: 'True when the award is a ladder (given in ranks); counts the kingdom\'s own ladder awards as well as the base catalogue.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_title', type: 'boolean', description: 'True when the award confers a title.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'title_class', type: 'integer', description: 'Rank of the title among titles; 0 when the award is not a title.', example: 0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'officer_role', type: ['string', 'null'], description: 'Kind of office the award stands for (`kingdom`, `park`, `principality`, `bod`, `other-officer`); null when it is not an office.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'peerage', type: ['string', 'null'], description: 'Peerage the award belongs to (for example `Knight`, `Master`, `Paragon`); null when none.', example: null, x: ['ork-visibility' => 'public']),
    ]
)]
final class KingdomAward
{
}
