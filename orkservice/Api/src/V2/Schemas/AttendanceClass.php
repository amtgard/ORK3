<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AttendanceClass',
    description: 'A class a player can sign in as (Archer, Healer, ...).',
    required: ['class_id', 'name', 'active'],
    properties: [
        new OA\Property(property: 'class_id', type: 'integer', format: 'int64', description: 'Class id.', example: 2, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'name', type: 'string', description: 'Class name.', example: 'Archer', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'active', type: 'boolean', description: 'False when the class is retired and no longer offered at sign-in.', example: true, x: ['ork-visibility' => 'public']),
    ]
)]
final class AttendanceClass
{
}
