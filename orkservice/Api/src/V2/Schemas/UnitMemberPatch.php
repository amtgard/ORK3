<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/units/{unit_id}/members/{unit_member_id}. Attributes only. PATCH merge semantics (standard 2.6):
 * an absent property is left unchanged, `null` clears the title. `active` can only be set to false (retire the member);
 * a retired player is added again with POST.
 */
#[OA\Schema(
    schema: 'UnitMemberPatch',
    description: 'Changes to a unit membership; absent properties are left unchanged.',
    additionalProperties: false,
    example: ['role' => 'captain', 'title' => 'Quartermaster', 'active' => false],
    properties: [
        new OA\Property(property: 'role', type: 'string', enum: ['captain', 'lord', 'member', 'owner', 'organizer'], description: 'Role in the unit.', example: 'captain'),
        new OA\Property(property: 'title', type: ['string', 'null'], description: 'Title the member holds in the unit, or null to clear it.', maxLength: 100, example: 'Quartermaster'),
        new OA\Property(property: 'active', type: 'boolean', enum: [false], description: 'Only `false` is accepted: it retires the membership and removes the member\'s unit manager grant, keeping the roster row as history.', example: false),
    ]
)]
final class UnitMemberPatch
{
}
