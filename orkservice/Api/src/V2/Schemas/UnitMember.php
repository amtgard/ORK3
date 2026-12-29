<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One active member of a unit (GET /v2/units/{unit_id}/members). Attributes only. Persona level, as the unit page
 * shows it: no real name and no email. The person is a PlayerSummary, evaluated against that player, so its
 * officer-tier flag follows the viewer's authority over that member.
 */
#[OA\Schema(
    schema: 'UnitMember',
    description: 'A member of a unit: the unit role and title, and who the member is.',
    required: ['unit_member_id', 'role', 'title', 'player'],
    properties: [
        new OA\Property(property: 'unit_member_id', type: 'integer', format: 'int64', description: 'Membership id (the id the unit member write operations take).', example: 4401, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'role', type: 'string', enum: ['captain', 'lord', 'member', 'owner', 'organizer'], description: 'Role in the unit.', example: 'captain', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'title', type: ['string', 'null'], description: 'Title the member holds in the unit; null when none.', example: 'Quartermaster', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player', ref: '#/components/schemas/PlayerSummary', description: 'The member.', x: ['ork-visibility' => 'public']),
    ]
)]
final class UnitMember
{
}
