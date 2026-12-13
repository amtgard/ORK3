<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PATCH /v2/courts/{court_id}/notes/{court_note_id} (W-16.4). Attributes only. A note's place in the order changes through the reorder route. */
#[OA\Schema(
    schema: 'CourtNotePatchInput',
    description: 'Changes to a court note. Only the properties you send change.',
    additionalProperties: false,
    example: ['details' => 'Seat the incoming Regent and Prime Minister.'],
    properties: [
        new OA\Property(property: 'title', type: 'string', minLength: 1, maxLength: 150, pattern: '[^ \t\r\n]', description: 'Note title (not only spaces).', example: 'Officer changeover'),
        new OA\Property(property: 'details', type: 'string', maxLength: 20000, description: 'Longer text under the title; an empty string clears it.', example: 'Seat the incoming Regent.'),
    ]
)]
final class CourtNotePatchInput
{
}
