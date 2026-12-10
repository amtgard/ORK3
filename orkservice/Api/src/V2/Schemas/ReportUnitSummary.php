<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-13 report schema. Attributes only. */
#[OA\Schema(
    schema: 'ReportUnitSummary',
    description: 'One unit in the unit summary: a company, household or event team, with its roster size.',
    required: ['unit_id', 'type', 'name', 'active', 'has_heraldry', 'url', 'member_count', 'total_member_count', 'leader_names'],
    properties: [
        new OA\Property(property: 'unit_id', type: 'integer', format: 'int64', description: 'Unit id.', example: 21, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'type', type: 'string', description: 'Unit kind.', example: 'company', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Unit name.', example: 'The Iron Company', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active', type: 'boolean', description: 'False when the unit is retired.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'has_heraldry', type: 'boolean', description: 'True when the unit has a heraldry image.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'url', type: ['string', 'null'], description: 'The unit\'s own web page. Null when none.', example: 'https://example.org/iron', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'member_count', type: 'integer', format: 'int32', description: 'Members on the roster.', example: 18, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'total_member_count', type: 'integer', format: 'int32', description: 'Every roster row of the unit, including past members.', example: 24, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'leader_names', type: ['string', 'null'], description: 'Personas of the unit\'s active captains and lords, comma separated. Null when none.', example: 'Bob the Bold, Alys', x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportUnitSummary
{
}
