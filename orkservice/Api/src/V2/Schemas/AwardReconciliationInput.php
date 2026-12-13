<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PUT /v2/players/{player_id}/awards/{player_award_id}/reconciliation (W-03). Attributes only. Merge semantics
 * (P3-11): an absent property keeps the stored value; `note: null` clears the note. The date is never changed by a
 * reconciliation. The place (park_id, kingdom_id, event_id) is one group, as in AwardUpdateInput.
 */
#[OA\Schema(
    schema: 'AwardReconciliationInput',
    description: 'The corrected details of a historical award record; absent properties keep their stored value.',
    additionalProperties: false,
    example: ['kingdom_award_id' => 301, 'rank' => 4, 'given_by_id' => 44],
    properties: [
        new OA\Property(property: 'kingdom_award_id', type: 'integer', format: 'int64', description: 'The kingdom award the record is for; it must belong to the player\'s kingdom or a principality of the same kingdom. Changing it clears a custom name.', example: 301, minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'rank', type: 'integer', description: 'Rank for a ladder award; 0 for an unranked award.', example: 4, minimum: 0, maximum: 99),
        new OA\Property(property: 'given_by_id', type: 'integer', format: 'int64', description: 'Player who gave the award.', example: 44, minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'note', type: ['string', 'null'], description: 'Note shown on the public profile (plain text); null clears it.', example: 'Reconciled from the paper ledger.', maxLength: 400),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park where it was given (its kingdom is used). Do not send kingdom_id with it.', example: 7, minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom where it was given, when not at a park.', example: 3, minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'event_id', type: ['integer', 'null'], format: 'int64', description: 'Event where it was given; an award at an event keeps only the event.', example: 55, minimum: 1, maximum: 4294967295),
    ]
)]
final class AwardReconciliationInput
{
}
