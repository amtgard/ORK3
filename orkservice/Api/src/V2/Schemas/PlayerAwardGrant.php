<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerAwardGrant',
    description: 'The outcome of POST /v2/players/{player_id}/awards: the new award record and what the grant did besides. The warnings never mean the grant failed.',
    required: ['award', 'duplicate_warning', 'note_withheld', 'court_action', 'court_lines', 'court_warning', 'recommendations_resolved', 'cluster_warning'],
    properties: [
        new OA\Property(property: 'award', ref: '#/components/schemas/PlayerAward', description: 'The award record as GET /v2/players/{player_id}/awards lists it.', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'duplicate_warning', type: ['string', 'null'], description: 'Set when the player already had this ladder award or title at this rank on this date: the grant was saved anyway; revoke one if it is a duplicate.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'note_withheld', type: 'boolean', description: 'True when the note repeated the reason of a Monarchy Only recommendation and was not saved.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'court_action', type: ['string', 'null'], enum: ['leave', 'remove', null], description: 'What was done to open court lines for the recommendation; null without one.', example: 'leave', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'court_lines', type: 'integer', description: 'Open court lines for this honor that were marked given (or cancelled) and linked to the award; only on courts the caller manages that are not finalized.', example: 1, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'court_warning', type: ['string', 'null'], description: 'Set when the court lines could not be updated; check the court plan.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'recommendations_resolved', type: 'integer', description: 'Live recommendations for the same player, award and rank that were closed as granted (their authors are notified).', example: 2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'cluster_warning', type: ['string', 'null'], description: 'Set when recommendations for this player, award and rank are still open after the grant (for example ones the caller may not see or resolve).', example: null, x: ['ork-visibility' => 'public']),
    ]
)]
final class PlayerAwardGrant
{
}
