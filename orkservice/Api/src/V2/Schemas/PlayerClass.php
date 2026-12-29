<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PlayerClass',
    description: 'A class a player has played, with the credits toward its levels (GET /v2/players/{player_id}/classes). Every active class is listed, played or not.',
    required: ['class_id', 'class_name', 'weeks', 'attendances', 'credits', 'bonus_credits', 'reconciled_credits'],
    properties: [
        new OA\Property(property: 'class_id', type: 'integer', format: 'int64', description: 'Class id.', example: 6, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'class_name', type: 'string', description: 'Class name.', example: 'Barbarian', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'weeks', type: 'integer', description: 'Distinct weeks of attendance as this class.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'attendances', type: 'integer', description: 'Attendance records counted for this class (one per day).', example: 14, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'credits', type: 'number', description: 'Credits earned by attendance plus bonus credits; reconciled credits are separate, so the class total is credits plus reconciled_credits.', example: 14.5, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'bonus_credits', type: 'number', description: 'The part of `credits` that is bonus credit (not attendance).', example: 0, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'reconciled_credits', type: ['number', 'null'], description: 'Credits an officer reconciled for this class; null when none.', example: null, x: ['ork-visibility' => 'public']),
    ]
)]
final class PlayerClass
{
}
