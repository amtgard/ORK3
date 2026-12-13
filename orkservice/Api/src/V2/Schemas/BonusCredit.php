<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'BonusCredit',
    description: 'One bonus credit granted to a player (class credit that is not attendance). It is only served to callers the website would show it to, '
        . 'so every field is `authenticated`; the grant note and revoke note are written by officers.',
    required: [],
    properties: [
        new OA\Property(property: 'bonus_credit_id', type: 'integer', format: 'int64', description: 'Credit id.', example: 88, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The player who holds the credit.', example: 12, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'That player\'s persona.', example: 'Sir Alaric', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'player_kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'The player\'s home kingdom; null when none.', example: 3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'player_kingdom_name', type: ['string', 'null'], description: 'Name of that kingdom.', example: 'Emerald Hills', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'player_kingdom_abbr', type: ['string', 'null'], description: 'Abbreviation of that kingdom.', example: 'EH', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'class_id', type: 'integer', format: 'int64', description: 'The class the credit counts toward.', example: 5, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'class_name', type: ['string', 'null'], description: 'Name of that class.', example: 'Wizard', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'credits', type: 'number', description: 'Credits it is worth (quarter steps, at most 10).', example: 1.0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'The date the credit counts for.', example: '2026-11-02', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'bonus_credit_category_id', type: 'integer', format: 'int64', description: 'The category it was granted for.', example: 4, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'category_name', type: 'string', description: 'Name of that category.', example: 'Filled in the survey', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_type', type: 'string', enum: ['ork', 'kingdom'], description: 'Who defines the category.', example: 'kingdom', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_id', type: ['integer', 'null'], format: 'int64', description: 'The defining kingdom; null for an Amtgard-wide category.', example: 3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_name', type: 'string', description: 'Name of the defining kingdom, or `Amtgard`.', example: 'Emerald Hills', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'source_type', type: 'string', description: 'What owns the category: `manual` or an automated source.', example: 'manual', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'source_id', type: ['integer', 'null'], format: 'int64', description: 'Id of the automated source; null for a manual category.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'note', type: ['string', 'null'], description: 'The note the granter wrote.', example: 'Ran the novice class.', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'granted_by', type: ['integer', 'null'], format: 'int64', description: 'Player id of the granter.', example: 4021, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'granted_by_persona', type: ['string', 'null'], description: 'Persona of the granter.', example: 'King Aurelian', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'granted_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was granted.', example: '2026-11-02T20:15:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'revoked_by', type: ['integer', 'null'], format: 'int64', description: 'Player id of whoever revoked it; null while live.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'revoked_by_persona', type: ['string', 'null'], description: 'Persona of whoever revoked it.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'revoked_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was revoked; null while live.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'revoke_note', type: ['string', 'null'], description: 'The reason given for revoking it.', example: null, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class BonusCredit
{
}
