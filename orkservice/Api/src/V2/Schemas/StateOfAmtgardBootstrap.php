<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-20.2 State of Amtgard report schema. Attributes only. */
#[OA\Schema(
    schema: 'StateOfAmtgardBootstrap',
    description: 'What the State of Amtgard report page needs before any section is drawn: the active kingdoms to filter by and the dates sign-ins span.',
    required: ['kingdoms', 'min_date', 'max_date', 'range_limit_months'],
    properties: [
        new OA\Property(property: 'kingdoms', type: 'array', description: 'The active kingdoms, sorted by their core name ("The Kingdom of Blackspire" under B).', items: new OA\Items(ref: '#/components/schemas/StateOfAmtgardKingdom'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'min_date', type: ['string', 'null'], format: 'date', description: 'Earliest sign-in date on record (from 1990); null when there are none.', example: '1996-03-02', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'max_date', type: ['string', 'null'], format: 'date', description: 'Latest sign-in date on record (up to today); null when there are none.', example: '2026-11-30', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'range_limit_months', type: 'integer', description: 'Longest window, in months, a section accepts.', example: 12, x: ['ork-visibility' => 'public']),
    ]
)]
final class StateOfAmtgardBootstrap
{
}
