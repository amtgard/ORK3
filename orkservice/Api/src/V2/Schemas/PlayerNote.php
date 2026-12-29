<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * An officer note on a player (the /v2/players/{player_id}/notes routes). Attributes only. Every property is
 * `officer`: the routes are officer-only (policy player.officer), and the tier keeps the fields hidden should the
 * schema ever be embedded elsewhere. Officer properties are never in `required` (lint SC-05).
 */
#[OA\Schema(
    schema: 'PlayerNote',
    description: 'A note officers recorded about a player. Officer or admin only.',
    properties: [
        new OA\Property(property: 'note_id', type: 'integer', format: 'int64', description: 'Note id.', example: 32001, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'title', type: 'string', description: 'Short title of the note.', example: 'Completed reeve training', x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'description', type: ['string', 'null'], description: 'Longer text; null when empty.', example: 'Shadowed two tournaments.', x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'given_by', type: ['string', 'null'], description: 'Who recorded the note, as stored: the recording officer\'s player id for notes written through the website or this API, free text on older notes; null when empty.', example: '4412', x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Date the note refers to; null when unknown.', example: '2026-11-01', x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'date_complete', type: ['string', 'null'], format: 'date', description: 'Completion date; null when none.', example: null, x: ['ork-visibility' => 'officer']),
    ]
)]
final class PlayerNote
{
}
