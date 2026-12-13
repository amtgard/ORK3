<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/players/{player_id}/awards/{player_award_id} (W-03). Attributes only. PATCH merge semantics
 * (standard 2.6): no `required` list; an absent property is left unchanged and `note: null` clears the note. The place
 * (park_id, kingdom_id, event_id) is one group: sending any of them replaces the whole place with what was sent, and
 * `null` leaves that part empty.
 */
#[OA\Schema(
    schema: 'AwardUpdateInput',
    description: 'Changes to an award record; absent properties are left unchanged.',
    additionalProperties: false,
    example: ['rank' => 4, 'note' => 'Corrected rank.'],
    properties: [
        new OA\Property(property: 'rank', type: 'integer', description: 'Rank for a ladder award; 0 for an unranked award.', example: 4, minimum: 0, maximum: 99),
        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'Date the award was given. Not after today (the server\'s UTC date): a later date is 422.', example: '2026-11-14'),
        new OA\Property(property: 'given_by_id', type: 'integer', format: 'int64', description: 'Player who gave the award.', example: 44, minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'note', type: ['string', 'null'], description: 'Note shown on the public profile (plain text); null clears it.', example: 'Corrected rank.', maxLength: 400),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park where it was given (its kingdom is used). Do not send kingdom_id with it.', example: 7, minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Kingdom where it was given, when not at a park.', example: 3, minimum: 1, maximum: 4294967295),
        new OA\Property(property: 'event_id', type: ['integer', 'null'], format: 'int64', description: 'Event where it was given. An award at an event keeps only the event: its park and kingdom are cleared.', example: 55, minimum: 1, maximum: 4294967295),
    ]
)]
final class AwardUpdateInput
{
}
