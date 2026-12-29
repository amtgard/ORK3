<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST .../staff. Attributes only. */
#[OA\Schema(
    schema: 'StaffInput',
    description: 'A staff member of an occurrence: who, their role title and what they may do. A player already on the staff has their entry replaced by this one.',
    required: ['player_id', 'role'],
    additionalProperties: false,
    example: ['player_id' => 4412, 'role' => 'Autocrat', 'can_manage' => true, 'can_schedule' => true, 'lead_categories' => ['Feast and Food']],
    properties: [
        new OA\Property(property: 'player_id', type: 'integer', format: 'int64', description: 'The player to add. A Legend cannot be added (403).', minimum: 1, maximum: 4294967295, example: 4412),
        new OA\Property(property: 'role', type: 'string', description: 'Role title as shown on the event page, 1 to 100 non-blank characters.', minLength: 1, maxLength: 100, pattern: '[^ \t\r\n]', example: 'Autocrat'),
        new OA\Property(property: 'can_manage', type: 'boolean', description: 'May manage the occurrence (change its details, and add and remove staff). Default false.', default: false, example: true),
        new OA\Property(property: 'can_attendance', type: 'boolean', description: 'May record attendance. Default false.', default: false, example: false),
        new OA\Property(property: 'can_schedule', type: 'boolean', description: 'May edit the schedule. Default false.', default: false, example: false),
        new OA\Property(property: 'can_feast', type: 'boolean', description: 'May edit feast items and see the dietary summary. Default false.', default: false, example: false),
        new OA\Property(property: 'lead_categories', type: 'array', description: 'Schedule categories this person leads (names from the schedule categories reference list). Items of those categories without a lead get them as an automatic lead. When absent, a new entry has none and an existing entry keeps its categories; a list replaces them.', maxItems: 20, items: new OA\Items(type: 'string', maxLength: 50, example: 'Feast and Food')),
    ]
)]
final class StaffInput
{
}
