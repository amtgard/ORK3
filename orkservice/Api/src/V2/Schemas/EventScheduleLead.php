<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A lead of a schedule item. Attributes only. A person nested in a non-player item: persona public (P2-16), as on the event page. */
#[OA\Schema(
    schema: 'EventScheduleLead',
    description: 'A player leading a schedule item.',
    required: ['player_id', 'persona', 'auto'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id of the lead.', example: 4412, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: 'string', description: 'Persona of the lead.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'auto', type: 'boolean', description: 'True when the lead was filled automatically from a staff member\'s lead category.', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class EventScheduleLead
{
}
