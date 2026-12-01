<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/players/{player_id}/notes. Attributes only. A request schema: `additionalProperties: false`
 * and an example (lint RB-01), validator keywords only (RB-02), and no identity field: who recorded the note is
 * the actor, never a body value.
 */
#[OA\Schema(
    schema: 'PlayerNoteInput',
    description: 'A new officer note.',
    required: ['title', 'date'],
    additionalProperties: false,
    example: ['title' => 'Completed reeve training', 'description' => 'Shadowed two tournaments.', 'date' => '2026-11-01', 'date_complete' => null],
    properties: [
        new OA\Property(property: 'title', type: 'string', description: 'Short title of the note.', minLength: 1, maxLength: 400),
        new OA\Property(property: 'description', type: 'string', description: 'Longer text.', maxLength: 10000),
        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'Date the note refers to.'),
        new OA\Property(property: 'date_complete', type: ['string', 'null'], format: 'date', description: 'Completion date, or null for none.'),
    ]
)]
final class PlayerNoteInput
{
}
