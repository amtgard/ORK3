<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Recent activity of one unit (GET /v2/units/activity). Attributes only; an aggregate, so public. */
#[OA\Schema(
    schema: 'UnitActivity',
    description: 'How many distinct members of a unit signed in during the last twelve months.',
    required: ['unit_id', 'active_member_count'],
    properties: [
        new OA\Property(property: 'unit_id', type: 'integer', format: 'int64', description: 'Unit id.', example: 21, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active_member_count', type: 'integer', minimum: 0, description: 'Distinct members with at least one sign-in in the last twelve months.', example: 9, x: ['ork-visibility' => 'public']),
    ]
)]
final class UnitActivity
{
}
