<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/courts/{court_id}/notes (W-16.4). Attributes only. The author is the actor, never a body value. */
#[OA\Schema(
    schema: 'CourtNoteInput',
    description: 'A new note on a court agenda: an announcement or reminder that shares the running order with the lines but is never an award.',
    required: ['title'],
    additionalProperties: false,
    example: ['title' => 'Officer changeover', 'details' => 'Seat the incoming Regent.', 'position' => 'bottom'],
    properties: [
        new OA\Property(property: 'title', type: 'string', minLength: 1, maxLength: 150, pattern: '[^ \t\r\n]', description: 'Note title (not only spaces).', example: 'Officer changeover'),
        new OA\Property(property: 'details', type: 'string', maxLength: 20000, default: '', description: 'Longer text under the title.', example: 'Seat the incoming Regent.'),
        new OA\Property(property: 'position', type: 'string', enum: ['top', 'bottom'], default: 'bottom', description: 'Put the note before every other entry or after them all.', example: 'bottom'),
    ]
)]
final class CourtNoteInput
{
}
