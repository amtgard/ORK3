<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A staff member of an occurrence. Attributes only. Catalog section 7: role and persona public, capability flags
 * `officer`, decided against Subject::event (the event's officers and admins). A person nested in a non-player item
 * uses plain tiers (P2-16); no real name or username is ever mapped.
 */
#[OA\Schema(
    schema: 'EventStaffMember',
    description: 'A staff member of an occurrence. The capability flags are shown to officers of the event and admins only.',
    required: ['staff_id', 'player_id', 'persona', 'role', 'lead_categories'],
    properties: [
        new OA\Property(property: 'staff_id', type: 'integer', format: 'int64', description: 'Staff entry id.', example: 310, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'Player id of the staff member.', example: 4412, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'persona', type: ['string', 'null'], description: 'Persona of the staff member; null when the player no longer exists.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'role', type: 'string', description: 'Role as entered (Autocrat, Gate, ...).', example: 'Autocrat', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'lead_categories', type: 'array', description: 'Schedule categories this staff member leads.', example: ['Feast'], items: new OA\Items(type: 'string', example: 'Feast'), x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'can_manage', type: 'boolean', description: 'May manage the occurrence.', example: true, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'can_attendance', type: 'boolean', description: 'May record attendance.', example: false, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'can_schedule', type: 'boolean', description: 'May edit the schedule.', example: false, x: ['ork-visibility' => 'officer']),
        new OA\Property(property: 'can_feast', type: 'boolean', description: 'May edit feast items.', example: false, x: ['ork-visibility' => 'officer']),
    ]
)]
final class EventStaffMember
{
}
