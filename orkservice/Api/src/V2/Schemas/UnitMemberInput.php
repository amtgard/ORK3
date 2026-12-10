<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/units/{unit_id}/members. Attributes only. */
#[OA\Schema(
    schema: 'UnitMemberInput',
    description: 'A player to add to the unit, with the role and title they hold in it.',
    required: ['player_id', 'role'],
    additionalProperties: false,
    example: ['player_id' => 1234, 'role' => 'member', 'title' => 'Squire'],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The player to add. The player must exist and must not be a Legend.', minimum: 1, maximum: 4294967295, example: 1234),
        new OA\Property(property: 'role', type: 'string', enum: ['captain', 'lord', 'member', 'owner', 'organizer'], description: 'Role in the unit.', example: 'member'),
        new OA\Property(property: 'title', type: ['string', 'null'], description: 'Title the member holds in the unit; null or absent for none.', maxLength: 100, example: 'Squire'),
    ]
)]
final class UnitMemberInput
{
}
