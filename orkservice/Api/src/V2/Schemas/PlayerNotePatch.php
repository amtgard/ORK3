<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/players/{player_id}/notes/{note_id}. Attributes only. PATCH merge semantics (standard 2.6):
 * no `required` list; an absent property is left unchanged, `null` clears a nullable property, any other value
 * replaces it. Same fields and bounds as PlayerNoteInput.
 */
#[OA\Schema(
    schema: 'PlayerNotePatch',
    description: 'Changes to an officer note; absent properties are left unchanged.',
    additionalProperties: false,
    example: ['date_complete' => '2026-11-20'],
    properties: [
        new OA\Property(property: 'title', type: 'string', description: 'Short title of the note.', example: 'Completed reeve training', minLength: 1, maxLength: 400),
        new OA\Property(property: 'description', type: 'string', description: 'Longer text.', example: 'Shadowed two tournaments.', maxLength: 10000),
        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'Date the note refers to.', example: '2026-11-01'),
        new OA\Property(property: 'date_complete', type: ['string', 'null'], format: 'date', description: 'Completion date, or null to clear it.'),
    ]
)]
final class PlayerNotePatch
{
}
