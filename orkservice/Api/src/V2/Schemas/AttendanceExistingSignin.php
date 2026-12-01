<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The caller's own sign-in for a link's scope today, or none. Attributes only. */
#[OA\Schema(
    schema: 'AttendanceExistingSignin',
    description: 'The caller\'s own sign-in for a link\'s scope today, or none.',
    required: [],
    properties: [
        new OA\Property(property: 'signed_in', type: 'boolean', description: 'True when the caller already has a sign-in for the link\'s scope.', example: true, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'attendance_id', type: ['integer', 'null'], format: 'int64', description: 'That sign-in.', example: 1203344, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'class_id', type: ['integer', 'null'], format: 'int64', description: 'Class on it.', example: 6, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'class_name', type: ['string', 'null'], description: 'Name of that class.', example: 'Barbarian', x: ['ork-visibility' => 'self']),
    ]
)]
final class AttendanceExistingSignin
{
}
