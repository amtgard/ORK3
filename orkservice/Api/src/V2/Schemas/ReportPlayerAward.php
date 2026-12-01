<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-13 report schema. Attributes only. */
#[OA\Schema(
    schema: 'ReportPlayerAward',
    description: 'One award record in the Player Awards report: a knighthood, masterhood, ladder award or title held by an active player.',
    required: ['player_award_id', 'player_id', 'persona', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'award_name', 'peerage', 'rank', 'date', 'suspended', 'is_legend'],
    properties: [
        new OA\Property(property: 'player_award_id', type: 'integer', format: 'int64', description: 'Id of the award record; the report is ordered by it.', example: 4411, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Home park id. Null when none.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Home park name. Null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'Home kingdom id. Null when none.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'Home kingdom name. Null when none.', example: 'Rising Winds', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'award_name', type: 'string', description: 'Name of the award (a custom name, the kingdom\'s name, or the award\'s).', example: 'Order of the Rose', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'peerage', type: ['string', 'null'], description: 'Peerage of the award: Knight, Master, Paragon, Squire, Lords-Page, Man-At-Arms, Page, Kingdom-Level-Award or None. Null when none.', example: 'Knight', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'rank', type: 'integer', format: 'int32', description: 'Level of a ladder award; 0 for others.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Date the award was given. Null when none.', example: '2024-05-04', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'suspended', type: 'boolean', description: 'True while the player is suspended.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'is_legend', type: 'boolean', description: 'True for a Legend (an In Memoriam profile).', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'entered_by_id', type: ['integer', 'null'], format: 'int64', description: 'Player who entered the award record. Null when none.', example: 15, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'entered_by', type: ['string', 'null'], description: 'Persona of the player who entered the award record. Null when none.', example: 'Lady Ann', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class ReportPlayerAward
{
}
