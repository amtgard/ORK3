<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-13 report schema. Attributes only. */
#[OA\Schema(
    schema: 'ReportHeraldryEntry',
    description: 'One row of the heraldry report: a player, park, kingdom, unit or event, with its heraldry image.',
    required: ['id', 'name', 'has_heraldry', 'heraldry_url'],
    properties: [
        new OA\Property(property: 'id', type: 'integer', format: 'int64', description: 'Id of the player, park, kingdom, unit or event (as the requested type).', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Persona or name.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'has_heraldry', type: 'boolean', description: 'True when a heraldry image is on file.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'heraldry_url', type: ['string', 'null'], format: 'uri', description: 'Address of the heraldry image. Null when none.', example: 'https://ork.amtgard.com/assets/heraldry/park/00007.png?v=1', x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportHeraldryEntry
{
}
